<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Account\Gifts;

use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Models\Billing\TokenGift;
use Pterodactyl\Services\Billing\GiftSettings;

class SendTokenGiftRequest extends ClientApiRequest
{
    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'min:1', 'max:191'],
            'tokens' => ['required', 'integer', 'min:1', 'max:'.GiftSettings::MAX_TOKENS],
            'message' => ['nullable', 'string', 'max:'.TokenGift::MESSAGE_LENGTH],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'username' => 'Username',
            'tokens' => 'Tokens',
            'message' => 'Message',
            'idempotency_key' => 'Idempotency key',
        ];
    }
}
