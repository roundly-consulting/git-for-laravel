<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use RoundlyConsulting\Git\Contracts\RefreshableCredentials;
use RoundlyConsulting\Git\Dto\Credentials\GithubApp;
use RoundlyConsulting\Git\Dto\Credentials\GithubAppToken;
use RoundlyConsulting\Git\Dto\Credentials\OauthToken;
use RoundlyConsulting\Git\Dto\Input\InstallationTokenScope;
use RoundlyConsulting\Git\Enums\ProviderName;
use RoundlyConsulting\Git\Exceptions\InvalidCredentialsException;

it('redacts every secret on the github app token', function () {
    $cred = GithubAppToken::for('123', '999', 'PEM-SECRET-VALUE');

    $array = $cred->toArray();

    expect($cred)->toBeInstanceOf(RefreshableCredentials::class)
        ->and($array['privateKey'])->toBe('••••')
        ->and($array['appId'])->toBe('123')
        ->and($cred->toJson())->not->toContain('PEM-SECRET-VALUE');
});

it('redacts every secret on the oauth token', function () {
    $cred = OauthToken::for('ACCESS-SECRET', 'REFRESH-SECRET', 'client', 'CLIENT-SECRET', 'https://token.test', Carbon::now());

    $json = $cred->toJson();

    expect($cred->toArray()['accessToken'])->toBe('••••')
        ->and($cred->toArray()['refreshToken'])->toBe('••••')
        ->and($cred->toArray()['clientSecret'])->toBe('••••')
        ->and($json)->not->toContain('ACCESS-SECRET')
        ->and($json)->not->toContain('REFRESH-SECRET')
        ->and($json)->not->toContain('CLIENT-SECRET');
});

/**
 * The `oauth.*` config block was shipped and documented but read by nothing — setting
 * `GITHUB_OAUTH_CLIENT_ID` had no effect anywhere. `forProvider()` is what makes those
 * three keys live; these cases are what keep them that way.
 */
it('builds an oauth token from the provider configured client', function () {
    config()->set('git.providers.github.oauth', [
        'client_id' => 'configured-client',
        'client_secret' => 'CONFIGURED-SECRET',
        'token_url' => 'https://github.test/login/oauth/access_token',
    ]);

    $cred = OauthToken::forProvider(ProviderName::Github, 'ACCESS', 'REFRESH');

    expect($cred->clientId)->toBe('configured-client')
        ->and($cred->clientSecret)->toBe('CONFIGURED-SECRET')
        ->and($cred->tokenUrl)->toBe('https://github.test/login/oauth/access_token')
        ->and($cred->accessTokenValue)->toBe('ACCESS')
        ->and($cred->refreshToken)->toBe('REFRESH')
        ->and($cred->expiresAt)->toBeNull();
});

it('carries the per-user expiry through to the credential', function () {
    config()->set('git.providers.gitlab.oauth', [
        'client_id' => 'gl', 'client_secret' => 'gl-secret', 'token_url' => 'https://gitlab.test/oauth/token',
    ]);

    $expiresAt = Carbon::now()->addHour();

    expect(OauthToken::forProvider(ProviderName::Gitlab, 'A', 'R', $expiresAt)->expiresAt)->toBe($expiresAt);
});

it('refuses to build an oauth token when the provider ships no oauth client', function (string $missing) {
    config()->set('git.providers.github.oauth', [
        'client_id' => 'id',
        'client_secret' => 'secret',
        'token_url' => 'https://github.test/token',
    ]);
    config()->set("git.providers.github.oauth.{$missing}", null);

    expect(fn () => OauthToken::forProvider(ProviderName::Github, 'A', 'R'))
        ->toThrow(InvalidCredentialsException::class, "has no OAuth {$missing} configured");
})->with(['client_id', 'client_secret']);

/**
 * A self-hosted forge's refresh must go to that forge: the shipped defaults name the public
 * hosts, and posting a GitLab instance's client secret and refresh token to gitlab.com leaks
 * both. With no token URL of its own (or the shipped public default, as a published config
 * still carries it), the endpoint sits on the configured forge's web host.
 */
it('derives the oauth token url from a self-hosted forge', function (ProviderName $provider, string $api, ?string $configured, string $expected) {
    $key = $provider->key();
    config()->set("git.providers.{$key}.url", $api);
    config()->set("git.providers.{$key}.oauth", [
        'client_id' => 'id', 'client_secret' => 'secret', 'token_url' => $configured,
    ]);

    expect(OauthToken::forProvider($provider, 'A', 'R')->tokenUrl)->toBe($expected);
})->with([
    'gitlab, no token url' => [ProviderName::Gitlab, 'https://git.acme.test', null, 'https://git.acme.test/oauth/token'],
    'gitlab, the published default' => [ProviderName::Gitlab, 'https://git.acme.test/', 'https://gitlab.com/oauth/token', 'https://git.acme.test/oauth/token'],
    'enterprise server' => [ProviderName::Github, 'https://ghe.acme.test/api/v3', null, 'https://ghe.acme.test/login/oauth/access_token'],
    'enterprise server, the published default' => [ProviderName::Github, 'https://ghe.acme.test/api/v3', 'https://github.com/login/oauth/access_token', 'https://ghe.acme.test/login/oauth/access_token'],
    'public github' => [ProviderName::Github, 'https://api.github.com', null, 'https://github.com/login/oauth/access_token'],
    'public gitlab' => [ProviderName::Gitlab, 'https://gitlab.com', null, 'https://gitlab.com/oauth/token'],
    'an explicit endpoint wins' => [ProviderName::Gitlab, 'https://git.acme.test', 'https://sso.acme.test/token', 'https://sso.acme.test/token'],
]);

it('still refuses a provider with no token url and no default', function () {
    config()->set('git.providers.bitbucket.oauth', ['client_id' => 'id', 'client_secret' => 'secret', 'token_url' => null]);

    expect(fn () => OauthToken::forProvider(ProviderName::Bitbucket, 'A', 'R'))
        ->toThrow(InvalidCredentialsException::class, 'has no OAuth token_url configured');
});

it('refuses to build an oauth token for a provider with no oauth block at all', function () {
    // Bitbucket ships no `oauth` section — the failure must name the key to set, not
    // hand back a credential built from nulls.
    expect(fn () => OauthToken::forProvider(ProviderName::Bitbucket, 'A', 'R'))
        ->toThrow(InvalidCredentialsException::class, 'git.providers.bitbucket.oauth.client_id');
});

it('redacts the private key on the app credential', function () {
    $cred = GithubApp::for('123', 'PEM-SECRET-VALUE');

    expect($cred)->toBeInstanceOf(RefreshableCredentials::class)
        ->and($cred->toArray()['privateKey'])->toBe('••••')
        ->and($cred->toJson())->not->toContain('PEM-SECRET-VALUE');
});

it('rejects a non-numeric app or installation id', function () {
    // Both end up inside a cache key built by concatenation, so a value carrying `:`
    // could name another scope's entry.
    expect(fn () => GithubApp::for('not-an-id', 'k'))->toThrow(InvalidCredentialsException::class)
        ->and(fn () => GithubAppToken::for('123', 'nope', 'k'))->toThrow(InvalidCredentialsException::class);
});

it('exposes only the scope digest on a scoped credential, never the repository list', function () {
    $cred = GithubAppToken::for('123', '999', 'PEM')
        ->forScope(new InstallationTokenScope(repositoryIds: ['40823311']));

    expect($cred->toArray()['scope'])->toBe($cred->scope?->digest())
        ->and($cred->toJson())->not->toContain('40823311');
});
