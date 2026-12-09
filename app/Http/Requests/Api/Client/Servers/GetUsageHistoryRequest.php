<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers;

use Illuminate\Validation\Rule;
use Pterodactyl\Contracts\Http\ClientPermissionsRequest;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Services\UsageHistory\UsageHistory;

class GetUsageHistoryRequest extends ClientApiRequest implements ClientPermissionsRequest
{
    /**
     * The history continues the live graphs of the console, which come over the websocket, so
     * reading it needs the same permission as connecting.
     */
    public function permission(): string
    {
        return Permissions::WebsocketConnect->value;
    }

    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [
            'range' => ['sometimes', 'string', Rule::in(array_keys(UsageHistory::RANGES))],
        ];
    }

    public function range(): string
    {
        return $this->string('range', UsageHistory::DEFAULT_RANGE)->toString();
    }
}
