<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\ResponseField;
use Knuckles\Scribe\Attributes\Subgroup;
use Pterodactyl\Exceptions\Billing\DailyRewardException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Services\Billing\DailyRewardService;
use Pterodactyl\Services\Billing\TokenWallet;

#[Group('Client API', 'Endpoints authenticated as a panel user using a client API token.')]
#[Subgroup('Account Wallet', 'The token balance and token history of the authenticated user.')]
class DailyRewardController extends ClientApiController
{
    private const array STATUS_EXAMPLE = [
        'tokens' => 10,
        'streak_days' => 7,
        'streak_bonus_tokens' => 50,
        'streak' => 6,
        'claimed_today' => false,
        'can_claim' => true,
        'reason' => null,
        'next' => ['streak_day' => 7, 'tokens' => 60, 'bonus' => true],
        'resets_at' => '2026-12-10T00:00:00+00:00',
    ];

    private const array CLAIMED_EXAMPLE = [
        'tokens' => 10,
        'bonus_tokens' => 50,
        'streak' => 7,
        'balance' => 1560,
    ];

    private const array REFUSED_EXAMPLE = [
        'errors' => [[
            'code' => 'DailyRewardException',
            'status' => '409',
            'detail' => DailyRewardException::ALREADY_CLAIMED,
        ]],
    ];

    public function __construct(private readonly DailyRewardService $rewards, private readonly TokenWallet $wallet) {}

    #[Endpoint('Get daily reward', "Returns the daily reward of the authenticated user: the tokens every claim gives, the streak bonus every streak_days days in a row, the user's current streak, whether today's reward (a calendar day in the panel's timezone) was claimed, and why it cannot be claimed when can_claim is false.")]
    #[ResponseField('streak', 'integer', 'The days in a row the user claimed, up to today or yesterday; 0 once a day was missed.')]
    #[ResponseField('reason', 'string', "Why today's reward cannot be claimed; null when it can or was already claimed.", nullable: true)]
    #[ResponseField('next', 'object', 'The next claim: its day in the streak (1 to streak_days), the tokens it gives in all, and whether that includes the streak bonus.')]
    #[ResponseField('resets_at', 'string', 'When the next calendar day starts and a new reward can be claimed.')]
    #[ScribeResponse(self::STATUS_EXAMPLE, description: 'Daily reward returned.')]
    public function show(ClientApiRequest $request): JsonResponse
    {
        return new JsonResponse($this->rewards->status($request->user(), $request->ip()));
    }

    #[Endpoint('Claim daily reward', "Claims today's reward: the daily tokens, plus the streak bonus on the last day of a streak, are added to the wallet. Once per account and calendar day, and once per day per network (/24 or /48) and linked Discord or Google account. The administrator may require a linked Discord or Google account, or a server or a purchase.")]
    #[ResponseField('tokens', 'integer', 'The daily tokens added.')]
    #[ResponseField('bonus_tokens', 'integer', 'The streak bonus added with them; 0 on most days.')]
    #[ResponseField('streak', 'integer', 'The days in a row the user claimed, today included.')]
    #[ResponseField('balance', 'integer', 'The token balance afterwards.')]
    #[ScribeResponse(self::CLAIMED_EXAMPLE, description: 'Reward claimed.')]
    #[ScribeResponse(self::REFUSED_EXAMPLE, status: 409, description: "Today's reward was already claimed by this account, its network or its linked account.")]
    public function store(ClientApiRequest $request): JsonResponse
    {
        $user = $request->user();
        $claim = $this->rewards->claim($user, $request->ip());

        Activity::event('user:daily-reward.claim')
            ->property(['tokens' => $claim->total(), 'streak' => $claim->streak])
            ->log();

        return new JsonResponse([
            'tokens' => $claim->tokens,
            'bonus_tokens' => $claim->bonus_tokens,
            'streak' => $claim->streak,
            'balance' => $this->wallet->balance($user),
        ]);
    }
}
