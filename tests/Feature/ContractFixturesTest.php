<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\LazyCollection;
use RoundlyConsulting\Crypto\Signature\Key\RsaKey;
use RoundlyConsulting\Git\Auth\GithubAppJwt;
use RoundlyConsulting\Git\Batch\BatchResult;
use RoundlyConsulting\Git\Dto\Credentials\GithubApp;
use RoundlyConsulting\Git\Dto\Credentials\GithubAppToken;
use RoundlyConsulting\Git\Dto\Credentials\OauthToken;
use RoundlyConsulting\Git\Dto\Credentials\Password;
use RoundlyConsulting\Git\Dto\Credentials\Token;
use RoundlyConsulting\Git\Dto\Input\InstallationTokenScope;
use RoundlyConsulting\Git\Dto\Input\NewBranch;
use RoundlyConsulting\Git\Dto\Input\NewComment;
use RoundlyConsulting\Git\Dto\Input\NewFile;
use RoundlyConsulting\Git\Dto\Input\NewPullRequest;
use RoundlyConsulting\Git\Dto\Input\NewRelease;
use RoundlyConsulting\Git\Dto\Input\NewRepository;
use RoundlyConsulting\Git\Dto\Input\NewReview;
use RoundlyConsulting\Git\Dto\Input\NewReviewComment;
use RoundlyConsulting\Git\Dto\Input\NewTag;
use RoundlyConsulting\Git\Dto\Input\NewWebhook;
use RoundlyConsulting\Git\Dto\Input\NewWorkflowDispatch;
use RoundlyConsulting\Git\Dto\Input\UpdatedFile;
use RoundlyConsulting\Git\Dto\Owner;
use RoundlyConsulting\Git\Dto\Repository;
use RoundlyConsulting\Git\Dto\WebhookEvent;
use RoundlyConsulting\Git\Enums\CommentTarget;
use RoundlyConsulting\Git\Enums\DiffSide;
use RoundlyConsulting\Git\Enums\Feature;
use RoundlyConsulting\Git\Enums\MergeMethod;
use RoundlyConsulting\Git\Enums\ProviderName;
use RoundlyConsulting\Git\Enums\ReviewEvent;
use RoundlyConsulting\Git\Enums\WorkflowConclusion;
use RoundlyConsulting\Git\Enums\WorkflowStatus;
use RoundlyConsulting\Git\Events\OauthTokenRefreshed;
use RoundlyConsulting\Git\Events\PullRequestEventReceived;
use RoundlyConsulting\Git\Events\PushReceived;
use RoundlyConsulting\Git\Events\WebhookReceived;
use RoundlyConsulting\Git\Exceptions\BatchRequestException;
use RoundlyConsulting\Git\Exceptions\FeatureNotSupportedException;
use RoundlyConsulting\Git\Exceptions\InvalidCredentialsException;
use RoundlyConsulting\Git\Exceptions\OutOfScopeException;
use RoundlyConsulting\Git\Exceptions\RateLimitExceededException;
use RoundlyConsulting\Git\Facades\Git;
use RoundlyConsulting\Git\Handles\PathGuard;
use RoundlyConsulting\Git\Http\ConditionalCache;
use RoundlyConsulting\Git\Http\RateLimitStatusParser;
use RoundlyConsulting\Git\Webhooks\SignatureVerifier;
use RoundlyConsulting\Git\Webhooks\WebhookController;
use RoundlyConsulting\PackageToolkit\Exceptions\InvalidConfigurationException;

/*
 * The contract fixtures the Rust twin (git-for-rust-laravel) copies byte-identical:
 *
 * - exchanges.json: per provider operation, the requests sent through the HTTP client
 *   (method, URL, the headers that matter, body) for scripted responses, and the mapped
 *   result (`toArray()`) or the error;
 * - webhooks.json: signature checks, deliveries through the controller, payload mapping;
 * - support.json: path guard verdicts, token scopes and digests, cache keys, feature lists,
 *   rate-limit header parsing, the GitHub App JWT shape;
 * - errors.json: every exception message.
 *
 * Run with GIT_WRITE_CONTRACT=1 to rewrite them.
 */

const GIT_CONTRACT_NOW = '2025-06-01T12:00:00+00:00';
const GIT_CONTRACT_AGENT = 'GitContract/1.0';

function gitContract(string $name, string $actual): void
{
    $path = __DIR__.'/../fixtures/contract/'.$name;

    if (getenv('GIT_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function gitContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/** The fixture RSA key: generated once, then read back so every rewrite keeps it. */
function gitContractKey(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    $path = __DIR__.'/../fixtures/contract/support.json';
    if (is_file($path)) {
        $support = json_decode((string) file_get_contents($path), true);
        if (is_string($support['app_private_key'] ?? null)) {
            return $key = $support['app_private_key'];
        }
    }

    return $key = RsaKey::generate()->privatePem();
}

function gitContractBeforeEach(): void
{
    static $original = null;
    $original ??= config('git');
    config(['git' => $original]);
    Carbon::setTestNow(Carbon::parse(GIT_CONTRACT_NOW));
    Cache::flush();
    Http::swap(new HttpFactory(app('events')));
    Http::preventStrayRequests();
    foreach (['github', 'gitlab', 'bitbucket'] as $provider) {
        config([
            "git.providers.{$provider}.options.headers.User-Agent" => GIT_CONTRACT_AGENT,
            "git.providers.{$provider}.token" => null,
            "git.providers.{$provider}.webhook_secret" => null,
            "git.providers.{$provider}.rateLimits.enabled" => false,
        ]);
    }
    config(['git.providers.github.app.id' => null, 'git.providers.github.app.slug' => null]);
}

/** A decoded scenario argument: typed inputs, enums and credentials by their class name. */
function gitContractArg(mixed $arg): mixed
{
    if ($arg === '@key') {
        return gitContractKey();
    }
    if (! is_array($arg)) {
        return $arg;
    }
    if (count($arg) === 1 && is_string($type = array_key_first($arg))) {
        $value = $arg[$type];
        $named = fn (): array => array_map(gitContractArg(...), is_array($value) ? $value : []);
        $made = match ($type) {
            'NewBranch' => new NewBranch(...$named()),
            'NewComment' => new NewComment(...$named()),
            'NewFile' => new NewFile(...$named()),
            'NewPullRequest' => new NewPullRequest(...$named()),
            'NewRelease' => new NewRelease(...$named()),
            'NewRepository' => new NewRepository(...$named()),
            'NewReview' => new NewReview(...$named()),
            'NewReviewComment' => new NewReviewComment(...$named()),
            'NewTag' => new NewTag(...$named()),
            'NewWebhook' => new NewWebhook(...$named()),
            'NewWorkflowDispatch' => new NewWorkflowDispatch(...$named()),
            'UpdatedFile' => new UpdatedFile(...$named()),
            'InstallationTokenScope' => new InstallationTokenScope(...$named()),
            'MergeMethod' => MergeMethod::from($value),
            'CommentTarget' => CommentTarget::from($value),
            'ReviewEvent' => ReviewEvent::from($value),
            'DiffSide' => DiffSide::from($value),
            'WorkflowStatus' => WorkflowStatus::from($value),
            'WorkflowConclusion' => WorkflowConclusion::from($value),
            'Carbon' => Carbon::parse($value),
            'Token' => Token::from($value),
            'Password' => Password::fromLoginAndPassword(...$named()),
            'GithubApp' => GithubApp::for(...$named()),
            'GithubAppToken' => GithubAppToken::for(...$named()),
            'OauthToken' => OauthToken::for(...$named()),
            default => null,
        };
        if ($made !== null) {
            return $made;
        }
    }

    return array_map(gitContractArg(...), $arg);
}

/** A result as the twin compares it: DTOs as `toArray()`, collections as lists. */
function gitContractValue(mixed $value): mixed
{
    if ($value instanceof LazyCollection || $value instanceof Collection) {
        return array_map(gitContractValue(...), $value->all());
    }
    if ($value instanceof BatchResult) {
        return [
            'results' => array_map(gitContractValue(...), $value->results),
            'errors' => array_map(gitContractValue(...), $value->errors),
        ];
    }
    if (is_object($value) && method_exists($value, 'toArray')) {
        return $value->toArray();
    }
    if (is_array($value)) {
        return array_map(gitContractValue(...), $value);
    }

    return $value;
}

/** @return array<string, mixed> */
function gitContractError(Throwable $error): array
{
    $kind = match (true) {
        $error instanceof FeatureNotSupportedException => 'feature_not_supported',
        $error instanceof InvalidCredentialsException => 'invalid_credentials',
        $error instanceof OutOfScopeException => 'out_of_scope',
        $error instanceof RateLimitExceededException => 'rate_limit_exceeded',
        $error instanceof BatchRequestException => 'batch',
        $error instanceof RequestException => 'request',
        $error instanceof ConnectionException => 'connection',
        $error instanceof InvalidConfigurationException => 'invalid_configuration',
        $error instanceof InvalidArgumentException => 'invalid_argument',
        $error instanceof UnexpectedValueException => 'unexpected_value',
        default => 'unexpected:'.$error::class,
    };

    return $error instanceof RequestException
        ? ['kind' => $kind, 'status' => $error->response->status()]
        : ['kind' => $kind, 'message' => $error->getMessage()];
}

/**
 * Runs one scenario: config, credentials, scripted responses, then every call chain on one
 * provider instance.
 *
 * @param  array<string, mixed>  $scenario
 * @return array<string, mixed>
 */
function gitContractScenario(array $scenario): array
{
    gitContractBeforeEach();
    foreach ($scenario['config'] ?? [] as $key => $value) {
        config([$key => gitContractArg($value)]);
    }
    Event::fake([OauthTokenRefreshed::class]);

    $queue = array_map(fn (array $response): array => $response + ['status' => 200], $scenario['responses'] ?? []);
    $byUrl = array_values(array_filter($queue, fn (array $response): bool => isset($response['url'])));
    Http::fake(function (ClientRequest $request) use (&$queue, &$byUrl) {
        if ($byUrl !== []) {
            foreach ($byUrl as $index => $response) {
                if ($response['url'] === $request->url()) {
                    unset($byUrl[$index]);

                    return gitContractResponse($response);
                }
            }

            return Http::response(['message' => 'Not Found'], 404);
        }
        $response = array_shift($queue);

        return $response === null ? Http::response(['message' => 'Not Found'], 404) : gitContractResponse($response);
    });

    $credentials = isset($scenario['credentials']) ? gitContractArg($scenario['credentials']) : null;
    $results = [];
    try {
        $provider = Git::provider(ProviderName::from($scenario['provider']), $credentials);
        foreach ($scenario['calls'] as $chain) {
            try {
                $target = $provider;
                foreach ($chain as $step) {
                    $method = array_shift($step);
                    $target = $target->{$method}(...array_map(gitContractArg(...), $step));
                }
                $results[] = ['result' => gitContractValue($target)];
            } catch (Throwable $error) {
                $results[] = ['error' => gitContractError($error)];
            }
        }
    } catch (Throwable $error) {
        $results[] = ['error' => gitContractError($error)];
    }

    $requests = Http::recorded()->map(fn (array $pair): array => gitContractRequest($pair[0]))->values()->all();
    $events = collect(Event::dispatched(OauthTokenRefreshed::class))
        ->map(fn (array $event): array => [
            'event' => 'OauthTokenRefreshed',
            'accessToken' => $event[0]->accessToken,
            'refreshToken' => $event[0]->refreshToken,
            'rotated' => $event[0]->rotated(),
        ])->values()->all();

    $record = [
        'name' => $scenario['name'],
        'provider' => $scenario['provider'],
        ...(isset($scenario['config']) ? ['config' => $scenario['config']] : []),
        ...(isset($scenario['credentials']) ? ['credentials' => $scenario['credentials']] : []),
        'calls' => $scenario['calls'],
        'responses' => $scenario['responses'] ?? [],
        'requests' => $requests,
        'results' => $results,
    ];
    if ($events !== []) {
        $record['events'] = $events;
    }
    if ($byUrl !== [] || array_filter($scenario['responses'] ?? [], fn (array $r): bool => isset($r['url'])) !== []) {
        $record['unordered'] = true;
    }

    return $record;
}

/** @param array<string, mixed> $response */
function gitContractResponse(array $response): mixed
{
    return Http::response($response['body'] ?? '', $response['status'], $response['headers'] ?? []);
}

/** @return array<string, mixed> */
function gitContractRequest(ClientRequest $request): array
{
    $headers = [];
    foreach (['Accept', 'Content-Type', 'Authorization', 'User-Agent', 'X-GitHub-Api-Version', 'If-None-Match'] as $name) {
        if ($request->hasHeader($name)) {
            $value = $request->header($name)[0];
            if ($name === 'Authorization' && preg_match('/^Bearer eyJ[^.]+\.[^.]+\.[^.]+$/', $value) === 1) {
                $value = 'Bearer <jwt>';
            }
            $headers[$name] = $value;
        }
    }

    return [
        'method' => $request->method(),
        'url' => $request->url(),
        'headers' => $headers,
        'body' => $request->body(),
    ];
}

/** @return array<string, mixed> */
function ghRepo(int $id = 1296269, string $full = 'octocat/Hello-World', array $extra = []): array
{
    [$owner, $name] = explode('/', $full);

    return [
        'id' => $id, 'name' => $name, 'full_name' => $full, 'description' => 'A repo', 'private' => false,
        'default_branch' => 'main', 'language' => 'PHP', 'html_url' => "https://github.com/{$full}",
        'owner' => ['id' => 1, 'login' => $owner, 'avatar_url' => 'https://avatars.example/1'],
        'created_at' => '2011-01-26T19:01:12Z', 'pushed_at' => '2011-01-26T19:06:43Z',
        ...$extra,
    ];
}

/** @return array<string, mixed> */
function ghPull(int $number = 7, array $extra = []): array
{
    return [
        'id' => 100 + $number, 'number' => $number, 'title' => 'Add CI', 'body' => 'Adds a workflow.', 'state' => 'open',
        'head' => ['ref' => 'feature', 'sha' => str_repeat('a', 40), 'repo' => ['full_name' => 'fork/r']],
        'base' => ['ref' => 'main'], 'user' => ['login' => 'octocat', 'avatar_url' => 'https://avatars.example/1'],
        'html_url' => "https://github.com/o/r/pull/{$number}", 'created_at' => '2020-01-01T00:00:00Z', 'draft' => false,
        ...$extra,
    ];
}

/** @return array<string, mixed> */
function ghIssue(int $number = 3, array $extra = []): array
{
    return [
        'id' => 900 + $number, 'number' => $number, 'title' => "Bug {$number}", 'body' => 'Broken.', 'state' => 'open',
        'user' => ['login' => 'octocat', 'avatar_url' => 'https://avatars.example/1'],
        'html_url' => "https://github.com/o/r/issues/{$number}", 'created_at' => '2020-01-02T03:04:05+02:00',
        ...$extra,
    ];
}

/** @return array<string, mixed> */
function ghRelease(int $id = 5, array $extra = []): array
{
    return [
        'id' => $id, 'tag_name' => 'v1.0', 'name' => 'One', 'body' => 'Notes', 'draft' => false, 'prerelease' => true,
        'html_url' => 'https://github.com/o/r/releases/v1.0', 'created_at' => '2021-05-05T05:05:05Z', ...$extra,
    ];
}

/** @return array<string, mixed> */
function ghInstallation(int $id = 42): array
{
    return [
        'id' => $id, 'account' => ['login' => 'acme', 'type' => 'Organization'], 'repository_selection' => 'selected',
        'permissions' => ['contents' => 'write', 'metadata' => 'read'], 'suspended_at' => null,
    ];
}

/** @return array<string, mixed> */
function ghHook(int $id, string $url, array $events = ['push']): array
{
    return ['id' => $id, 'config' => ['url' => $url, 'content_type' => 'json'], 'events' => $events, 'active' => true];
}

/** @return array<string, mixed> */
function glProject(int $id = 7, string $path = 'group/sub/project'): array
{
    return [
        'id' => $id, 'path' => basename($path), 'path_with_namespace' => $path, 'description' => null,
        'default_branch' => 'main', 'visibility' => 'internal', 'web_url' => "https://gitlab.com/{$path}",
        'namespace' => ['id' => 3, 'path' => dirname($path), 'avatar_url' => null],
        'created_at' => '2020-01-01T00:00:00.000Z', 'last_activity_at' => '2020-02-01T10:00:00.123Z',
    ];
}

/** @return array<string, mixed> */
function glMr(int $iid = 4, array $extra = []): array
{
    return [
        'id' => 50, 'iid' => $iid, 'title' => 'Feature', 'description' => 'Body', 'state' => 'opened',
        'source_branch' => 'feature', 'target_branch' => 'main', 'author' => ['username' => 'root', 'avatar_url' => null],
        'web_url' => "https://gitlab.com/g/p/-/merge_requests/{$iid}", 'created_at' => '2020-01-01T00:00:00.000Z',
        'draft' => true, 'sha' => str_repeat('b', 40), ...$extra,
    ];
}

/** @return array<string, mixed> */
function glCommit(string $sha = 'c0ffee'): array
{
    return [
        'id' => $sha, 'message' => "Fix\n", 'author_name' => 'Jane', 'author_email' => 'jane@example.com',
        'web_url' => "https://gitlab.com/g/p/-/commit/{$sha}", 'authored_date' => '2020-03-03T03:03:03.000+01:00',
    ];
}

/** @return array<string, mixed> */
function bbRepo(string $full = 'team/repo'): array
{
    return [
        'uuid' => '{11111111-2222-3333-4444-555555555555}', 'full_name' => $full, 'description' => '', 'is_private' => true,
        'mainbranch' => ['name' => 'main'], 'language' => 'php', 'links' => ['html' => ['href' => "https://bitbucket.org/{$full}"]],
        'owner' => ['uuid' => '{owner}', 'username' => 'team', 'links' => ['avatar' => ['href' => 'https://avatars.example/team']]],
        'created_on' => '2019-01-01T00:00:00.000000+00:00', 'updated_on' => '2019-06-01T00:00:00.000000+00:00',
    ];
}

/** @return array<string, mixed> */
function bbPull(int $id = 9): array
{
    return [
        'id' => $id, 'title' => 'Change', 'description' => 'Desc', 'state' => 'DECLINED',
        'source' => ['branch' => ['name' => 'feature'], 'commit' => ['hash' => 'abc123'], 'repository' => ['full_name' => 'team/repo']],
        'destination' => ['branch' => ['name' => 'main']],
        'author' => ['display_name' => 'Ann', 'links' => ['avatar' => ['href' => 'https://avatars.example/ann']]],
        'links' => ['html' => ['href' => "https://bitbucket.org/team/repo/pull-requests/{$id}"]],
        'created_on' => '2020-01-01T00:00:00.000000+00:00',
    ];
}

/** @return list<array<string, mixed>> */
function gitContractGithubScenarios(): array
{
    $token = ['Token' => 'test-token'];
    $link = fn (string $url): array => ['Link' => "<{$url}>; rel=\"next\", <{$url}>; rel=\"last\""];
    $appToken = ['GithubAppToken' => ['appId' => '11', 'installationId' => '22', 'privateKey' => '@key']];
    $app = ['GithubApp' => ['appId' => '11', 'privateKey' => '@key']];
    $minted = ['status' => 201, 'body' => ['token' => 'installation-token', 'expires_at' => '2099-01-01T00:00:00Z']];
    $sha = str_repeat('d', 40);

    return [
        ['name' => 'user with rate limit headers', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['user']], [['rateLimit']]],
            'responses' => [['body' => snapshotData('github/user'), 'headers' => ['X-RateLimit-Limit' => '5000', 'X-RateLimit-Remaining' => '4990', 'X-RateLimit-Reset' => '1717243200']]]],
        ['name' => 'anonymous user call has no Authorization', 'provider' => 'github',
            'calls' => [[['user']], [['isAuthenticated']]],
            'responses' => [['body' => snapshotData('github/user'), 'headers' => ['RateLimit-Limit' => '60', 'RateLimit-Remaining' => '59', 'RateLimit-Used' => '1']]]],
        ['name' => 'repositories page with a next link', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['repositories', 5]]],
            'responses' => [['body' => [snapshotData('github/repository')], 'headers' => $link('https://api.github.com/user/repos?page=2')]]],
        ['name' => 'all repositories across pages', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['allRepositories', 2]]],
            'responses' => [
                ['body' => [ghRepo(1, 'o/a'), ghRepo(2, 'o/b')], 'headers' => $link('https://api.github.com/user/repos?page=2')],
                ['body' => [ghRepo(3, 'o/c', ['pushed_at' => null, 'description' => null, 'language' => null])]],
            ]],
        ['name' => 'repository', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['repository', 'octocat/Hello-World']], [['repo', 'octocat/Hello-World'], ['get']]],
            'responses' => [['body' => snapshotData('github/repository')], ['body' => ghRepo()]]],
        ['name' => 'repository path is guarded', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['repository', 'o/../x']], [['repo', 'o/%2e%2e/x']], [['repository', 'o/r?x=1']]]],
        ['name' => 'branches', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['branches', 'o/r', 2]]],
            'responses' => [['body' => snapshotData('github/branches')]]],
        ['name' => 'branch head', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['branch', 'octocat/Hello-World', 'featureA']], [['branch', 'o/r', 'feature/x y']]],
            'responses' => [['body' => snapshotData('github/git-ref')]]],
        ['name' => 'branch with a prefix match is refused', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['branch', 'o/r', 'main']], [['branch', 'o/r', 'main']]],
            'responses' => [
                ['body' => [['ref' => 'refs/heads/main-old', 'object' => ['sha' => $sha, 'type' => 'commit']]]],
                ['body' => ['ref' => 'refs/heads/main', 'object' => ['sha' => $sha, 'type' => 'tag']]],
            ]],
        ['name' => 'commits with every filter', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['commits', 'o/r'], ['branch', 'main'], ['author', 'octocat'], ['path', 'src/a b.php'], ['since', ['Carbon' => '2024-01-01T00:00:00+00:00']], ['until', '2024-02-01T00:00:00Z'], ['perPage', 2], ['get', 2]]],
            'responses' => [['body' => [snapshotData('github/commit')]]]],
        ['name' => 'commits first and collect', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['commits', 'o/r'], ['first']], [['commits', 'o/r'], ['collect']], [['commits', 'o/r'], ['perPage', 0]]],
            'responses' => [['body' => [snapshotData('github/commit')]], ['body' => []]]],
        ['name' => 'commits lazily across pages', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['commits', 'o/r'], ['perPage', 1], ['lazy']]],
            'responses' => [
                ['body' => [snapshotData('github/commit')], 'headers' => $link('https://api.github.com/repos/o/r/commits?page=2')],
                ['body' => [['sha' => $sha, 'commit' => ['message' => 'Two', 'author' => ['name' => 'B', 'email' => 'b@example.com', 'date' => '2020-01-01T00:00:00-05:00']]]]],
                ['body' => []],
            ]],
        ['name' => 'commit', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['commit', 'o/r', 'abc123']], [['repo', 'o/r'], ['commit', 'a b']]],
            'responses' => [['body' => snapshotData('github/commit')]]],
        ['name' => 'pull requests', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['pullRequests', 'o/r', 'closed', 5]], [['repo', 'o/r'], ['pullRequests']]],
            'responses' => [
                ['body' => [ghPull(7, ['state' => 'closed', 'merged_at' => '2020-02-02T00:00:00Z']), ghPull(8, ['state' => 'closed', 'user' => null, 'head' => ['ref' => 'x']])]],
                ['body' => [ghPull(9, ['draft' => true, 'body' => null])]],
            ]],
        ['name' => 'pull request', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['pullRequest', 'o/r', 7]], [['repo', 'o/r'], ['pullRequest', 7], ['get']], [['repo', 'o/r'], ['pullRequest', 0]]],
            'responses' => [['body' => ghPull(7)], ['body' => ghPull(7, ['state' => 'weird'])]]],
        ['name' => 'issues leave pull requests out', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['issues', 'o/r', 'all', 3]]],
            'responses' => [['body' => [ghIssue(1), ghIssue(2, ['pull_request' => ['url' => 'x']]), ghIssue(3, ['state' => 'closed', 'user' => null])], 'headers' => $link('https://api.github.com/repos/o/r/issues?page=2')]]],
        ['name' => 'issue and a pull request behind the issue endpoint', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['issue', 'o/r', 3]], [['issue', 'o/r', 4]]],
            'responses' => [['body' => ghIssue(3)], ['body' => ghIssue(4, ['pull_request' => ['url' => 'x']])]]],
        ['name' => 'tags and releases', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['tags', 'o/r']], [['releases', 'o/r', 2]]],
            'responses' => [
                ['body' => [['name' => 'v1.0', 'commit' => ['sha' => $sha, 'url' => 'https://api.github.com/repos/o/r/commits/'.$sha]], ['name' => 'v0.9']]],
                ['body' => [ghRelease(5), ghRelease(6, ['created_at' => null, 'name' => null, 'draft' => true])]],
            ]],
        ['name' => 'release by tag, then by id', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['release', 'o/r', 'v1.0']], [['release', 'o/r', '123']], [['release', 'o/r', 'missing']]],
            'responses' => [
                ['body' => ghRelease(5)],
                ['status' => 404, 'body' => ['message' => 'Not Found']], ['body' => ghRelease(123)],
                ['status' => 404, 'body' => ['message' => 'Not Found']],
            ]],
        ['name' => 'contents', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['contents', 'o/r', 'docs/read me.md', 'main']], [['contents', 'o/r', 'big.bin']], [['contents', 'o/r', 'src']], [['contents', 'o/r', '../etc/passwd']]],
            'responses' => [
                ['body' => ['path' => 'docs/read me.md', 'content' => "SGVs\nbG8=\n", 'sha' => 'f00', 'size' => 5, 'html_url' => 'https://github.com/o/r/blob/main/docs/read%20me.md', 'encoding' => 'base64']],
                ['body' => ['path' => 'big.bin', 'content' => '', 'sha' => 'b1b', 'size' => 2000000, 'encoding' => 'none']],
                ['body' => ['sha' => 'b1b', 'content' => 'YmlnIGZpbGU=', 'encoding' => 'base64']],
                ['body' => [['path' => 'src/a.php'], ['path' => 'src/b.php']]],
            ]],
        ['name' => 'compare', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['compare', 'o/r', 'main', 'feature/x']]],
            'responses' => [['body' => snapshotData('github/compare')]]],
        ['name' => 'contributors and languages', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['contributors', 'o/r', 1]], [['languages', 'o/r']]],
            'responses' => [
                ['body' => [['id' => 1, 'login' => 'octocat', 'avatar_url' => 'https://avatars.example/1', 'contributions' => 32]]],
                ['body' => ['PHP' => 12345, 'Rust' => 678]],
            ]],
        ['name' => 'activity with a cursor', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['activity', 'o/r', 'main', 2]], [['activity', 'o/r', null, 30, 'Y3Vyc29y']]],
            'responses' => [
                ['body' => snapshotData('github/activity'), 'headers' => ['Link' => '<https://api.github.com/repos/o/r/activity?per_page=2&after=Y3Vyc29yOnYy>; rel="next"']],
                ['body' => []],
            ]],
        ['name' => 'search repositories', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['searchRepositories', 'laravel stars:>10', 3]]],
            'responses' => [['body' => ['total_count' => 1, 'items' => [ghRepo(5, 'laravel/laravel')]]]]],
        ['name' => 'dispatch a workflow with run details', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['dispatchWorkflow', 'o/r', ['NewWorkflowDispatch' => ['workflow' => 'build.yml', 'ref' => 'main', 'inputs' => ['b' => 1, 'a' => 'x', 'c' => true]]]]], [['repo', 'o/r'], ['actions'], ['dispatch', '1234', 'refs/heads/main']]],
            'responses' => [['body' => snapshotData('github/dispatch-200')], ['status' => 204]]],
        ['name' => 'dispatch on enterprise server', 'provider' => 'github', 'credentials' => $token,
            'config' => ['git.providers.github.url' => 'https://ghe.example.com/api/v3/'],
            'calls' => [[['dispatchWorkflow', 'o/r', ['NewWorkflowDispatch' => ['workflow' => 'ci.yaml', 'ref' => 'v1']]]]],
            'responses' => [['status' => 204]]],
        ['name' => 'workflow runs with every filter', 'provider' => 'github', 'credentials' => $token,
            'calls' => [
                [['workflowRuns', 'o/r'], ['branch', 'main'], ['event', 'push'], ['status', ['WorkflowStatus' => 'completed']], ['actor', 'octocat'], ['headSha', $sha], ['createdAfter', ['Carbon' => '2024-01-01T02:00:00+02:00']], ['createdBefore', ['Carbon' => '2024-02-01T00:00:00Z']], ['excludePullRequests'], ['perPage', 50], ['get']],
                [['repo', 'o/r'], ['actions'], ['runs', 'build.yml'], ['status', ['WorkflowConclusion' => 'success']], ['createdAfter', ['Carbon' => '2024-03-01T00:00:00Z']], ['get', 2]],
                [['workflowRuns', 'o/r'], ['createdBefore', ['Carbon' => '2024-04-01T00:00:00Z']], ['first']],
                [['workflowRuns', 'o/r'], ['status', ['WorkflowStatus' => 'unknown']]],
            ],
            'responses' => [['body' => snapshotData('github/workflow-runs')], ['body' => ['total_count' => 0, 'workflow_runs' => []]], ['body' => snapshotData('github/workflow-runs')]]],
        ['name' => 'workflow run, jobs and cancel', 'provider' => 'github', 'credentials' => $token,
            'calls' => [
                [['workflowRun', 'o/r', '30433642']],
                [['workflowJobs', 'o/r', '30433642'], ['attempt', 2], ['get']],
                [['repo', 'o/r'], ['actions'], ['jobs', 7], ['allAttempts'], ['get']],
                [['workflowJobs', 'o/r', '1'], ['allAttempts'], ['attempt', 1]],
                [['workflowJobs', 'o/r', '1'], ['attempt', 0]],
                [['cancelWorkflowRun', 'o/r', '30433642']],
                [['repo', 'o/r'], ['actions'], ['cancel', '30433642']],
                [['repo', 'o/r'], ['actions'], ['run', 'abc']],
            ],
            'responses' => [
                ['body' => snapshotData('github/workflow-run')], ['body' => snapshotData('github/jobs')], ['body' => ['total_count' => 0, 'jobs' => []]],
                ['status' => 202, 'body' => []], ['status' => 409, 'body' => ['message' => 'Cannot cancel a workflow run that is completed.']],
            ]],
        ['name' => 'create a repository', 'provider' => 'github', 'credentials' => $token,
            'calls' => [
                [['createRepository', ['NewRepository' => ['name' => 'new-repo', 'private' => true, 'description' => 'D', 'autoInit' => true]]]],
                [['createRepository', ['NewRepository' => ['name' => 'svc', 'owner' => 'acme', 'template' => 'acme/template', 'defaultBranch' => 'trunk']]]],
                [['createRepository', ['NewRepository' => ['name' => 'denied', 'owner' => 'acme']]]],
                [['createRepository', ['NewRepository' => ['name' => 'limited']]]],
            ],
            'responses' => [
                ['status' => 201, 'body' => ghRepo(10, 'octocat/new-repo')],
                ['status' => 201, 'body' => ghRepo(11, 'acme/svc')], ['status' => 201, 'body' => ['name' => 'trunk']],
                ['status' => 403, 'body' => ['message' => 'Resource not accessible by integration']],
                ['status' => 403, 'body' => ['message' => 'slow down'], 'headers' => ['Retry-After' => '60']],
            ]],
        ['name' => 'create a branch and a tag', 'provider' => 'github', 'credentials' => $token,
            'calls' => [
                [['createBranch', 'o/r', ['NewBranch' => ['name' => 'feature', 'fromRef' => 'main']]]],
                [['repo', 'o/r'], ['createBranch', ['NewBranch' => ['name' => 'hotfix', 'fromRef' => $sha]]]],
                [['createTag', 'o/r', ['NewTag' => ['name' => 'v2', 'ref' => 'main']]]],
            ],
            'responses' => [
                ['body' => ['sha' => $sha]], ['status' => 201, 'body' => ['ref' => 'refs/heads/feature']],
                ['status' => 201, 'body' => ['ref' => 'refs/heads/hotfix']],
                ['body' => ['sha' => $sha]], ['status' => 201, 'body' => ['ref' => 'refs/tags/v2', 'url' => 'https://api.github.com/repos/o/r/git/refs/tags/v2', 'object' => ['sha' => $sha]]],
            ]],
        ['name' => 'create and update a file', 'provider' => 'github', 'credentials' => $token,
            'calls' => [
                [['createFile', 'o/r', ['NewFile' => ['path' => 'docs/new file.md', 'content' => "# Hi\n", 'message' => 'Add docs', 'branch' => 'main']]]],
                [['updateFile', 'o/r', ['UpdatedFile' => ['path' => 'a.txt', 'content' => 'ü', 'message' => 'Edit', 'branch' => 'main', 'sha' => 'f00']]]],
            ],
            'responses' => [
                ['status' => 201, 'body' => ['commit' => ['sha' => $sha, 'message' => 'Add docs', 'html_url' => 'https://github.com/o/r/commit/'.$sha, 'author' => ['name' => 'Bot', 'email' => 'bot@example.com', 'date' => '2024-05-05T05:05:05Z']]]],
                ['body' => ['commit' => ['sha' => $sha, 'message' => 'Edit']]],
            ]],
        ['name' => 'open, close, approve and review pull requests', 'provider' => 'github', 'credentials' => $token,
            'calls' => [
                [['createPullRequest', 'o/r', ['NewPullRequest' => ['title' => 'T', 'head' => 'feature', 'base' => 'main']]]],
                [['closePullRequest', 'o/r', 7]],
                [['approvePullRequest', 'o/r', 7]],
                [['repo', 'o/r'], ['pullRequest', 7], ['approve', 'LGTM']],
                [['reviewPullRequest', 'o/r', 7, ['NewReview' => ['event' => ['ReviewEvent' => 'request_changes'], 'body' => 'Please fix', 'comments' => [
                    ['NewReviewComment' => ['path' => 'a.php', 'line' => 10, 'body' => 'here']],
                    ['NewReviewComment' => ['path' => 'b.php', 'line' => 20, 'body' => 'span', 'side' => ['DiffSide' => 'left'], 'startLine' => 18]],
                ]]]]],
                [['repo', 'o/r'], ['pullRequest', 7], ['review', ['NewReview' => ['event' => ['ReviewEvent' => 'approve']]]]],
            ],
            'responses' => [
                ['status' => 201, 'body' => ghPull(12)], ['body' => ghPull(7, ['state' => 'closed'])],
                ['body' => ['state' => 'APPROVED']], ['body' => []],
                ['body' => ['id' => 80, 'state' => 'CHANGES_REQUESTED', 'body' => 'Please fix', 'user' => ['login' => 'rev'], 'html_url' => 'https://github.com/o/r/pull/7#r80', 'submitted_at' => '2024-01-01T00:00:00Z']],
                ['body' => ['id' => 81, 'state' => 'APPROVED', 'body' => '', 'user' => ['login' => '']]],
            ]],
        ['name' => 'pull request reviews across pages', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['pullRequestReviews', 'o/r', 7, 1, 3]], [['repo', 'o/r'], ['pullRequest', 7], ['reviews']]],
            'responses' => [
                ['body' => [['id' => 1, 'state' => 'COMMENTED', 'body' => 'a', 'user' => ['login' => 'x'], 'submitted_at' => '2024-01-01T00:00:00Z']], 'headers' => $link('https://api.github.com/repos/o/r/pulls/7/reviews?page=2')],
                ['body' => [['id' => 2, 'state' => 'APPROVED', 'body' => null, 'submitted_at' => null]]],
                ['body' => []],
                ['body' => [['id' => 10, 'body' => 'nit', 'path' => 'a.php', 'line' => 3, 'side' => 'RIGHT', 'pull_request_review_id' => 1, 'user' => ['login' => 'x'], 'created_at' => '2024-01-01T00:00:00Z'], ['id' => 11, 'body' => 'old', 'path' => 'b.php', 'line' => null, 'side' => 'LEFT']]],
                ['body' => []], ['body' => []], ['body' => []],
            ]],
        ['name' => 'merge and comment', 'provider' => 'github', 'credentials' => $token,
            'calls' => [
                [['mergePullRequest', 'o/r', 7, ['MergeMethod' => 'squash'], $sha, 'Title']],
                [['repo', 'o/r'], ['pullRequest', 7], ['merge']],
                [['comment', 'o/r', ['NewComment' => ['number' => 3, 'body' => 'Thanks!']]]],
                [['repo', 'o/r'], ['pullRequest', 7], ['comment', 'On the PR']],
            ],
            'responses' => [
                ['body' => ['sha' => $sha, 'merged' => true]], ['body' => ['merged' => true]],
                ['status' => 201, 'body' => ['id' => 55, 'body' => 'Thanks!', 'user' => ['login' => 'octocat', 'avatar_url' => 'https://avatars.example/1'], 'html_url' => 'https://github.com/o/r/issues/3#c55', 'created_at' => '2024-01-01T00:00:00Z']],
                ['status' => 201, 'body' => ['id' => 56, 'body' => 'On the PR', 'created_at' => '2024-01-01T00:00:00Z']],
            ]],
        ['name' => 'create a release', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['createRelease', 'o/r', ['NewRelease' => ['tagName' => 'v1.0', 'name' => 'One', 'draft' => true]]]]],
            'responses' => [['status' => 201, 'body' => ghRelease(5, ['draft' => true])]]],
        ['name' => 'webhooks', 'provider' => 'github', 'credentials' => $token,
            'calls' => [
                [['createWebhook', 'o/r', ['NewWebhook' => ['url' => 'https://example.com/hook', 'events' => ['push', 'pull_request'], 'secret' => 'hook-secret']]]],
                [['deleteWebhook', 'o/r', '12']],
                [['listWebhooks', 'o/r']],
                [['deleteWebhook', 'o/r', '{abc}']],
            ],
            'responses' => [
                ['status' => 201, 'body' => ghHook(12, 'https://example.com/hook', ['push', 'pull_request'])],
                ['status' => 204],
                ['body' => [ghHook(1, 'https://a.example/h')], 'headers' => $link('https://api.github.com/repos/o/r/hooks?page=2')],
                ['body' => [['id' => 2, 'config' => [], 'active' => false]]],
            ]],
        ['name' => 'webhook lifecycle', 'provider' => 'github', 'credentials' => $token,
            'config' => ['git.providers.github.webhook_secret' => 'configured-secret'],
            'calls' => [
                [['repo', 'o/r'], ['webhooks'], ['register', 'https://example.com/hook', ['push']]],
                [['repo', 'o/r'], ['webhooks'], ['register', 'https://a.example/h', ['pull_request']]],
                [['repo', 'o/r'], ['webhooks'], ['register', 'https://new.example/h', ['push', 'push']]],
                [['repo', 'o/r'], ['webhooks'], ['registered', 'https://a.example/h']],
                [['repo', 'o/r'], ['webhooks'], ['deleteByUrl', 'https://a.example/h']],
                [['repo', 'o/r'], ['webhooks'], ['delete', '9']],
                [['repo', 'o/r'], ['webhooks'], ['register']],
            ],
            'responses' => [
                ['body' => [ghHook(1, 'https://example.com/hook')]],
                ['body' => [ghHook(2, 'https://a.example/h')]],
                ['body' => []], ['status' => 201, 'body' => ghHook(3, 'https://new.example/h')],
                ['body' => [ghHook(2, 'https://a.example/h')]],
                ['body' => [ghHook(2, 'https://a.example/h'), ghHook(4, 'https://a.example/h')]], ['status' => 204], ['status' => 204],
                ['status' => 204],
            ]],
        ['name' => 'installation repositories with a minted token', 'provider' => 'github', 'credentials' => $appToken,
            'calls' => [[['installationRepositories', 2]], [['allInstallationRepositories']], [['cloneUrlForRepository', 'o/r', 'ignored', $appToken]]],
            'responses' => [
                $minted,
                ['body' => ['total_count' => 1, 'repositories' => [ghRepo(1, 'acme/a')]]],
                ['body' => ['total_count' => 1, 'repositories' => [ghRepo(2, 'acme/b')]]],
            ]],
        ['name' => 'scoped installation tokens', 'provider' => 'github',
            'config' => ['git.providers.github.url' => 'https://ghe.example.com/api/v3'],
            'credentials' => ['GithubAppToken' => ['appId' => '11', 'installationId' => '22', 'privateKey' => '@key', 'scope' => ['InstallationTokenScope' => ['repositoryIds' => ['9', '3'], 'repositories' => ['acme/web', 'api'], 'permissions' => ['contents' => 'read']]]]],
            'calls' => [[['user']]],
            'responses' => [$minted, ['body' => snapshotData('github/user')]]],
        ['name' => 'an empty token scope is refused', 'provider' => 'github',
            'credentials' => ['GithubAppToken' => ['appId' => '11', 'installationId' => '22', 'privateKey' => '@key', 'scope' => ['InstallationTokenScope' => []]]],
            'calls' => [[['user']]]],
        ['name' => 'installation token failures', 'provider' => 'github', 'credentials' => $appToken,
            'calls' => [[['user']], [['user']], [['user']], [['user']]],
            'responses' => [
                ['status' => 404, 'body' => ['message' => 'Not Found']],
                ['status' => 422, 'body' => ['message' => 'Unprocessable']],
                ['status' => 401, 'body' => ['message' => 'Bad credentials']],
                ['status' => 201, 'body' => ['expires_at' => '2099-01-01T00:00:00Z']],
            ]],
        ['name' => 'installations as the app', 'provider' => 'github', 'credentials' => $app,
            'config' => ['git.providers.github.app.slug' => 'my app'],
            'calls' => [
                [['installation', '42']], [['installations'], ['find', '43']],
                [['listInstallations', 2]], [['installations'], ['forOrganization', 'acme']], [['userInstallation', 'octo cat']],
                [['installUrl']], [['installations'], ['installUrl', 'st ate/1']], [['installation', '4x']],
                [['installationRepositories']],
            ],
            'responses' => [
                ['body' => ghInstallation(42)],
                ['body' => ['id' => 43, 'account' => ['login' => 'octo'], 'repository_selection' => 'all', 'permissions' => ['issues' => 'write', 'odd' => 1], 'suspended_at' => '2024-01-01T00:00:00Z']],
                ['body' => [ghInstallation(42), ['id' => '44', 'suspended_at' => 'not a date']]],
                ['body' => ghInstallation(45)],
            ]],
        ['name' => 'install url on enterprise server', 'provider' => 'github', 'credentials' => $app,
            'config' => ['git.providers.github.url' => 'https://ghe.example.com:8443/api/v3', 'git.providers.github.app.slug' => 'bot'],
            'calls' => [[['installUrl', 'x']], [['cloneUrlForRepository', 'o/r', 'u', ['Token' => 'p@ss:w/rd']]]]],
        ['name' => 'install url without a slug', 'provider' => 'github', 'credentials' => $app,
            'calls' => [[['installUrl']]]],
        ['name' => 'clone urls', 'provider' => 'github',
            'calls' => [[['cloneUrlForRepository', 'o/r', 'me', ['Token' => 'secret token']]], [['repo', 'o/r'], ['cloneUrl', 'me', $app]]]],
        ['name' => 'oauth refresh with rotation', 'provider' => 'github',
            'credentials' => ['OauthToken' => ['accessToken' => 'old-access', 'refreshToken' => 'refresh-1', 'clientId' => 'client', 'clientSecret' => 'client-secret', 'tokenUrl' => 'https://github.com/login/oauth/access_token', 'expiresAt' => ['Carbon' => '2000-01-01T00:00:00Z']]],
            'calls' => [[['user']], [['user']]],
            'responses' => [
                ['body' => ['access_token' => 'new-access', 'expires_in' => 28800, 'refresh_token' => 'refresh-2']],
                ['body' => snapshotData('github/user')], ['body' => snapshotData('github/user')],
            ]],
        ['name' => 'oauth refresh refused', 'provider' => 'gitlab',
            'credentials' => ['OauthToken' => ['accessToken' => 'old', 'refreshToken' => 'refresh-x', 'clientId' => 'c', 'clientSecret' => 's', 'tokenUrl' => 'https://gitlab.example.com/oauth/token']],
            'calls' => [[['user']], [['user']], [['user']]],
            'responses' => [
                ['status' => 400, 'body' => ['error' => 'invalid_grant']],
                ['status' => 401, 'body' => ['error' => 'invalid_client']],
                ['body' => ['token_type' => 'bearer']],
            ]],
        ['name' => 'a still-valid oauth token is used as is', 'provider' => 'gitlab',
            'credentials' => ['OauthToken' => ['accessToken' => 'still-good', 'refreshToken' => 'refresh-y', 'clientId' => 'c', 'clientSecret' => 's', 'tokenUrl' => 'https://gitlab.com/oauth/token', 'expiresAt' => ['Carbon' => '2099-01-01T00:00:00Z']]],
            'calls' => [[['user']]],
            'responses' => [['body' => snapshotData('gitlab/user')]]],
        ['name' => 'a 401 reads as rejected or missing credentials', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['user']], [['repository', 'o/r']]],
            'responses' => [['status' => 401, 'body' => ['message' => 'Bad credentials']], ['status' => 500, 'body' => ['message' => 'boom']]]],
        ['name' => 'anonymous 401', 'provider' => 'github',
            'calls' => [[['user']], [['createBranch', 'o/r', ['NewBranch' => ['name' => 'x', 'fromRef' => 'main']]]]],
            'responses' => [['status' => 401, 'body' => ['message' => 'Requires authentication']]]],
        ['name' => 'conditional requests', 'provider' => 'github', 'credentials' => $token,
            'config' => ['git.cache.enabled' => true],
            'calls' => [[['user']], [['user']]],
            'responses' => [
                ['body' => snapshotData('github/user'), 'headers' => ['ETag' => 'W/"abc"']],
                ['status' => 304, 'body' => ''],
            ]],
        ['name' => 'reads retry, writes do not', 'provider' => 'github', 'credentials' => $token,
            'config' => ['git.providers.github.retry.times' => 3],
            'calls' => [[['user']], [['closePullRequest', 'o/r', 1]]],
            'responses' => [
                ['status' => 502, 'body' => ''], ['status' => 429, 'body' => ''], ['body' => snapshotData('github/user')],
                ['status' => 503, 'body' => ['message' => 'unavailable']],
            ]],
        ['name' => 'page size is bounded', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['repositories', 0]], [['repositories', 500]]],
            'responses' => [['body' => []]]],
        ['name' => 'batch reads', 'provider' => 'github', 'credentials' => $token,
            'config' => ['git.batch.concurrency' => 2],
            'calls' => [
                [['batch'], ['repositories', ['o/a', 'o/b', 'o/c']]],
                [['batch'], ['languages', ['o/a']]],
                [['batch'], ['contents', 'o/a', ['README.md', 'dir'], 'dev']],
                [['batch'], ['pullRequest', ['first' => 'o/a#1', 'second' => 'o/b#2']]],
                [['batch'], ['pullRequest', ['bad' => 'o/a#0']]],
                [['batch'], ['repositories', ['o/a', 'o/c']], ['throwOnError']],
            ],
            'responses' => [
                ['url' => 'https://api.github.com/repos/o/a', 'body' => ghRepo(1, 'o/a')],
                ['url' => 'https://api.github.com/repos/o/b', 'status' => 404, 'body' => ['message' => 'Not Found']],
                ['url' => 'https://api.github.com/repos/o/c', 'body' => ghRepo(3, 'o/c')],
                ['url' => 'https://api.github.com/repos/o/a/languages', 'body' => ['PHP' => 10]],
                ['url' => 'https://api.github.com/repos/o/a/contents/README.md?ref=dev', 'body' => ['path' => 'README.md', 'content' => 'aGk=', 'sha' => 's', 'size' => 2]],
                ['url' => 'https://api.github.com/repos/o/a/contents/dir?ref=dev', 'body' => [['path' => 'dir/x']]],
                ['url' => 'https://api.github.com/repos/o/a/pulls/1', 'body' => ghPull(1)],
                ['url' => 'https://api.github.com/repos/o/b/pulls/2', 'body' => ghPull(2)],
                ['url' => 'https://api.github.com/repos/o/a', 'body' => ghRepo(1, 'o/a')],
                ['url' => 'https://api.github.com/repos/o/c', 'status' => 500, 'body' => ''],
            ]],
        ['name' => 'capabilities and features', 'provider' => 'github', 'credentials' => $token,
            'calls' => [[['name']], [['description']], [['features']], [['supports', Feature::Compare]], [['featureInfo']], [['featureMatrix']], [['capabilities']], [['supportsAll']], [['supportsAny']]]],
        ['name' => 'unsupported credentials', 'provider' => 'github', 'credentials' => ['Password' => ['login' => 'me', 'password' => 'pw']],
            'calls' => [[['user']]]],
    ];
}

/** @return list<array<string, mixed>> */
function gitContractGitlabScenarios(): array
{
    $token = ['Token' => 'gl-token'];
    $next = ['X-Next-Page' => '2', 'X-Page' => '1'];

    return [
        ['name' => 'gitlab user and repositories', 'provider' => 'gitlab', 'credentials' => $token,
            'calls' => [[['user']], [['repositories', 2]], [['allRepositories', 1]], [['repository', 'group/sub/project']]],
            'responses' => [
                ['body' => snapshotData('gitlab/user')],
                ['body' => [snapshotData('gitlab/repository')], 'headers' => $next],
                ['body' => [glProject(1)], 'headers' => $next], ['body' => [glProject(2)], 'headers' => ['X-Page' => '2']],
                ['body' => glProject()],
            ]],
        ['name' => 'gitlab branches, commits and refs', 'provider' => 'gitlab', 'credentials' => $token,
            'calls' => [
                [['branches', 'g/p']], [['branch', 'g/p', 'feature/x']], [['branch', 'g/p', 'gone']],
                [['commits', 'g/p'], ['branch', 'main'], ['author', 'jane'], ['path', 'a/b'], ['since', '2024-01-01T00:00:00Z'], ['until', '2024-01-02T00:00:00Z'], ['get']],
                [['commit', 'g/p', 'v1.0/rc']],
            ],
            'responses' => [
                ['body' => snapshotData('gitlab/branches')],
                ['body' => ['name' => 'feature/x', 'commit' => ['id' => 'abc']]], ['body' => ['name' => 'gone']],
                ['body' => [snapshotData('gitlab/commit')]],
                ['body' => glCommit()],
            ]],
        ['name' => 'gitlab merge requests and issues', 'provider' => 'gitlab', 'credentials' => $token,
            'calls' => [
                [['pullRequests', 'g/p']], [['pullRequests', 'g/p', 'merged']], [['pullRequest', 'g/p', 4]],
                [['issues', 'g/p', 'closed']], [['issue', 'g/p', 2]],
            ],
            'responses' => [
                ['body' => [glMr(4), glMr(5, ['state' => 'locked', 'author' => null, 'sha' => null, 'last_commit' => ['id' => 'lc']])], 'headers' => ['X-Page' => '1']],
                ['body' => [glMr(6, ['state' => 'merged'])]],
                ['body' => glMr(4)],
                ['body' => [['id' => 1, 'iid' => 2, 'title' => 'Bug', 'description' => null, 'state' => 'closed', 'created_at' => '2020-01-01T00:00:00Z']]],
                ['body' => ['id' => 1, 'iid' => 2, 'title' => 'Bug', 'state' => 'opened', 'author' => ['username' => 'jane'], 'web_url' => 'https://gitlab.com/g/p/-/issues/2', 'created_at' => '2020-01-01T00:00:00Z']],
            ]],
        ['name' => 'gitlab tags, releases, contents and compare', 'provider' => 'gitlab', 'credentials' => $token,
            'calls' => [
                [['tags', 'g/p']], [['releases', 'g/p']], [['release', 'g/p', 'v1.0']], [['contents', 'g/p', 'docs/a b.md']], [['contents', 'g/p', 'x', 'dev']],
                [['compare', 'g/p', 'main', 'feature']],
            ],
            'responses' => [
                ['body' => [['name' => 'v1.0', 'commit' => ['id' => 'abc']], ['name' => 'v0']]],
                ['body' => [['tag_name' => 'v1.0', 'name' => 'One', 'description' => 'D', 'upcoming_release' => true, '_links' => ['self' => 'https://gitlab.com/g/p/-/releases/v1.0'], 'created_at' => '2021-01-01T00:00:00Z']]],
                ['body' => ['tag_name' => 'v1.0']],
                ['body' => ['file_path' => 'docs/a b.md', 'content' => 'aGVsbG8=', 'blob_id' => 'b1', 'size' => 5]],
                ['body' => ['file_path' => 'x']],
                ['body' => ['commits' => [glCommit('c1'), glCommit('c2')], 'diffs' => [['new_path' => 'a', 'new_file' => true], ['new_path' => 'b', 'deleted_file' => true], ['new_path' => 'c']]]],
            ]],
        ['name' => 'gitlab contributors, languages and search', 'provider' => 'gitlab', 'credentials' => $token,
            'calls' => [[['contributors', 'g/p']], [['languages', 'g/p']], [['searchRepositories', 'my project']]],
            'responses' => [
                ['body' => [['name' => 'Jane', 'email' => 'jane@example.com', 'commits' => 3], ['name' => 'Anon']]],
                ['body' => ['PHP' => 66.66, 'Blade' => 33.34, 'Shell' => 0.4]],
                ['body' => [glProject()]],
            ]],
        ['name' => 'gitlab writes', 'provider' => 'gitlab', 'credentials' => $token,
            'calls' => [
                [['createRepository', ['NewRepository' => ['name' => 'svc', 'owner' => '12', 'autoInit' => true, 'defaultBranch' => 'trunk']]]],
                [['createRepository', ['NewRepository' => ['name' => 'svc', 'owner' => 'acme']]]],
                [['createRepository', ['NewRepository' => ['name' => 'svc', 'template' => 'a/b']]]],
                [['createBranch', 'g/p', ['NewBranch' => ['name' => 'feat', 'fromRef' => 'main']]]],
                [['createFile', 'g/p', ['NewFile' => ['path' => 'a b.txt', 'content' => 'hi', 'message' => 'Add', 'branch' => 'main']]]],
                [['updateFile', 'g/p', ['UpdatedFile' => ['path' => 'a.txt', 'content' => 'yo', 'message' => 'Edit', 'branch' => 'main', 'sha' => 'ignored']]]],
                [['createPullRequest', 'g/p', ['NewPullRequest' => ['title' => 'T', 'head' => 'feat', 'base' => 'main', 'body' => 'B']]]],
                [['comment', 'g/p', ['NewComment' => ['number' => 2, 'body' => 'On issue', 'target' => ['CommentTarget' => 'issue']]]]],
                [['repo', 'g/p'], ['pullRequest', 4], ['comment', 'On MR']],
                [['comment', 'g/p', ['NewComment' => ['number' => 2, 'body' => 'Where?']]]],
                [['createRelease', 'g/p', ['NewRelease' => ['tagName' => 'v2', 'body' => 'Notes']]]],
                [['createTag', 'g/p', ['NewTag' => ['name' => 'v2', 'ref' => 'main']]]],
                [['closePullRequest', 'g/p', 4]],
            ],
            'responses' => [
                ['status' => 201, 'body' => glProject(9, 'grp/svc')],
                ['status' => 201, 'body' => ['name' => 'feat', 'commit' => ['id' => 'x']]],
                ['status' => 201, 'body' => glCommit('c3')], ['status' => 201, 'body' => glCommit('c4')],
                ['status' => 201, 'body' => glMr(8)],
                ['status' => 201, 'body' => ['id' => 70, 'body' => 'On issue', 'author' => ['username' => 'jane', 'avatar_url' => 'https://a.example/j'], 'created_at' => '2024-01-01T00:00:00Z']],
                ['status' => 201, 'body' => ['id' => 71, 'body' => 'On MR', 'created_at' => '2024-01-01T00:00:00Z']],
                ['status' => 201, 'body' => ['tag_name' => 'v2', 'description' => 'Notes']],
                ['status' => 201, 'body' => ['name' => 'v2', 'commit' => ['id' => 'abc']]],
            ]],
        ['name' => 'gitlab webhooks', 'provider' => 'gitlab', 'credentials' => $token,
            'calls' => [
                [['createWebhook', 'g/p', ['NewWebhook' => ['url' => 'https://example.com/h', 'events' => ['push', 'pull_request', 'pipeline_events'], 'secret' => 's3cret']]]],
                [['createWebhook', 'g/p', ['NewWebhook' => ['url' => 'https://example.com/h', 'active' => false]]]],
                [['createWebhook', 'g/p', ['NewWebhook' => ['url' => 'https://example.com/h', 'events' => ['Push Hook']]]]],
                [['listWebhooks', 'g/p']],
                [['deleteWebhook', 'g/p', '5']],
                [['repo', 'g/p'], ['webhooks'], ['register', 'https://example.com/h', ['merge_requests_events', 'push']]],
            ],
            'responses' => [
                ['status' => 201, 'body' => ['id' => 5, 'url' => 'https://example.com/h', 'push_events' => true, 'merge_requests_events' => true, 'issues_events' => false, 'pipeline_events' => true]],
                ['body' => [['id' => 5, 'url' => 'https://example.com/h', 'tag_push_events' => true, 'push_events' => true, 'alert_status' => 'disabled'], ['id' => 6]]],
                ['status' => 204],
                ['body' => [['id' => 5, 'url' => 'https://example.com/h', 'merge_requests_events' => true, 'push_events' => true]]],
            ]],
        ['name' => 'gitlab clone urls and unsupported features', 'provider' => 'gitlab', 'credentials' => $token,
            'config' => ['git.providers.gitlab.url' => 'https://gitlab.example.com/'],
            'calls' => [[['cloneUrlForRepository', 'g/p', 'me', ['Token' => 'tok']]], [['dispatchWorkflow', 'g/p', ['NewWorkflowDispatch' => ['workflow' => 'a.yml', 'ref' => 'main']]]], [['installUrl']], [['installations'], ['all']], [['activity', 'g/p']], [['repository', 'g/p']]],
            'responses' => [['body' => glProject(1, 'g/p')]]],
    ];
}

/** @return list<array<string, mixed>> */
function gitContractBitbucketScenarios(): array
{
    $token = ['Token' => 'bb-token'];

    return [
        ['name' => 'bitbucket reads', 'provider' => 'bitbucket', 'credentials' => $token,
            'calls' => [[['user']], [['repositories', 2]], [['repository', 'team/repo']], [['branches', 'team/repo']], [['branch', 'team/repo', 'main']], [['branch', 'team/repo', 'x']]],
            'responses' => [
                ['body' => snapshotData('bitbucket/user')],
                ['body' => ['values' => [bbRepo()], 'next' => 'https://api.bitbucket.org/2.0/repositories?page=2']],
                ['body' => snapshotData('bitbucket/repository')],
                ['body' => snapshotData('bitbucket/branches')],
                ['body' => ['name' => 'main', 'target' => ['hash' => 'abc']]], ['body' => ['name' => 'x']],
            ]],
        ['name' => 'bitbucket commits', 'provider' => 'bitbucket', 'credentials' => $token,
            'calls' => [
                [['commits', 'team/repo'], ['branch', 'main'], ['path', 'src'], ['get']],
                [['commits', 'team/repo'], ['since', '2024-01-01T00:00:00Z'], ['author', 'x'], ['get']],
                [['commit', 'team/repo', 'abc']],
            ],
            'responses' => [
                ['body' => ['values' => [snapshotData('bitbucket/commit')]]],
                ['body' => ['hash' => 'abc', 'message' => 'm', 'date' => '2020-01-01T00:00:00+00:00', 'author' => ['raw' => 'Jane Doe <jane@example.com>']]],
            ]],
        ['name' => 'bitbucket pull requests', 'provider' => 'bitbucket', 'credentials' => $token,
            'calls' => [[['pullRequests', 'team/repo', 'closed', 100]], [['pullRequests', 'team/repo', 'merged']], [['pullRequests', 'team/repo', 'superseded']], [['pullRequest', 'team/repo', 9]]],
            'responses' => [
                ['body' => ['values' => [bbPull()], 'next' => 'x']], ['body' => ['values' => []]], ['body' => ['values' => []]],
                ['body' => bbPull()],
            ]],
        ['name' => 'bitbucket writes', 'provider' => 'bitbucket', 'credentials' => $token,
            'calls' => [
                [['createRepository', ['NewRepository' => ['name' => 'new', 'owner' => 'team', 'private' => true]]]],
                [['createRepository', ['NewRepository' => ['name' => 'new', 'autoInit' => true]]]],
                [['createPullRequest', 'team/repo', ['NewPullRequest' => ['title' => 'T', 'head' => 'f', 'base' => 'main']]]],
                [['comment', 'team/repo', ['NewComment' => ['number' => 9, 'body' => 'Hi']]]],
                [['comment', 'team/repo', ['NewComment' => ['number' => 9, 'body' => 'Hi', 'target' => ['CommentTarget' => 'issue']]]]],
                [['closePullRequest', 'team/repo', 9]],
                [['issues', 'team/repo']],
            ],
            'responses' => [
                ['status' => 201, 'body' => bbRepo('team/new')],
                ['status' => 201, 'body' => bbPull(10)],
                ['status' => 201, 'body' => ['id' => 3, 'content' => ['raw' => 'Hi'], 'user' => ['display_name' => 'Ann'], 'links' => ['html' => ['href' => 'https://bitbucket.org/c/3']], 'created_on' => '2024-01-01T00:00:00.000000+00:00']],
            ]],
        ['name' => 'bitbucket webhooks', 'provider' => 'bitbucket', 'credentials' => $token,
            'calls' => [
                [['createWebhook', 'team/repo', ['NewWebhook' => ['url' => 'https://example.com/h', 'events' => ['push', 'pull_request', 'issue:created'], 'secret' => 'sig']]]],
                [['listWebhooks', 'team/repo']],
                [['deleteWebhook', 'team/repo', '{11111111-2222-3333-4444-555555555555}']],
                [['deleteWebhook', 'team/repo', '12']],
                [['repo', 'team/repo'], ['webhooks'], ['register', 'https://example.com/h', ['pull_request']]],
            ],
            'responses' => [
                ['status' => 201, 'body' => ['uuid' => '{11111111-2222-3333-4444-555555555555}', 'url' => 'https://example.com/h', 'active' => true]],
                ['body' => ['values' => [['uuid' => '{a}', 'url' => 'https://example.com/h', 'events' => ['repo:push', 'pullrequest:created', 'pullrequest:updated', 'pullrequest:fulfilled', 'pullrequest:rejected']], ['uuid' => '{b}', 'events' => ['pullrequest:created', 'repo:push'], 'active' => false]], 'next' => 'more']],
                ['body' => ['values' => []]],
                ['status' => 204],
                ['body' => ['values' => [['uuid' => '{a}', 'url' => 'https://example.com/h', 'events' => ['pullrequest:updated', 'pullrequest:created', 'pullrequest:rejected', 'pullrequest:fulfilled']]]]],
            ]],
        ['name' => 'bitbucket clone url', 'provider' => 'bitbucket',
            'calls' => [[['cloneUrlForRepository', 'team/repo', 'jane doe', ['Token' => 'app-pass']]], [['cloneUrlForRepository', 'team/repo', 'jane', ['Password' => ['login' => 'jane', 'password' => 'p@ss:w/rd']]]], [['languages', 'team/repo']], [['batch'], ['languages', ['team/repo']]]]],
    ];
}

/** @return list<array<string, mixed>> */
function gitContractExchanges(): array
{
    return array_map(
        gitContractScenario(...),
        [...gitContractGithubScenarios(), ...gitContractGitlabScenarios(), ...gitContractBitbucketScenarios()],
    );
}

it('pins the provider exchanges', function (): void {
    gitContract('exchanges.json', gitContractJson(['scenarios' => gitContractExchanges()]));
});

/** @return array<string, mixed> */
function gitContractWebhooks(): array
{
    gitContractBeforeEach();
    $body = '{"action":"opened","number":42,"repository":{"full_name":"roundly-consulting/git-for-laravel"}}';
    $secret = 'It is a secret to everybody';
    $sign = fn (string $content, string $key): string => 'sha256='.hash_hmac('sha256', $content, $key);

    $signatures = [
        ['provider' => 'github', 'secret' => $secret, 'body' => $body, 'headers' => ['X-Hub-Signature-256' => 'sha256=921d93384790fc126d687486d44feacee8c445b8206d85d8f42e5ca55234d90c']],
        ['provider' => 'github', 'secret' => $secret, 'body' => $body, 'headers' => ['X-Hub-Signature-256' => 'sha256=921d93384790fc126d687486d44feacee8c445b8206d85d8f42e5ca55234d90d']],
        ['provider' => 'github', 'secret' => $secret, 'body' => $body, 'headers' => ['X-Hub-Signature' => $sign($body, $secret)]],
        ['provider' => 'github', 'secret' => null, 'body' => $body, 'headers' => ['X-Hub-Signature-256' => $sign($body, '')]],
        ['provider' => 'github', 'secret' => '  ', 'body' => $body, 'headers' => ['X-Hub-Signature-256' => $sign($body, '  ')]],
        ['provider' => 'github', 'secret' => $secret, 'body' => $body, 'headers' => ['X-Hub-Signature-256' => strtoupper($sign($body, $secret))]],
        ['provider' => 'bitbucket', 'secret' => 'bb', 'body' => 'ünïcode', 'headers' => ['X-Hub-Signature' => $sign('ünïcode', 'bb')]],
        ['provider' => 'bitbucket', 'secret' => 'bb', 'body' => 'x', 'headers' => ['X-Hub-Signature' => '']],
        ['provider' => 'gitlab', 'secret' => 'gl-token', 'body' => $body, 'headers' => ['X-Gitlab-Token' => 'gl-token']],
        ['provider' => 'gitlab', 'secret' => 'gl-token', 'body' => $body, 'headers' => ['X-Gitlab-Token' => 'gl-token ']],
        ['provider' => 'gitlab', 'secret' => 'gl-token', 'body' => $body, 'headers' => []],
    ];
    foreach ($signatures as $index => $case) {
        config(["git.providers.{$case['provider']}.webhook_secret" => $case['secret']]);
        $request = Request::create('/hook', 'POST', server: gitContractServer($case['headers']), content: $case['body']);
        $signatures[$index]['valid'] = app(SignatureVerifier::class)->verify(ProviderName::from($case['provider']), $request);
        config(["git.providers.{$case['provider']}.webhook_secret" => null]);
    }

    $push = json_encode(webhookFixture('github', 'push'), JSON_THROW_ON_ERROR);
    $deliveries = [
        ['provider' => 'gitea', 'headers' => [], 'body' => '{}'],
        ['provider' => 'github', 'headers' => ['X-GitHub-Event' => 'push', 'X-Hub-Signature-256' => 'sha256=00'], 'body' => $push],
        ['provider' => 'github', 'headers' => ['X-GitHub-Event' => 'push', 'X-Hub-Signature-256' => $sign($push, 'top-secret'), 'Content-Type' => 'application/json'], 'body' => $push],
        ['provider' => 'github', 'headers' => ['X-Hub-Signature-256' => $sign('{"zen":"Keep it simple."}', 'top-secret'), 'Content-Type' => 'application/json'], 'body' => '{"zen":"Keep it simple."}'],
        ['provider' => 'github', 'headers' => ['X-GitHub-Event' => 'pull_request', 'Content-Type' => 'application/x-www-form-urlencoded', 'X-Hub-Signature-256' => $sign('payload='.rawurlencode('{"action":"closed","number":1}'), 'top-secret')], 'body' => 'payload='.rawurlencode('{"action":"closed","number":1}')],
        ['provider' => 'github', 'headers' => ['X-GitHub-Event' => 'ping', 'Content-Type' => 'application/x-www-form-urlencoded', 'X-Hub-Signature-256' => $sign('payload=not-json', 'top-secret')], 'body' => 'payload=not-json'],
        ['provider' => 'gitlab', 'headers' => ['X-Gitlab-Event' => 'Merge Request Hook', 'X-Gitlab-Token' => 'top-secret', 'Content-Type' => 'application/json'], 'body' => '{"object_kind":"merge_request"}'],
        ['provider' => 'gitlab', 'headers' => ['X-Gitlab-Event' => 'Tag Push Hook', 'X-Gitlab-Token' => 'top-secret', 'Content-Type' => 'application/json'], 'body' => '{"object_kind":"tag_push"}'],
        ['provider' => 'bitbucket', 'headers' => ['X-Event-Key' => 'pullrequest:fulfilled', 'X-Hub-Signature' => $sign('{}', 'top-secret'), 'Content-Type' => 'application/json'], 'body' => '{}'],
        ['provider' => 'bitbucket', 'headers' => ['X-Event-Key' => 'repo:push', 'X-Hub-Signature' => $sign('[1,2]', 'top-secret'), 'Content-Type' => 'application/json'], 'body' => '[1,2]'],
    ];
    foreach (['github', 'gitlab', 'bitbucket'] as $provider) {
        config(["git.providers.{$provider}.webhook_secret" => 'top-secret']);
    }
    foreach ($deliveries as $index => $case) {
        Event::fake([WebhookReceived::class, PushReceived::class, PullRequestEventReceived::class]);
        $request = Request::create('/git/webhooks/'.$case['provider'], 'POST', server: gitContractServer($case['headers']), content: $case['body']);
        $response = app(WebhookController::class)($request, $case['provider']);
        $events = [];
        foreach ([WebhookReceived::class, PushReceived::class, PullRequestEventReceived::class] as $class) {
            foreach (Event::dispatched($class) as $dispatched) {
                $events[] = ['event' => class_basename($class), 'type' => $dispatched[0]->event->type, 'payload' => $dispatched[0]->event->payload];
            }
        }
        $deliveries[$index]['status'] = $response->getStatusCode();
        $deliveries[$index]['response'] = $response->getContent();
        $deliveries[$index]['events'] = $events;
    }

    $mapping = [];
    $types = [
        'github' => ['push' => 'push', 'push_numeric' => 'push', 'pull_request' => 'pull_request'],
        'gitlab' => ['issue' => 'Issue Hook', 'merge_request_opened' => 'Merge Request Hook', 'merge_request' => 'Merge Request Hook', 'note_issue' => 'Note Hook', 'note_merge_request' => 'Note Hook', 'pipeline' => 'Pipeline Hook', 'push_branch' => 'Push Hook', 'push' => 'Push Hook', 'tag_push' => 'Tag Push Hook'],
        'bitbucket' => ['pull_request' => 'pullrequest:created', 'push' => 'repo:push'],
    ];
    foreach ($types as $provider => $fixtures) {
        foreach ($fixtures as $fixture => $type) {
            $event = new WebhookEvent(ProviderName::from($provider), $type, webhookFixture($provider, $fixture));
            $mapped = ['provider' => $provider, 'type' => $type, 'payload' => $event->payload];
            foreach (['commits', 'pullRequest', 'repository', 'ref', 'pusher'] as $accessor) {
                try {
                    $mapped[$accessor] = gitContractValue($event->{$accessor}());
                } catch (Throwable $error) {
                    $mapped[$accessor] = ['error' => gitContractError($error)];
                }
            }
            $mapped['isPush'] = $event->isPush();
            $mapped['isPullRequest'] = $event->isPullRequest();
            $mapping[] = $mapped;
        }
    }

    return ['signatures' => $signatures, 'deliveries' => $deliveries, 'mapping' => $mapping];
}

/**
 * @param  array<string, string>  $headers
 * @return array<string, string>
 */
function gitContractServer(array $headers): array
{
    $server = [];
    foreach ($headers as $name => $value) {
        $key = strtoupper(str_replace('-', '_', $name));
        $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $value;
    }

    return $server;
}

it('pins the webhook contract', function (): void {
    gitContract('webhooks.json', gitContractJson(gitContractWebhooks()));
});

/** @return array<string, mixed> */
function gitContractSupport(): array
{
    gitContractBeforeEach();
    $guards = [];
    $verdict = function (string $fn, array $args) use (&$guards): void {
        try {
            $guards[] = ['fn' => $fn, 'args' => $args, 'result' => PathGuard::{$fn}(...$args)];
        } catch (Throwable $error) {
            $guards[] = ['fn' => $fn, 'args' => $args, 'error' => gitContractError($error)];
        }
    };
    foreach (['o/r', 'group/sub/project', 'o', 'o/', '/o/r', 'o//r', 'o/./r', 'o/../r', 'o/%2e%2e/r', 'o/%252e%252e/r', 'o/%25252525252e%25252525252e/r', 'o/r?x', 'o/r#x', 'o\\r', "o/r\0", 'o/r x', "o/r\tx", 'o/..?x/r', 'o/r.git', 'ü/r', ''] as $path) {
        $verdict('repository', [$path]);
    }
    foreach (['a.txt', 'docs/read me.md', 'a/../b', 'a//b', 'a\\b', 'a/%2e%2e/b', 'dir/', '.', 'a?b#c', "a\0b"] as $path) {
        $verdict('file', [$path]);
    }
    foreach (['main', 'feature/x', 'v1.0', 'a b', 'a?b', 'a#b', 'refs/heads/../x', "tab\t", ''] as $ref) {
        $verdict('ref', ['branch', $ref]);
    }
    foreach (['acme', 'a/b', 'a%2Fb', 'a b', 'a#b', '..'] as $value) {
        $verdict('segment', ['organization', $value]);
    }
    foreach (['build.yml', 'ci.yaml', '1234', 'build', 'dir/build.yml', 'a%2Fb.yml', '../x.yml', 'b uild.yml'] as $workflow) {
        $verdict('workflow', [$workflow]);
    }
    foreach (['12', '0', '', '1.5', '-1', '١٢'] as $value) {
        $verdict('numeric', ['workflow run id', $value]);
    }
    $encoded = array_map(fn (string $path): array => ['path' => $path, 'encoded' => PathGuard::encode($path)], ['o/r', 'a b/c+d', 'ü/ñ', 'a%2Fb/~x', "!*'();:@&=+$,?#[]"]);
    $webhookIds = [];
    foreach ([['github', '12'], ['gitlab', 'x'], ['bitbucket', '{11111111-2222-3333-4444-555555555555}'], ['bitbucket', '{11111111-2222-3333-4444-55555555555G}'], ['bitbucket', '12']] as [$provider, $id]) {
        try {
            $webhookIds[] = ['provider' => $provider, 'id' => $id, 'result' => PathGuard::webhookId(ProviderName::from($provider), $id)];
        } catch (Throwable $error) {
            $webhookIds[] = ['provider' => $provider, 'id' => $id, 'error' => gitContractError($error)];
        }
    }

    config(['git.providers.github.app.permissions' => ['pull_requests' => 'write', 'contents' => 'write', 'metadata' => 'read']]);
    $scopes = array_map(fn (InstallationTokenScope $scope): array => [
        'repositoryIds' => $scope->repositoryIds,
        'repositories' => $scope->repositories,
        'permissions' => $scope->permissions,
        'installationWide' => $scope->installationWide,
        'payload' => json_encode($scope->toPayload(), JSON_THROW_ON_ERROR),
        'digest' => $scope->digest(),
        'isEmpty' => $scope->isEmpty(),
    ], [
        new InstallationTokenScope,
        new InstallationTokenScope(repositoryIds: ['10', '2'], repositories: ['acme/web', 'zeta', 'a/b/c'], permissions: ['contents' => 'read', 'actions' => 'write']),
        InstallationTokenScope::forRepositories(repositories: ['acme/ü-repo']),
        InstallationTokenScope::metadataOnly(),
        InstallationTokenScope::administrationOnly(),
        new InstallationTokenScope(permissions: ['metadata' => 'read']),
    ]);

    $cache = new ConditionalCache('github');
    $keys = [
        'conditional' => $cache->key('/user?', 'test-token'),
        'conditional_anonymous' => $cache->key('/repos/o/r/commits?sha=main&page=1&per_page=30', null),
    ];

    $statuses = [];
    foreach ([
        ['X-RateLimit-Limit' => '5000', 'X-RateLimit-Remaining' => '4999', 'X-RateLimit-Used' => '1', 'X-RateLimit-Reset' => '1717243200'],
        ['RateLimit-Limit' => '60', 'RateLimit-Remaining' => '10'],
        ['X-RateLimit-Remaining' => '3'],
        ['RateLimit-Limit' => '10', 'RateLimit-Remaining' => '20', 'RateLimit-Reset' => 'soon'],
        ['Retry-After' => '5'],
    ] as $headers) {
        // A fresh factory per case: Http::fake() stubs accumulate, and the first '*' would win.
        Http::swap(new HttpFactory(app('events')));
        Http::fake(['*' => Http::response('', 200, $headers)]);
        $status = RateLimitStatusParser::fromResponse(Http::get('https://example.com'));
        $statuses[] = ['headers' => $headers, 'status' => $status?->toArray()];
    }

    $providers = [];
    foreach (ProviderName::cases() as $name) {
        $provider = Git::provider($name);
        $providers[$name->value] = [
            'label' => $name->label(),
            'apiBaseUrl' => $name->apiBaseUrl(),
            'features' => array_map(fn (Feature $feature): string => $feature->value, $provider->features()),
            'authenticationMethods' => array_map(class_basename(...), $provider->authenticationMethods()),
            'capabilities' => Git::capabilities($name),
        ];
    }
    $features = [];
    foreach (Feature::cases() as $feature) {
        $features[$feature->value] = $feature->description();
    }

    $key = gitContractKey();
    $before = time();
    $jwt = (new GithubAppJwt('11', $key))->issue();
    [$header, $payload] = array_map(
        fn (string $segment): string => (string) base64_decode(strtr($segment, '-_', '+/'), true),
        array_slice(explode('.', $jwt), 0, 2),
    );
    $claims = json_decode($payload, true);
    $jwtShape = [
        'header' => $header,
        'claimOrder' => array_keys($claims),
        'iatOffset' => $claims['iat'] - $before,
        'expOffset' => $claims['exp'] - $before,
        'iss' => $claims['iss'],
    ];

    $credentials = [
        (new GithubApp('11', $key))->toArray(),
        (new GithubAppToken('11', '22', $key, scope: InstallationTokenScope::metadataOnly()))->toArray(),
        OauthToken::for('a', 'r', 'c', 's', 'https://x', Carbon::parse('2030-01-01T00:00:00Z'))->toArray(),
        Password::fromLoginAndPassword('me', 'pw')->toArray(),
        Token::from('t')->toArray(),
    ];

    return [
        'app_private_key' => $key,
        'path_guard' => $guards,
        'encode' => $encoded,
        'webhook_ids' => $webhookIds,
        'scopes' => $scopes,
        'keys' => $keys,
        'rate_limit_statuses' => $statuses,
        'providers' => $providers,
        'feature_descriptions' => $features,
        'jwt' => $jwtShape,
        'credentials' => $credentials,
    ];
}

it('pins the support contract', function (): void {
    gitContract('support.json', gitContractJson(gitContractSupport()));
});

/** @return list<array<string, mixed>> */
function gitContractErrors(): array
{
    gitContractBeforeEach();
    $cases = [
        'NewBranch empty name' => fn () => new NewBranch(' ', 'main'),
        'NewBranch empty base' => fn () => new NewBranch('x', ''),
        'NewComment empty body' => fn () => new NewComment(1, "\n"),
        'NewFile empty path' => fn () => new NewFile('', 'c', 'm', 'b'),
        'NewFile empty message' => fn () => new NewFile('p', 'c', '', 'b'),
        'NewFile empty branch' => fn () => new NewFile('p', 'c', 'm', ''),
        'NewPullRequest empty title' => fn () => new NewPullRequest('', 'h', 'b'),
        'NewPullRequest empty head' => fn () => new NewPullRequest('t', '', 'b'),
        'NewPullRequest empty base' => fn () => new NewPullRequest('t', 'h', ''),
        'NewRelease empty tag' => fn () => new NewRelease(''),
        'NewRepository empty name' => fn () => new NewRepository(''),
        'NewRepository bad template' => fn () => new NewRepository('x', template: 'just-a-name'),
        'NewRepository template with three parts' => fn () => new NewRepository('x', template: 'a/b/c'),
        'NewRepository default branch without commit' => fn () => new NewRepository('x', defaultBranch: 'trunk'),
        'NewReview comment without body' => fn () => new NewReview(ReviewEvent::Comment),
        'NewReviewComment empty path' => fn () => new NewReviewComment('', 1, 'b'),
        'NewReviewComment empty body' => fn () => new NewReviewComment('p', 1, ''),
        'NewReviewComment line 0' => fn () => new NewReviewComment('p', 0, 'b'),
        'NewReviewComment start line 0' => fn () => new NewReviewComment('p', 3, 'b', startLine: 0),
        'NewReviewComment start after line' => fn () => new NewReviewComment('p', 3, 'b', startLine: 3),
        'NewTag empty name' => fn () => new NewTag('', 'r'),
        'NewTag empty ref' => fn () => new NewTag('n', ''),
        'NewWebhook empty url' => fn () => new NewWebhook(''),
        'NewWebhook no events' => fn () => new NewWebhook('https://x', []),
        'NewWorkflowDispatch bad workflow' => fn () => new NewWorkflowDispatch('build', 'main'),
        'NewWorkflowDispatch bad ref' => fn () => new NewWorkflowDispatch('build.yml', 'a b'),
        'NewWorkflowDispatch positional input' => fn () => new NewWorkflowDispatch('build.yml', 'main', ['x']),
        'NewWorkflowDispatch non-scalar input' => fn () => new NewWorkflowDispatch('build.yml', 'main', ['x' => ['y']]),
        'NewWorkflowDispatch null input' => fn () => new NewWorkflowDispatch('build.yml', 'main', ['x' => null]),
        'UpdatedFile empty sha' => fn () => new UpdatedFile('p', 'c', 'm', 'b', ''),
        'UpdatedFile empty path' => fn () => new UpdatedFile('', 'c', 'm', 'b', 's'),
        'GithubApp non-numeric app id' => fn () => new GithubApp('abc', 'k'),
        'GithubAppToken non-numeric installation id' => fn () => new GithubAppToken('1', 'x2', 'k'),
        'GithubAppToken empty app id' => fn () => new GithubAppToken('', '2', 'k'),
        'InstallationTokenScope non-numeric repository id' => fn () => new InstallationTokenScope(repositoryIds: ['web']),
        'GithubAppJwt unreadable key' => fn () => (new GithubAppJwt('1', 'not a key'))->issue(),
        'OauthToken without client id' => fn () => OauthToken::forProvider(ProviderName::Github, 'a', 'r'),
        'githubApp without app id' => fn () => Git::githubApp(),
        'FeatureNotSupported for' => fn () => throw FeatureNotSupportedException::for('compare', 'Bitbucket'),
        'FeatureNotSupported commitFilters' => fn () => throw FeatureNotSupportedException::commitFilters(['since', 'until'], 'Bitbucket', 'a branch and a path'),
        'InvalidCredentials missing' => fn () => throw InvalidCredentialsException::missing('GitHub'),
        'InvalidCredentials rejected' => fn () => throw InvalidCredentialsException::rejected('GitHub'),
        'InvalidCredentials refreshTokenRejected' => fn () => throw InvalidCredentialsException::refreshTokenRejected('gitlab.com'),
        'InvalidCredentials invalidKey default' => fn () => throw InvalidCredentialsException::invalidKey(),
        'InvalidCredentials invalidKey reason' => fn () => throw InvalidCredentialsException::invalidKey('signing failed.'),
        'InvalidCredentials installationUnavailable' => fn () => throw InvalidCredentialsException::installationUnavailable('22', 'gone.'),
        'InvalidCredentials invalidRepositorySelector' => fn () => throw InvalidCredentialsException::invalidRepositorySelector('web'),
        'InvalidCredentials invalidAppIdentifier' => fn () => throw InvalidCredentialsException::invalidAppIdentifier('app id', 'x'),
        'InvalidCredentials unscopedInstallationToken' => fn () => throw InvalidCredentialsException::unscopedInstallationToken(),
        'InvalidCredentials missingPermission' => fn () => throw InvalidCredentialsException::missingPermission('GitHub', 'administration: write', 'create a repository'),
        'InvalidCredentials wrongCredentialType' => fn () => throw InvalidCredentialsException::wrongCredentialType('GitHub', GithubAppToken::class, null),
        'InvalidCredentials missingAppConfig' => fn () => throw InvalidCredentialsException::missingAppConfig('github', 'slug'),
        'InvalidCredentials missingOauthConfig' => fn () => throw InvalidCredentialsException::missingOauthConfig('gitlab', 'token_url'),
        'InvalidCredentials unsupported' => fn () => throw InvalidCredentialsException::unsupported('GitLab', GithubApp::class, [Token::class, OauthToken::class]),
        'OutOfScope notAFile' => fn () => throw OutOfScopeException::notAFile('src'),
        'OutOfScope pullRequestNumber' => fn () => throw OutOfScopeException::pullRequestNumber(-1),
        'OutOfScope foreignRepository' => fn () => Git::github()->repo(new Repository(
            provider: ProviderName::Gitlab, id: '1', path: 'g/p', name: 'p', description: null, defaultBranch: 'main',
            owner: new Owner('1', 'g', null), createdAt: Carbon::now(), lastActivityAt: Carbon::now(),
        )),
        'RateLimitExceeded for' => fn () => throw RateLimitExceededException::for('github', 3),
        'BatchRequest' => fn () => throw new BatchRequestException(['o/a' => null, 'o/b' => null]),
        'derived webhook url while disabled' => fn () => Git::github(Token::from('t'))->repo('o/r')->webhooks()->register(),
    ];
    $errors = [];
    foreach ($cases as $name => $case) {
        try {
            $case();
            $errors[] = ['case' => $name, 'error' => null];
        } catch (Throwable $error) {
            $errors[] = ['case' => $name, 'error' => gitContractError($error)];
        }
    }

    config(['git.webhooks.enabled' => true]);
    Route::post('git/webhooks/{provider}', WebhookController::class)->name('git.webhooks');
    app('router')->getRoutes()->refreshNameLookups();
    foreach ([
        'derived webhook url without a configured secret' => [null, null],
        'derived webhook url with another secret' => ['configured', 'other'],
    ] as $name => [$configured, $passed]) {
        config(['git.providers.github.webhook_secret' => $configured]);
        Http::fake(['*' => Http::response([])]);
        try {
            Git::github(Token::from('t'))->repo('o/r')->webhooks()->register(secret: $passed);
            $errors[] = ['case' => $name, 'error' => null];
        } catch (Throwable $error) {
            $errors[] = ['case' => $name, 'error' => gitContractError($error)];
        }
    }

    return $errors;
}

it('pins the error messages', function (): void {
    gitContract('errors.json', gitContractJson(['errors' => gitContractErrors()]));
});
