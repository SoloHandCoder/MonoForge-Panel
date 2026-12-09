<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Alerts;

use Closure;
use Pterodactyl\Services\Alerts\DiscordWebhook;

class UpdateServerAlertsRequest extends ServerAlertsRequest
{
    /** @return Closure(string, mixed, Closure): void */
    public static function webhookRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && mb_trim($value) !== '' && ! DiscordWebhook::valid(mb_trim($value))) {
                $fail(DiscordWebhook::INVALID);
            }
        };
    }

    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [
            'discord_webhook' => ['present', 'nullable', 'string', 'max:'.DiscordWebhook::MAX_LENGTH, self::webhookRule()],
        ];
    }

    /** The webhook URL to store, or null to remove it. */
    public function webhook(): ?string
    {
        $value = $this->validated('discord_webhook');

        return is_string($value) && mb_trim($value) !== '' ? mb_trim($value) : null;
    }
}
