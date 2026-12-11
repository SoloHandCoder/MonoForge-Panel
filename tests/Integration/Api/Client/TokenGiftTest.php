<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Client\TokenGiftTest;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\TransientToken;
use Pterodactyl\Enum\FeatureGroup;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\Billing\TokenGift;
use Pterodactyl\Models\Billing\TokenTransaction;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Billing\GiftSettings;
use Pterodactyl\Services\Billing\TokenGiftService;
use Pterodactyl\Services\Billing\TokenWallet;
use Pterodactyl\Services\Billing\TrialFingerprint;
use Pterodactyl\Services\Features\FeatureRegistry;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

uses(ClientApiIntegrationTestCase::class);

const PLAYER_IP = '198.51.100.7';

beforeEach(function (): void {
    Features::instance()->store(['token-gifts' => true]);
});

/**
 * @param  array<string, int|bool>  $overrides
 */
function giftLimits(array $overrides = []): void
{
    GiftSettings::store([
        'min_tokens' => 10,
        'max_tokens' => 1000,
        'daily_tokens' => 2000,
        'daily_gifts' => 5,
        'daily_received_tokens' => 5000,
        'min_account_age_days' => 7,
        'friends_only' => false,
        'block_same_network' => true,
        ...$overrides,
    ]);
}

/** A player whose account is a month old, with this many tokens. */
function player(int $tokens = 0, string $username = ''): User
{
    $user = User::factory()->create([
        'created_at' => now()->subDays(30),
        ...($username === '' ? [] : ['username' => $username]),
    ]);

    if ($tokens > 0) {
        resolve(TokenWallet::class)->credit($user, $tokens, TokenTransaction::TYPE_PURCHASE, 'Token pack');
    }

    return $user;
}

/**
 * @param  array<string, mixed>  $body
 */
function sendGift(User $sender, array $body, string $ip = PLAYER_IP): TestResponse
{
    $sender->withAccessToken(new TransientToken);

    return test()->actingAs($sender)->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/client/account/wallet/gifts', [
        'tokens' => 100,
        'idempotency_key' => 'gift-key-'.bin2hex(random_bytes(8)),
        ...$body,
    ]);
}

function balanceOf(User $user): int
{
    return resolve(TokenWallet::class)->balance($user);
}

test('a gift moves tokens between the wallets, writes both ledger rows and notifies the recipient', function (): void {
    $sam = player(500, 'sam');
    $alex = player(0, 'alex');

    sendGift($sam, ['username' => 'Alex', 'tokens' => 250, 'message' => "Happy\nbirthday!\u{0007}"])
        ->assertCreated()
        ->assertJsonPath('object', 'token_gift')
        ->assertJsonPath('attributes.direction', 'sent')
        ->assertJsonPath('attributes.username', 'alex')
        ->assertJsonPath('attributes.tokens', 250)
        ->assertJsonPath('attributes.message', 'Happy birthday!')
        ->assertJsonPath('attributes.balance', 250);

    $gift = TokenGift::query()->sole();
    $debit = TokenTransaction::query()->findOrFail($gift->sender_transaction_id);
    $credit = TokenTransaction::query()->findOrFail($gift->recipient_transaction_id);

    expect(balanceOf($sam))->toBe(250)
        ->and(balanceOf($alex))->toBe(250)
        ->and($debit->user_id)->toBe($sam->id)
        ->and($debit->amount)->toBe(-250)
        ->and($debit->type)->toBe(TokenTransaction::TYPE_GIFT)
        ->and($debit->description)->toBe('Gift to alex')
        ->and($debit->reference_id)->toBe($gift->reference)
        ->and($credit->user_id)->toBe($alex->id)
        ->and($credit->amount)->toBe(250)
        ->and($credit->balance_after)->toBe(250)
        ->and($credit->description)->toBe('Gift from sam')
        ->and($gift->sender_username)->toBe('sam')
        ->and($gift->recipient_username)->toBe('alex');

    $notice = $alex->notices()->sole();
    expect($notice->title)->toBe('You got a gift')
        ->and($notice->body)->toBe('sam sent you 250 tokens. Their message: "Happy birthday!"')
        ->and($notice->action_url)->toBe('/account/wallet');
    $this->assertActivityLogged('user:gift.send');
});

test('repeating a request with the same idempotency key does not send the gift again', function (): void {
    $sam = player(500);
    $alex = player();
    $body = ['username' => $alex->username, 'tokens' => 100, 'idempotency_key' => 'repeat-me-0123456789'];

    $first = sendGift($sam, $body)->assertCreated();
    sendGift($sam, $body)->assertOk()->assertJsonPath('attributes.id', $first->json('attributes.id'))->assertJsonPath('attributes.balance', 400);

    expect(TokenGift::query()->count())->toBe(1)
        ->and(balanceOf($sam))->toBe(400)
        ->and(balanceOf($alex))->toBe(100)
        ->and($alex->notices()->count())->toBe(1);
});

test('a gift that another request with the same key already wrote is returned, not sent twice', function (): void {
    $sam = player(500);
    $alex = player();
    $service = resolve(TokenGiftService::class);

    // The winner of a race between two requests with one key.
    $winner = $service->send($sam, $alex->username, 100, null, 'raced-key-0123456789', PLAYER_IP);
    $loser = $service->send($sam, $alex->username, 100, null, 'raced-key-0123456789', PLAYER_IP);

    expect($winner->wasRecentlyCreated)->toBeTrue()
        ->and($loser->wasRecentlyCreated)->toBeFalse()
        ->and($loser->id)->toBe($winner->id)
        ->and(balanceOf($sam))->toBe(400)
        ->and(TokenTransaction::query()->where('type', TokenTransaction::TYPE_GIFT)->count())->toBe(2);
});

test('both wallets are locked lower ID first, whichever way the gift goes', function (): void {
    $first = player(500);
    $second = player(500);
    $locked = [];
    DB::listen(function (QueryExecuted $query) use (&$locked): void {
        if (str_contains($query->sql, 'for update') && str_contains($query->sql, '`users`')) {
            $locked[] = $query->bindings[0] ?? null;
        }
    });

    resolve(TokenGiftService::class)->send($second, $first->username, 50, null, 'lock-order-a-0123456789', PLAYER_IP);
    $fromSecond = array_slice($locked, 0, 2);
    $locked = [];
    resolve(TokenGiftService::class)->send($first, $second->username, 50, null, 'lock-order-b-0123456789', PLAYER_IP);

    expect($fromSecond)->toEqual([$first->id, $second->id])
        ->and(array_slice($locked, 0, 2))->toEqual([$first->id, $second->id]);
});

test('a gift is refused when it would take the sender below zero', function (): void {
    $sam = player(100);
    $alex = player();

    sendGift($sam, ['username' => $alex->username, 'tokens' => 150])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'TokenGiftException')
        ->assertJsonPath('errors.0.detail', 'This gift needs 150 tokens, but your balance is 100 tokens.');

    // A balance already below zero (a chargeback) sends nothing either.
    resolve(TokenWallet::class)->debit($sam, 300, TokenTransaction::TYPE_CHARGEBACK, 'Chargeback', allowNegative: true);
    sendGift($sam, ['username' => $alex->username, 'tokens' => 10])->assertUnprocessable();

    expect(TokenGift::query()->count())->toBe(0)
        ->and(balanceOf($alex))->toBe(0)
        ->and(balanceOf($sam))->toBe(-200);
});

test('the amount must be inside the gift limits', function (int $tokens): void {
    giftLimits(['min_tokens' => 10, 'max_tokens' => 500]);
    $sam = player(5000);

    sendGift($sam, ['username' => player()->username, 'tokens' => $tokens])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', 'A gift is 10 to 500 tokens.');
})->with([9, 501]);

test('the limits of the last 24 hours count the gifts sent and received', function (): void {
    giftLimits(['daily_gifts' => 2, 'daily_tokens' => 300, 'daily_received_tokens' => 0]);
    $sam = player(5000);
    $alex = player();

    sendGift($sam, ['username' => $alex->username, 'tokens' => 100])->assertCreated();
    sendGift($sam, ['username' => $alex->username, 'tokens' => 250])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', 'You can send 200 more tokens as gifts in the next 24 hours.');
    sendGift($sam, ['username' => $alex->username, 'tokens' => 200])->assertCreated();
    sendGift($sam, ['username' => $alex->username, 'tokens' => 10])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', 'You can send 2 gifts in 24 hours. Try again later.');

    // A day later the limits are free again.
    $this->travel(25)->hours();
    sendGift($sam, ['username' => $alex->username, 'tokens' => 300])->assertCreated();

    // What one player may receive limits gifts from many senders (alt accounts).
    giftLimits(['daily_received_tokens' => 500, 'daily_gifts' => 0, 'daily_tokens' => 0]);
    sendGift(player(500), ['username' => $alex->username, 'tokens' => 250])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', "{$alex->username} cannot receive that many gifted tokens today. Try a smaller gift or later.");
    sendGift(player(500), ['username' => $alex->username, 'tokens' => 200])->assertCreated();
    sendGift(player(500), ['username' => $alex->username, 'tokens' => 10])->assertUnprocessable();

    expect(balanceOf($alex))->toBe(800);
});

test('a new account cannot send gifts until it is old enough', function (): void {
    giftLimits(['min_account_age_days' => 7]);
    $fresh = User::factory()->create(['created_at' => now()->subDays(2)]);
    resolve(TokenWallet::class)->credit($fresh, 500, TokenTransaction::TYPE_PURCHASE, 'Token pack');

    sendGift($fresh, ['username' => player()->username])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', fn (string $detail): bool => str_starts_with($detail, 'Accounts can send gifts once they are 7 days old.'));
    $this->actingAs($fresh)->getJson('/api/client/account/wallet/gifts')
        ->assertOk()
        ->assertJsonPath('attributes.can_send', false);

    giftLimits(['min_account_age_days' => 0]);
    sendGift($fresh, ['username' => player()->username])->assertCreated();
});

test('with friends only, gifts go to friends alone', function (): void {
    giftLimits(['friends_only' => true]);
    $sam = player(500);
    $alex = player();

    sendGift($sam, ['username' => $alex->username])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', 'Gifts can only go to your friends.');

    DB::table('friendships')->insert([
        ['user_id' => $sam->id, 'friend_id' => $alex->id, 'created_at' => now(), 'updated_at' => now()],
        ['user_id' => $alex->id, 'friend_id' => $sam->id, 'created_at' => now(), 'updated_at' => now()],
    ]);
    sendGift($sam, ['username' => $alex->username])->assertCreated();
});

test('a gift to an account that signed up from the sender network is refused while that rule is on', function (): void {
    $sam = player(500);
    $alt = player();
    $alt->forceFill(['signup_subnet_hash' => TrialFingerprint::subnet('198.51.100.200')])->save();

    // The sender's current address is in the same /24 as the alt's sign-up.
    sendGift($sam, ['username' => $alt->username])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', 'Gifts cannot go to an account that signed up from your network.');
    // So is the sender's own sign-up network.
    $sam->forceFill(['signup_subnet_hash' => TrialFingerprint::subnet('198.51.100.9')])->save();
    sendGift($sam, ['username' => $alt->username], '203.0.113.5')->assertUnprocessable();

    giftLimits(['block_same_network' => false]);
    sendGift($sam, ['username' => $alt->username])->assertCreated();
});

test('a gift needs a real other player', function (string $username, string $detail): void {
    $sam = player(500, 'sam');

    sendGift($sam, ['username' => $username])->assertUnprocessable()->assertJsonPath('errors.0.detail', $detail);
    expect(balanceOf($sam))->toBe(500);
})->with([
    'yourself' => ['SAM', 'You cannot send a gift to yourself.'],
    'nobody' => ['nobody-has-this-name', 'No player has that username.'],
]);

test('a gift is checked before anything is sent', function (array $body): void {
    sendGift(player(500), $body)->assertUnprocessable();

    expect(TokenGift::query()->count())->toBe(0);
})->with([
    'no username' => [['username' => '']],
    'no tokens' => [['username' => 'alex', 'tokens' => 0]],
    'fractional tokens' => [['username' => 'alex', 'tokens' => 1.5]],
    'long message' => [['username' => 'alex', 'message' => str_repeat('a', 141)]],
    'bad key' => [['username' => 'alex', 'idempotency_key' => 'short']],
]);

test('gifts can only be sent from a panel session, never with an API key', function (): void {
    $sam = player(500);
    $key = ApiKey::factory()->create(['user_id' => $sam->id, 'key_type' => ApiKey::TYPE_ACCOUNT]);

    $this->withHeaders(['Authorization' => 'Bearer '.$key->identifier.decrypt($key->token), 'Accept' => 'application/vnd.pterodactyl.v1+json'])
        ->postJson('/api/client/account/wallet/gifts', ['username' => player()->username, 'tokens' => 100, 'idempotency_key' => 'api-key-gift-0123456789'])
        ->assertForbidden();

    expect(balanceOf($sam))->toBe(500);
});

test('the gifts overview shows the limits, the usage and the latest gifts both ways', function (): void {
    giftLimits(['daily_gifts' => 3, 'daily_tokens' => 1000]);
    $sam = player(500, 'sam');
    $alex = player(500, 'alex');

    sendGift($sam, ['username' => 'alex', 'tokens' => 100, 'message' => 'For the server'])->assertCreated();
    sendGift($alex, ['username' => 'sam', 'tokens' => 40])->assertCreated();

    $this->actingAs($sam)->getJson('/api/client/account/wallet/gifts')
        ->assertOk()
        ->assertJsonPath('object', 'token_gifts')
        ->assertJsonPath('attributes.limits.daily_gifts', 3)
        ->assertJsonPath('attributes.limits.message_length', 140)
        ->assertJsonPath('attributes.usage', ['sent_tokens' => 100, 'sent_gifts' => 1, 'remaining_tokens' => 900, 'remaining_gifts' => 2])
        ->assertJsonPath('attributes.can_send', true)
        ->assertJsonPath('attributes.problem', null)
        ->assertJsonPath('attributes.balance', 440)
        ->assertJsonPath('attributes.recent.0.direction', 'received')
        ->assertJsonPath('attributes.recent.0.username', 'alex')
        ->assertJsonPath('attributes.recent.1.direction', 'sent')
        ->assertJsonPath('attributes.recent.1.message', 'For the server');
});

test('nothing about gifts answers while the feature is off, and the gifts already sent stay', function (): void {
    $sam = player(500);
    $alex = player();
    sendGift($sam, ['username' => $alex->username])->assertCreated();

    Features::instance()->store(['token-gifts' => false]);

    sendGift($sam, ['username' => $alex->username])->assertNotFound()->assertJsonPath('errors.0.code', 'FeatureDisabledException');
    $this->actingAs($sam)->getJson('/api/client/account/wallet/gifts')->assertNotFound();
    $this->actingAs($alex)->getJson('/api/client/account/wallet')->assertOk()->assertJsonPath('meta.balance', 100);
});

test('gifts are off until an administrator turns them on', function (): void {
    expect(FeatureRegistry::get('token-gifts')->default)->toBeFalse()
        ->and(FeatureRegistry::get('token-gifts')->group)->toBe(FeatureGroup::Shop);
});
