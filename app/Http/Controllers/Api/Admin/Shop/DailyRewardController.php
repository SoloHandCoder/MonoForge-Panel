<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Admin\Shop;

use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\ResponseField;
use Knuckles\Scribe\Attributes\Subgroup;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Controllers\Api\Admin\AdminApiController;
use Pterodactyl\Http\Requests\Api\Admin\Shop\GetShopRequest;
use Pterodactyl\Http\Requests\Api\Admin\Shop\UpdateDailyRewardSettingsRequest;
use Pterodactyl\Models\Billing\DailyRewardClaim;
use Pterodactyl\Services\Billing\DailyRewardService;
use Pterodactyl\Services\Billing\DailyRewardSettings;

#[Group('Admin API', 'Root administrator endpoints for managing panel configuration and resources.')]
#[Subgroup('Shop', 'The token shop: daily rewards.')]
class DailyRewardController extends AdminApiController
{
    /** The most recent claims the list shows. */
    public const int LIST_LIMIT = 50;

    private const array SETTINGS_EXAMPLE = [
        'tokens' => 10,
        'streak_days' => 7,
        'streak_bonus_tokens' => 50,
        'require_linked_account' => true,
        'require_customer' => false,
    ];

    private const array INDEX_EXAMPLE = [
        'settings' => self::SETTINGS_EXAMPLE,
        'stats' => [
            'today' => ['claims' => 12, 'tokens' => 170],
            'last_7_days' => ['claims' => 80, 'tokens' => 1150],
            'last_30_days' => ['claims' => 310, 'tokens' => 4400],
        ],
        'claims' => [[
            'id' => 41,
            'user' => ['id' => 7, 'username' => 'player'],
            'claim_date' => '2026-12-09',
            'streak' => 7,
            'tokens' => 10,
            'bonus_tokens' => 50,
            'created_at' => '2026-12-09T08:12:00+00:00',
        ]],
    ];

    public function __construct(private readonly DailyRewardService $rewards) {}

    #[Endpoint('Get daily rewards', 'Returns the daily reward settings, the claims and tokens given today and over the last 7 and 30 days, and the latest 50 claims. Whether players can claim at all is the daily-rewards switch under Settings > Features (off until it is turned on).')]
    #[ResponseField('stats', 'object', 'Claims and tokens (daily tokens and streak bonuses) by calendar day in the panel timezone: today, the last 7 days and the last 30 days, today included.')]
    #[ResponseField('claims', description: 'The latest claims, newest first.')]
    #[ResponseField('user', 'object', 'The player; null once the account was deleted.', nullable: true)]
    #[ScribeResponse(self::INDEX_EXAMPLE, description: 'Daily rewards returned.')]
    public function index(GetShopRequest $request): JsonResponse
    {
        $claims = DailyRewardClaim::query()
            ->with('user')
            ->latest('id')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (DailyRewardClaim $claim): array => [
                'id' => $claim->id,
                'user' => $claim->user === null ? null : ['id' => $claim->user->id, 'username' => $claim->user->username],
                'claim_date' => $claim->claim_date->toDateString(),
                'streak' => $claim->streak,
                'tokens' => $claim->tokens,
                'bonus_tokens' => $claim->bonus_tokens,
                'created_at' => $claim->created_at->toAtomString(),
            ]);

        return new JsonResponse([
            'settings' => DailyRewardSettings::toArray(),
            'stats' => $this->rewards->stats(),
            'claims' => $claims->all(),
        ]);
    }

    #[Endpoint('Update daily reward settings', 'Sets the tokens each claim gives, the streak length (2 to 60 days) and the bonus its last day adds (0 is none), and whether claiming needs a linked Discord or Google account or a server or purchase. Root administrators only.')]
    #[ScribeResponse(self::SETTINGS_EXAMPLE, description: 'Settings saved.')]
    public function update(UpdateDailyRewardSettingsRequest $request): JsonResponse
    {
        $settings = $request->settings();
        DailyRewardSettings::store($settings);

        Activity::event('admin:shop.daily-rewards.update')
            ->property([
                'tokens' => DailyRewardSettings::tokens(),
                'days' => DailyRewardSettings::streakDays(),
                'bonus' => DailyRewardSettings::streakBonus(),
            ])
            ->log();

        return new JsonResponse(DailyRewardSettings::toArray());
    }
}
