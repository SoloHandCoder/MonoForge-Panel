<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Alerts;

use Pterodactyl\Services\Alerts\DiscordWebhook;

class TestServerAlertRequest extends ServerAlertsRequest
{
    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [
            'discord_webhook' => ['sometimes', 'nullable', 'string', 'max:'.DiscordWebhook::MAX_LENGTH, UpdateServerAlertsRequest::webhookRule()],
        ];
    }

    /** A webhook URL to try before saving it, or null for the saved one. */
    public function webhook(): ?string
    {
        $value = $this->validated('discord_webhook');

        return is_string($value) && mb_trim($value) !== '' ? mb_trim($value) : null;
    }
}
