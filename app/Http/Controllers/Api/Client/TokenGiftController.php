<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\BodyParam;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\Subgroup;
use Pterodactyl\Exceptions\Billing\TokenGiftException;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseField;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Requests\Api\Client\Account\Gifts\SendTokenGiftRequest;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Models\Billing\TokenGift;
use Pterodactyl\Services\Billing\GiftSettings;
use Pterodactyl\Services\Billing\TokenGiftService;
use Pterodactyl\Services\Billing\TokenWallet;

/**
 * Gift tokens: send tokens from your wallet to another player.
 */
#[Group('Client API', 'Endpoints authenticated as a panel user using a client API token.')]
#[Subgroup('Account Wallet', 'The token balance and token history of the authenticated user.')]
class TokenGiftController extends ClientApiController
{
    private const array GIFT_EXAMPLE = [
        'id' => 12,
        'direction' => 'sent',
        'username' => 'alex',
        'tokens' => 250,
        'message' => 'Happy birthday!',
        'created_at' => '2026-12-09T12:00:00+00:00',
    ];

    private const array REFUSED_ERROR = [
        'errors' => [['code' => 'TokenGiftException', 'status' => '422', 'detail' => 'This gift needs 250 tokens, but your balance is 100 tokens.']],
    ];

    public function __construct(private readonly TokenGiftService $gifts, private readonly TokenWallet $wallet) {}

    #[Endpoint('Get gifts', 'Returns the gift limits, what you sent in the last 24 hours, whether your account may send gifts yet, your balance, and your latest gifts, sent and received.')]
    #[ResponseField('object', 'string', required: true)]
    #[ResponseField('attributes.limits.min_tokens', 'integer', 'The fewest tokens one gift may be.', required: true)]
    #[ResponseField('attributes.limits.max_tokens', 'integer', 'The most tokens one gift may be.', required: true)]
    #[ResponseField('attributes.limits.daily_tokens', 'integer', 'The most tokens you may send in 24 hours; 0 is no limit.', required: true)]
    #[ResponseField('attributes.limits.daily_gifts', 'integer', 'The most gifts you may send in 24 hours; 0 is no limit.', required: true)]
    #[ResponseField('attributes.limits.friends_only', 'boolean', 'Whether gifts may only go to friends.', required: true)]
    #[ResponseField('attributes.limits.message_length', 'integer', 'The longest message a gift may carry.', required: true)]
    #[ResponseField('attributes.usage.sent_tokens', 'integer', 'Tokens you sent as gifts in the last 24 hours.', required: true)]
    #[ResponseField('attributes.usage.sent_gifts', 'integer', 'Gifts you sent in the last 24 hours.', required: true)]
    #[ResponseField('attributes.usage.remaining_tokens', 'integer', 'Tokens you may still send in the next 24 hours; null without a limit.', required: true, nullable: true)]
    #[ResponseField('attributes.usage.remaining_gifts', 'integer', 'Gifts you may still send in the next 24 hours; null without a limit.', required: true, nullable: true)]
    #[ResponseField('attributes.can_send', 'boolean', 'Whether your account is old enough to send gifts.', required: true)]
    #[ResponseField('attributes.problem', 'string', 'Why your account cannot send gifts yet; null when it can.', required: true, nullable: true)]
    #[ResponseField('attributes.balance', 'integer', 'Your token balance.', required: true)]
    #[ResponseField('attributes.recent', description: 'Your latest gifts, newest first (at most 10).', required: true)]
    #[ResponseField('attributes.recent[].id', 'integer', 'The gift ID.', required: true)]
    #[ResponseField('attributes.recent[].direction', 'string', 'Whether you sent or received it.', required: true, enum: ['sent', 'received'])]
    #[ResponseField('attributes.recent[].username', 'string', 'The other player: the recipient of a gift you sent, the sender of one you received.', required: true)]
    #[ResponseField('attributes.recent[].tokens', 'integer', 'The tokens of the gift.', required: true)]
    #[ResponseField('attributes.recent[].message', 'string', 'The plain-text message, or null.', required: true, nullable: true)]
    #[ResponseField('attributes.recent[].created_at', 'string', 'When it was sent (ISO 8601).', required: true)]
    #[ScribeResponse([
        'object' => 'token_gifts',
        'attributes' => [
            'limits' => ['min_tokens' => 10, 'max_tokens' => 1000, 'daily_tokens' => 2000, 'daily_gifts' => 5, 'friends_only' => false, 'message_length' => 140],
            'usage' => ['sent_tokens' => 250, 'sent_gifts' => 1, 'remaining_tokens' => 1750, 'remaining_gifts' => 4],
            'can_send' => true,
            'problem' => null,
            'balance' => 1500,
            'recent' => [self::GIFT_EXAMPLE],
        ],
    ], description: 'Gifts returned.')]
    public function index(ClientApiRequest $request): JsonResponse
    {
        $user = $request->user();
        $problem = $this->gifts->accountProblem($user);

        return new JsonResponse([
            'object' => 'token_gifts',
            'attributes' => [
                'limits' => [
                    'min_tokens' => GiftSettings::minTokens(),
                    'max_tokens' => GiftSettings::maxTokens(),
                    'daily_tokens' => GiftSettings::dailyTokens(),
                    'daily_gifts' => GiftSettings::dailyGifts(),
                    'friends_only' => GiftSettings::friendsOnly(),
                    'message_length' => TokenGift::MESSAGE_LENGTH,
                ],
                'usage' => $this->gifts->usage($user),
                'can_send' => $problem === null,
                'problem' => $problem,
                'balance' => $this->wallet->balance($user),
                'recent' => array_map(fn (TokenGift $gift): array => $gift->toPlayerArray($user), $this->gifts->recent($user)),
            ],
        ]);
    }

    /**
     * @throws TokenGiftException
     */
    #[Endpoint('Send gift', 'Sends tokens from your wallet to another player, by username, with an optional plain-text message (one line, at most 140 characters). The recipient gets a panel notice. Refused when your balance is too low, the amount is outside the gift limits, you would pass the limits of the last 24 hours (yours, or what the recipient may receive), your account is too new, gifts may only go to friends and the recipient is not one, or the recipient signed up from your network. Repeating a request with the same idempotency key returns the gift it already sent without charging again. Gifts are final: they are not refunded or taken back. Browser sessions only; limited to 10 a minute.')]
    #[BodyParam('username', 'string', "The recipient's username.", required: true, example: 'alex')]
    #[BodyParam('tokens', 'integer', 'The tokens to send.', required: true, example: 250)]
    #[BodyParam('message', 'string', 'An optional plain-text message, at most 140 characters.', required: false, example: 'Happy birthday!')]
    #[BodyParam('idempotency_key', 'string', 'A random key of 16 to 100 letters, digits, dashes and underscores, new for every gift.', required: true, example: 'c0b8a3f6-2e1d-4d7a-9f4b-5a6e7c8d9e0f')]
    #[ResponseField('object', 'string', required: true)]
    #[ResponseField('attributes.id', 'integer', 'The gift ID.', required: true)]
    #[ResponseField('attributes.direction', 'string', 'Always sent.', required: true, enum: ['sent', 'received'])]
    #[ResponseField('attributes.username', 'string', 'The recipient.', required: true)]
    #[ResponseField('attributes.tokens', 'integer', 'The tokens sent.', required: true)]
    #[ResponseField('attributes.message', 'string', 'The message as stored, or null.', required: true, nullable: true)]
    #[ResponseField('attributes.created_at', 'string', 'When it was sent (ISO 8601).', required: true)]
    #[ResponseField('attributes.balance', 'integer', 'Your token balance afterwards.', required: true)]
    #[ScribeResponse(['object' => TokenGift::RESOURCE_NAME, 'attributes' => [...self::GIFT_EXAMPLE, 'balance' => 1250]], status: 201, description: 'Gift sent.')]
    #[ScribeResponse(['object' => TokenGift::RESOURCE_NAME, 'attributes' => [...self::GIFT_EXAMPLE, 'balance' => 1250]], status: 200, description: 'The idempotency key already sent this gift; nothing was charged again.')]
    #[ScribeResponse(self::REFUSED_ERROR, status: 422, description: 'The gift is not allowed (balance, limits, account age, friends only, same network, a username no player has).')]
    public function store(SendTokenGiftRequest $request): JsonResponse
    {
        $user = $request->user();
        $gift = $this->gifts->send(
            $user,
            $request->string('username')->toString(),
            $request->integer('tokens'),
            $request->filled('message') ? $request->string('message')->toString() : null,
            $request->string('idempotency_key')->toString(),
            $request->ip(),
        );

        if ($gift->wasRecentlyCreated) {
            Activity::event('user:gift.send')
                ->subject($user)
                ->property(['username' => $gift->recipient_username, 'tokens' => $gift->tokens])
                ->log();
        }

        return new JsonResponse([
            'object' => TokenGift::RESOURCE_NAME,
            'attributes' => [...$gift->toPlayerArray($user), 'balance' => $this->wallet->balance($user)],
        ], $gift->wasRecentlyCreated ? JsonResponse::HTTP_CREATED : JsonResponse::HTTP_OK);
    }
}
