<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\BodyParam;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\Subgroup;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseField;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Requests\Api\Client\Account\UpdateAlertSettingsRequest;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;
use Pterodactyl\Models\User;

/**
 * The account's crash and downtime alert choices, for all servers it owns.
 */
#[Group('Client API', 'Endpoints authenticated as a panel user using a client API token.')]
#[Subgroup('Account', 'View and update the authenticated user account.')]
class AlertSettingsController extends ClientApiController
{
    public const string RESOURCE_NAME = 'alert_settings';

    private const array EXAMPLE = [
        'object' => self::RESOURCE_NAME,
        'attributes' => ['email' => true],
    ];

    #[Endpoint('Get crash alert settings', 'Returns whether crash and downtime alerts of the servers you own are also sent by email. Panel notices are always shown.')]
    #[ResponseField('attributes.email', 'boolean', 'Whether alerts are emailed.', example: true)]
    #[ScribeResponse(self::EXAMPLE, description: 'Alert settings returned.')]
    public function show(ClientApiRequest $request): JsonResponse
    {
        return new JsonResponse($this->payload($request->user()));
    }

    #[Endpoint('Update crash alert settings', 'Turns the crash and downtime alert emails for the servers you own on or off.')]
    #[BodyParam('email', 'boolean', 'Whether alerts are emailed.', required: true, example: false)]
    #[ResponseField('attributes.email', 'boolean', 'Whether alerts are emailed.', example: false)]
    #[ScribeResponse(['object' => self::RESOURCE_NAME, 'attributes' => ['email' => false]], description: 'Alert settings saved.')]
    public function update(UpdateAlertSettingsRequest $request): JsonResponse
    {
        $user = $request->user();
        $email = $request->boolean('email');

        if ($user->server_alert_emails !== $email) {
            $user->forceFill(['server_alert_emails' => $email])->save();

            Activity::event('user:account.alert-emails')
                ->subject($user)
                ->property(['state' => $email ? 'on' : 'off'])
                ->log();
        }

        return new JsonResponse($this->payload($user));
    }

    /**
     * @return array{object: string, attributes: array{email: bool}}
     */
    private function payload(User $user): array
    {
        return ['object' => self::RESOURCE_NAME, 'attributes' => ['email' => $user->server_alert_emails]];
    }
}
