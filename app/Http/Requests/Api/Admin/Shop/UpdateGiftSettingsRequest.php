<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Admin\Shop;

use Pterodactyl\Http\Requests\Api\Admin\AdminApiRequest;
use Pterodactyl\Services\Billing\GiftSettings;

/**
 * The gift limits decide how many tokens can move between accounts, so only root administrators
 * change them.
 */
class UpdateGiftSettingsRequest extends AdminApiRequest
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
        $tokens = 'max:'.GiftSettings::MAX_TOKENS;

        return [
            'min_tokens' => ['required', 'integer', 'min:1', $tokens, 'lte:max_tokens'],
            'max_tokens' => ['required', 'integer', 'min:1', $tokens],
            'daily_tokens' => ['required', 'integer', 'min:0', $tokens],
            'daily_gifts' => ['required', 'integer', 'min:0', 'max:'.GiftSettings::MAX_DAILY_GIFTS],
            'daily_received_tokens' => ['required', 'integer', 'min:0', $tokens],
            'min_account_age_days' => ['required', 'integer', 'min:0', 'max:'.GiftSettings::MAX_ACCOUNT_AGE_DAYS],
            'friends_only' => ['required', 'boolean'],
            'block_same_network' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array{min_tokens: int, max_tokens: int, daily_tokens: int, daily_gifts: int, daily_received_tokens: int, min_account_age_days: int, friends_only: bool, block_same_network: bool}
     */
    public function settings(): array
    {
        return [
            'min_tokens' => $this->integer('min_tokens'),
            'max_tokens' => $this->integer('max_tokens'),
            'daily_tokens' => $this->integer('daily_tokens'),
            'daily_gifts' => $this->integer('daily_gifts'),
            'daily_received_tokens' => $this->integer('daily_received_tokens'),
            'min_account_age_days' => $this->integer('min_account_age_days'),
            'friends_only' => $this->boolean('friends_only'),
            'block_same_network' => $this->boolean('block_same_network'),
        ];
    }
}
