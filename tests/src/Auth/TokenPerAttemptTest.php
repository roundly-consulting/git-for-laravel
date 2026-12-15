<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RoundlyConsulting\Crypto\Hash\Digest;
use RoundlyConsulting\Git\Dto\Credentials\OauthToken;
use RoundlyConsulting\Git\Facades\Git;

/**
 * A cached token is good until 60 s before it expires, but a call can wait longer than that
 * for the rate limiter or between retries. The bearer is read for each attempt, after the
 * wait, so a token that expired meanwhile is renewed rather than sent and answered `401`.
 */
it('renews a token that expires while a read backs off between attempts', function () {
    config()->set('git.providers.github.retry', ['times' => 2, 'backoff' => 1_000]);

    Http::fake([
        'https://oauth.test/*' => Http::sequence()
            ->push(['access_token' => 'first', 'expires_in' => 3600])
            ->push(['access_token' => 'fresh', 'expires_in' => 3600]),
        'api.github.com/*' => Http::sequence()
            ->push(['message' => 'unavailable'], 503)
            ->push(['id' => 1, 'login' => 'octocat']),
    ]);

    // The cached token runs out during the backoff.
    Sleep::fake();
    Sleep::whenFakingSleep(function (): void {
        Cache::put('git:oauth:'.(new Digest)->hex('r1'), ['token' => 'first', 'expires_at' => time() - 1, 'refresh_token' => 'r1'], 60);
    });

    $credential = OauthToken::for('', 'r1', 'client', 'secret', 'https://oauth.test/token');

    expect(Git::github($credential)->user()->name)->toBe('octocat');

    $bearers = Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_contains($request->url(), 'api.github.com'))
        ->map(fn (Request $request): string => $request->header('Authorization')[0] ?? '')
        ->values()
        ->all();

    expect($bearers)->toBe(['Bearer first', 'Bearer fresh']);
});
