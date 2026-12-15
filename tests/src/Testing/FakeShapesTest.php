<?php

declare(strict_types=1);

use RoundlyConsulting\Git\Dto\Branch;
use RoundlyConsulting\Git\Dto\Input\NewTag;
use RoundlyConsulting\Git\Enums\ProviderName;
use RoundlyConsulting\Git\Exceptions\OutOfScopeException;
use RoundlyConsulting\Git\Facades\Git;

/**
 * The fake answers in the shapes the drivers do, so code that runs green against it runs
 * against a real forge too: a created hook's id is one `Webhooks::delete()` takes, an id a
 * driver refuses is refused, and a tag points at a commit, never at the ref's name.
 */
beforeEach(function (): void {
    fakeCredentials();
});

it('creates webhooks whose id the webhooks handle can delete', function (ProviderName $provider, string $event) {
    Git::fake();

    $webhooks = Git::provider($provider)->repo('o/r')->webhooks();
    $hook = $webhooks->register('https://app.test/hook', [$event]);

    $webhooks->delete($hook->id);

    expect(fn () => Git::fake()->fakeFor($provider)->deleteWebhook('o/r', 'abc'))
        ->toThrow(OutOfScopeException::class);
})->with([
    'github' => [ProviderName::Github, 'push'],
    'gitlab' => [ProviderName::Gitlab, 'push'],
    'bitbucket' => [ProviderName::Bitbucket, 'repo:push'],
]);

it('answers a tag with the commit sha its ref points at', function () {
    $fake = Git::fake();
    $provider = Git::github();

    expect($provider->createTag('o/r', new NewTag('v1', 'main'))->sha)->toMatch('/^[0-9a-f]{40}$/');

    $fake->fakeFor(ProviderName::Github)->seedBranch(new Branch(ProviderName::Github, 'main', str_repeat('a', 40)));
    expect($provider->createTag('o/r', new NewTag('v2', 'main'))->sha)->toBe(str_repeat('a', 40))
        ->and($provider->createTag('o/r', new NewTag('v3', str_repeat('b', 40)))->sha)->toBe(str_repeat('b', 40));
});
