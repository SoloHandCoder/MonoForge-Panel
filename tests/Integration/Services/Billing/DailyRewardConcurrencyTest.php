<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Services\Billing\DailyRewardConcurrencyTest;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Pterodactyl\Enum\OAuthProvider;
use Pterodactyl\Exceptions\Billing\DailyRewardException;
use Pterodactyl\Models\Billing\DailyRewardClaim;
use Pterodactyl\Models\Billing\TokenTransaction;
use Pterodactyl\Models\Setting;
use Pterodactyl\Models\User;
use Pterodactyl\Models\UserOAuthAccount;
use Pterodactyl\Services\Billing\TokenWallet;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use RuntimeException;

// No DatabaseTransactions: the worker processes must see the committed users and switch.
uses(IntegrationTestCase::class);

beforeEach(function (): void {
    Features::instance()->store(['daily-rewards' => true]);
});

afterEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    Setting::query()->where('key', 'settings::monoforge:features:daily-rewards')->delete();
    Setting::forgetCache();
});

/**
 * Starts a worker process that claims the user's daily reward once.
 *
 * @return array{0: resource, 1: resource, 2: resource}
 */
function startClaim(int $userId, string $ip): array
{
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, __DIR__.'/daily-reward-race-worker.php', (string) $userId, $ip],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    throw_unless(is_resource($process), RuntimeException::class, 'Could not start the daily reward worker.');

    return [$process, $pipes[1], $pipes[2]];
}

/**
 * @param  array{0: resource, 1: resource, 2: resource}  $worker
 * @return array<string, mixed>
 */
function finishClaim(array $worker): array
{
    [$process, $stdout, $stderr] = $worker;
    $output = (string) stream_get_contents($stdout);
    $errors = (string) stream_get_contents($stderr);
    proc_close($process);

    $result = json_decode($output, true);
    throw_unless(is_array($result), RuntimeException::class, 'The daily reward worker failed: '.$output.$errors);

    return $result;
}

/** Connections other than this one that are waiting on a claim's user row lock. */
function waitingOnUsers(): int
{
    $count = DB::selectOne("select count(*) as waiting from information_schema.processlist where id <> connection_id() and info like 'select `id` from `users` where `users`.`id` = %for update'");

    return is_object($count) && isset($count->waiting) && is_numeric($count->waiting) ? (int) $count->waiting : 0;
}

/**
 * Holds the users' row locks until every worker queues on them, then lets them race.
 *
 * @param  list<array{User, string}>  $claimers  the user and address of each worker
 * @return array{bool, list<array<string, mixed>>}
 */
function race(array $claimers): array
{
    DB::beginTransaction();
    User::query()->whereIn('id', array_map(fn (array $claimer): int => $claimer[0]->id, $claimers))->orderBy('id')->lockForUpdate()->get();

    $workers = array_map(fn (array $claimer): array => startClaim($claimer[0]->id, $claimer[1]), $claimers);

    $deadline = microtime(true) + 30;
    while (waitingOnUsers() < count($claimers) && microtime(true) < $deadline) {
        Sleep::usleep(50_000);
    }

    $allWaited = waitingOnUsers() >= count($claimers);
    DB::commit();

    return [$allWaited, array_map(finishClaim(...), $workers)];
}

function linkedUser(): User
{
    $user = User::factory()->create();
    UserOAuthAccount::query()->create(['user_id' => $user->id, 'provider' => OAuthProvider::Discord, 'provider_user_id' => (string) (900000 + $user->id)]);

    return $user;
}

function cleanUp(User ...$users): void
{
    foreach ($users as $user) {
        TokenTransaction::query()->where('user_id', $user->id)->delete();
        DailyRewardClaim::query()->where('user_id', $user->id)->delete();
        UserOAuthAccount::query()->where('user_id', $user->id)->delete();
        $user->delete();
    }
}

test('two accounts on one network claiming at once: exactly one gets the reward', function (): void {
    $first = linkedUser();
    $second = linkedUser();

    try {
        [$allWaited, $results] = race([[$first, '198.51.100.7'], [$second, '198.51.100.9']]);

        expect($allWaited)->toBeTrue('Both workers should have waited on their user row locks.')
            ->and(collect($results)->pluck('ok')->sort()->values()->all())->toBe([false, true])
            ->and(collect($results)->firstWhere('ok', false)['message'] ?? null)->toBe(DailyRewardException::SHARED_TODAY)
            ->and(DailyRewardClaim::query()->whereIn('user_id', [$first->id, $second->id])->count())->toBe(1)
            ->and(TokenTransaction::query()->whereIn('user_id', [$first->id, $second->id])->count())->toBe(1);
    } finally {
        cleanUp($first, $second);
    }
});

test('one account claiming twice at once is credited once', function (): void {
    $user = linkedUser();

    try {
        [$allWaited, $results] = race([[$user, '198.51.100.7'], [$user, '198.51.100.7']]);

        expect($allWaited)->toBeTrue('Both workers should have waited on the user row lock.')
            ->and(collect($results)->pluck('ok')->sort()->values()->all())->toBe([false, true])
            ->and(collect($results)->firstWhere('ok', false)['message'] ?? null)->toBe(DailyRewardException::ALREADY_CLAIMED)
            ->and(DailyRewardClaim::query()->where('user_id', $user->id)->count())->toBe(1)
            ->and(resolve(TokenWallet::class)->balance($user))->toBe(DailyRewardClaim::query()->where('user_id', $user->id)->sole()->total());
    } finally {
        cleanUp($user);
    }
});
