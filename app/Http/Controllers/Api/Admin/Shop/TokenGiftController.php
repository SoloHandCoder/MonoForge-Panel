<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Admin\Shop;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\QueryParam;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\Subgroup;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseField;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Controllers\Api\Admin\AdminApiController;
use Pterodactyl\Http\Requests\Api\Admin\Shop\GetShopRequest;
use Pterodactyl\Http\Requests\Api\Admin\Shop\UpdateGiftSettingsRequest;
use Pterodactyl\Models\Billing\TokenGift;
use Pterodactyl\Services\Billing\GiftSettings;

/**
 * Shop > Gifts: the gift limits and the log of every gift sent. Both stay reachable while the
 * `token-gifts` feature is off, so the limits can be set before it is turned on.
 */
#[Group('Admin API', 'Root administrator endpoints for managing panel configuration and resources.')]
#[Subgroup('Shop', 'The token shop: gift tokens.')]
class TokenGiftController extends AdminApiController
{
    private const array SETTINGS_EXAMPLE = [
        'min_tokens' => 10,
        'max_tokens' => 1000,
        'daily_tokens' => 2000,
        'daily_gifts' => 5,
        'daily_received_tokens' => 5000,
        'min_account_age_days' => 7,
        'friends_only' => false,
        'block_same_network' => true,
    ];

    private const array GIFT_EXAMPLE = [
        'id' => 12,
        'sender' => ['id' => 2, 'username' => 'sam', 'email' => 'sam@example.com'],
        'recipient' => ['id' => 9, 'username' => 'alex', 'email' => 'alex@example.com'],
        'tokens' => 250,
        'message' => 'Happy birthday!',
        'created_at' => '2026-12-09T12:00:00+00:00',
    ];

    /** One gift in the admin log, as an OpenAPI schema (the example alone cannot say what is nullable). */
    private const array GIFT_LIST_SCHEMA = [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['id', 'sender', 'recipient', 'tokens', 'message', 'created_at'],
            'properties' => [
                'id' => ['type' => 'integer', 'description' => 'The gift ID.', 'example' => 12],
                'sender' => self::USER_SCHEMA,
                'recipient' => self::USER_SCHEMA,
                'tokens' => ['type' => 'integer', 'description' => 'The tokens of the gift.', 'example' => 250],
                'message' => ['type' => 'string', 'nullable' => true, 'description' => 'The plain-text message, or null.', 'example' => 'Happy birthday!'],
                'created_at' => ['type' => 'string', 'description' => 'When it was sent (ISO 8601).', 'example' => '2026-12-09T12:00:00+00:00'],
            ],
        ],
    ];

    /** The sender or recipient of a gift: id and email are null once the account is deleted. */
    private const array USER_SCHEMA = [
        'type' => 'object',
        'required' => ['id', 'username', 'email'],
        'properties' => [
            'id' => ['type' => 'integer', 'nullable' => true, 'example' => 2],
            'username' => ['type' => 'string', 'description' => 'The username when the gift was sent.', 'example' => 'sam'],
            'email' => ['type' => 'string', 'nullable' => true, 'example' => 'sam@example.com'],
        ],
    ];

    #[Endpoint('Get gift settings', "Returns the gift limits: the fewest and most tokens per gift, the most tokens and gifts a player may send in any 24 hours and the most gifted tokens a player may receive in them (0 is no limit), how many days old an account must be to send a gift, whether gifts may only go to friends, and whether a gift to an account that signed up from the sender's network (/24 or /48) is refused. Whether players can send gifts at all is the token-gifts panel feature.")]
    #[ResponseField('min_tokens', 'integer', 'The fewest tokens one gift may be.', required: true)]
    #[ResponseField('max_tokens', 'integer', 'The most tokens one gift may be.', required: true)]
    #[ResponseField('daily_tokens', 'integer', 'The most tokens a player may send in 24 hours; 0 is no limit.', required: true)]
    #[ResponseField('daily_gifts', 'integer', 'The most gifts a player may send in 24 hours; 0 is no limit.', required: true)]
    #[ResponseField('daily_received_tokens', 'integer', 'The most gifted tokens a player may receive in 24 hours; 0 is no limit.', required: true)]
    #[ResponseField('min_account_age_days', 'integer', 'How many days old an account must be to send a gift.', required: true)]
    #[ResponseField('friends_only', 'boolean', 'Whether gifts may only go to friends.', required: true)]
    #[ResponseField('block_same_network', 'boolean', "Whether a gift to an account that signed up from the sender's network is refused.", required: true)]
    #[ScribeResponse(self::SETTINGS_EXAMPLE, description: 'Settings returned.')]
    public function settings(GetShopRequest $request): JsonResponse
    {
        return new JsonResponse(GiftSettings::toArray());
    }

    #[Endpoint('Update gift settings', 'Sets the gift limits (see Get gift settings); min_tokens may not be more than max_tokens. Root administrators only.')]
    #[ResponseField('min_tokens', 'integer', 'The fewest tokens one gift may be.', required: true)]
    #[ResponseField('max_tokens', 'integer', 'The most tokens one gift may be.', required: true)]
    #[ResponseField('daily_tokens', 'integer', 'The most tokens a player may send in 24 hours; 0 is no limit.', required: true)]
    #[ResponseField('daily_gifts', 'integer', 'The most gifts a player may send in 24 hours; 0 is no limit.', required: true)]
    #[ResponseField('daily_received_tokens', 'integer', 'The most gifted tokens a player may receive in 24 hours; 0 is no limit.', required: true)]
    #[ResponseField('min_account_age_days', 'integer', 'How many days old an account must be to send a gift.', required: true)]
    #[ResponseField('friends_only', 'boolean', 'Whether gifts may only go to friends.', required: true)]
    #[ResponseField('block_same_network', 'boolean', "Whether a gift to an account that signed up from the sender's network is refused.", required: true)]
    #[ScribeResponse(self::SETTINGS_EXAMPLE, description: 'Settings saved.')]
    public function updateSettings(UpdateGiftSettingsRequest $request): JsonResponse
    {
        GiftSettings::store($request->settings());
        $settings = GiftSettings::toArray();

        Activity::event('admin:shop.gifts.update')
            ->property([
                'max' => $settings['max_tokens'],
                'daily' => $settings['daily_tokens'],
                'gifts' => $settings['daily_gifts'],
                'age' => $settings['min_account_age_days'],
            ])
            ->log();

        return new JsonResponse($settings);
    }

    #[Endpoint('List gifts', 'Returns every gift sent, newest first, 50 a page: who sent it to whom (the usernames as they were when it was sent; id and email are null for a deleted account), the tokens and the message.')]
    #[QueryParam('user', 'integer', 'Only gifts this user sent or received.', required: false, example: 2)]
    #[QueryParam('page', 'integer', 'Page number to return.', required: false, example: 1)]
    #[ResponseField('data', description: 'The gifts.', required: true, schema: self::GIFT_LIST_SCHEMA)]
    #[ResponseField('meta', description: 'The page of the log.', required: true)]
    #[ResponseField('meta.current_page', 'integer', 'The page returned.', required: true)]
    #[ResponseField('meta.last_page', 'integer', 'The last page.', required: true)]
    #[ResponseField('meta.total', 'integer', 'The number of gifts.', required: true)]
    #[ScribeResponse(['data' => [self::GIFT_EXAMPLE], 'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1]], description: 'Gifts returned.')]
    public function index(GetShopRequest $request): JsonResponse
    {
        $user = $request->integer('user');
        $gifts = TokenGift::query()
            ->with(['sender', 'recipient'])
            ->when($user > 0, fn (Builder $query): Builder => $query->where(fn (Builder $inner): Builder => $inner->where('sender_id', $user)->orWhere('recipient_id', $user)))
            ->latest('id')
            ->paginate(50);

        return new JsonResponse([
            'data' => array_map(fn (TokenGift $gift): array => $gift->toAdminArray(), $gifts->items()),
            'meta' => ['current_page' => $gifts->currentPage(), 'last_page' => $gifts->lastPage(), 'total' => $gifts->total()],
        ]);
    }
}
