<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Admin\Shop;

use Pterodactyl\Http\Requests\Api\Admin\AdminApiRequest;
use Pterodactyl\Services\Billing\DailyRewardSettings;

/**
 * Daily rewards mint tokens, so only root administrators change their amounts and rules.
 */
class UpdateDailyRewardSettingsRequest extends AdminApiRequest
{
    public function permissions(): array
    {
        return [];
    }

    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [
            'tokens' => ['required', 'integer', 'min:1', 'max:'.DailyRewardSettings::MAX_TOKENS],
            'streak_days' => ['required', 'integer', 'min:'.DailyRewardSettings::MIN_STREAK_DAYS, 'max:'.DailyRewardSettings::MAX_STREAK_DAYS],
            'streak_bonus_tokens' => ['required', 'integer', 'min:0', 'max:'.DailyRewardSettings::MAX_TOKENS],
            'require_linked_account' => ['required', 'boolean'],
            'require_customer' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array{tokens: int, streak_days: int, streak_bonus_tokens: int, require_linked_account: bool, require_customer: bool}
     */
    public function settings(): array
    {
        return [
            'tokens' => $this->integer('tokens'),
            'streak_days' => $this->integer('streak_days'),
            'streak_bonus_tokens' => $this->integer('streak_bonus_tokens'),
            'require_linked_account' => $this->boolean('require_linked_account'),
            'require_customer' => $this->boolean('require_customer'),
        ];
    }
}
