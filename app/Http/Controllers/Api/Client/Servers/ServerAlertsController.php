<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Client\Servers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Knuckles\Scribe\Attributes\BodyParam;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\Subgroup;
use Pterodactyl\Exceptions\Alerts\DiscordWebhookException;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseField;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Pterodactyl\Http\Requests\Api\Client\Servers\Alerts\ServerAlertsRequest;
use Pterodactyl\Http\Requests\Api\Client\Servers\Alerts\TestServerAlertRequest;
use Pterodactyl\Http\Requests\Api\Client\Servers\Alerts\UpdateServerAlertsRequest;
use Pterodactyl\Models\Alerts\ServerAlertSettings;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Alerts\AlertMessage;
use Pterodactyl\Services\Alerts\DiscordWebhook;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Where the crash and downtime alerts of a server go: always a panel notice and, unless the
 * owner turned them off, an email; optionally a Discord webhook set here. Owner only.
 */
#[Group('Client API', 'Endpoints authenticated as a panel user using a client API token.')]
#[Subgroup('Server Settings', 'Rename, reinstall, and update Docker image settings for an accessible server.')]
class ServerAlertsController extends ClientApiController
{
    public const string RESOURCE_NAME = 'server_alerts';

    /** Test messages a server may send to Discord within TEST_DECAY_SECONDS. */
    public const int TEST_ATTEMPTS = 5;

    public const int TEST_DECAY_SECONDS = 600;

    private const array EXAMPLE = [
        'object' => self::RESOURCE_NAME,
        'attributes' => [
            'discord_webhook_set' => true,
            'discord_webhook_hint' => 'discord.com, webhook ...5678',
            'email' => true,
        ],
    ];

    private const array OWNER_ONLY_ERROR = [
        'errors' => [[
            'code' => 'AuthorizationException',
            'status' => '403',
            'detail' => 'This action is unauthorized.',
        ]],
    ];

    private const array REJECTED_ERROR = [
        'errors' => [[
            'code' => 'UnprocessableEntityHttpException',
            'status' => '422',
            'detail' => 'Discord refused the message (HTTP 404). The webhook may have been deleted; copy its URL again.',
        ]],
    ];

    private const array THROTTLED_ERROR = [
        'errors' => [[
            'code' => 'TooManyRequestsHttpException',
            'status' => '429',
            'detail' => 'Too many test messages. Try again in a few minutes.',
        ]],
    ];

    private const array UNREACHABLE_ERROR = [
        'errors' => [[
            'code' => 'ServiceUnavailableHttpException',
            'status' => '503',
            'detail' => 'Discord could not be reached. Try again in a minute.',
        ]],
    ];

    public function __construct(private readonly DiscordWebhook $discord) {}

    #[Endpoint('Get server crash alerts', "Returns where the server's crash and downtime alerts go. The owner always gets a panel notice when the server crashes, fails to start or goes offline unexpectedly, and another when it is back online; an email too unless they turned alert emails off; and a Discord message when a webhook is set. The webhook URL is never returned, only a hint. Only the server owner (or a root administrator) may use this.")]
    #[ResponseField('attributes.discord_webhook_set', 'boolean', 'Whether a Discord webhook is set.', example: true)]
    #[ResponseField('attributes.discord_webhook_hint', 'string', 'The host and the end of the webhook ID, never its token; null without a webhook.', required: false, example: 'discord.com, webhook ...5678', nullable: true)]
    #[ResponseField('attributes.email', 'boolean', "Whether the owner gets alerts by email (the owner's setting for all their servers).", example: true)]
    #[ScribeResponse(self::EXAMPLE, description: 'Alert settings returned.')]
    #[ScribeResponse(self::OWNER_ONLY_ERROR, status: 403, description: 'Only the server owner may see where its alerts go.')]
    public function show(ServerAlertsRequest $request, Server $server): JsonResponse
    {
        return new JsonResponse($this->payload($server));
    }

    #[Endpoint('Update server crash alerts', 'Sets or removes the Discord webhook the alerts of this server are posted to. It must be an https Discord webhook URL (https://discord.com/api/webhooks/<id>/<token>); null or an empty string removes it. The URL is stored encrypted and never returned.')]
    #[BodyParam('discord_webhook', 'string', 'The Discord webhook URL, or null to remove it.', required: true, example: 'https://discord.com/api/webhooks/123456789012345678/AbCdEfGhIjKlMnOpQrStUvWxYz0123456789', nullable: true)]
    #[ResponseField('attributes.discord_webhook_set', 'boolean', 'Whether a Discord webhook is set.', example: true)]
    #[ResponseField('attributes.discord_webhook_hint', 'string', 'The host and the end of the webhook ID, never its token; null without a webhook.', required: false, example: 'discord.com, webhook ...5678', nullable: true)]
    #[ResponseField('attributes.email', 'boolean', "Whether the owner gets alerts by email (the owner's setting for all their servers).", example: true)]
    #[ScribeResponse(self::EXAMPLE, description: 'Alert settings saved.')]
    #[ScribeResponse(self::OWNER_ONLY_ERROR, status: 403, description: 'Only the server owner may change where its alerts go.')]
    public function update(UpdateServerAlertsRequest $request, Server $server): JsonResponse
    {
        $webhook = $request->webhook();
        $settings = ServerAlertSettings::query()->find($server->id);
        $current = $settings?->discord_webhook;

        if ($webhook !== $current) {
            ServerAlertSettings::query()->updateOrCreate(['server_id' => $server->id], ['discord_webhook' => $webhook]);

            Activity::event($webhook === null ? 'server:alerts.discord-removed' : 'server:alerts.discord-set')
                ->subject($server)
                ->log();
        }

        return new JsonResponse($this->payload($server));
    }

    #[Endpoint('Send a test crash alert', 'Posts a test message to the Discord webhook given in the body (to try it before saving), or to the saved one. Limited to 5 test messages per server every 10 minutes.')]
    #[BodyParam('discord_webhook', 'string', 'A Discord webhook URL to try; leave out or null for the saved one.', required: false, example: 'https://discord.com/api/webhooks/123456789012345678/AbCdEfGhIjKlMnOpQrStUvWxYz0123456789', nullable: true)]
    #[ScribeResponse(status: 204, description: 'Test message delivered.')]
    #[ScribeResponse(self::OWNER_ONLY_ERROR, status: 403, description: 'Only the server owner may send test alerts.')]
    #[ScribeResponse(self::REJECTED_ERROR, status: 422, description: 'Discord refused the message (a deleted webhook or a wrong token). A validation error when no webhook URL was given and none is saved.')]
    #[ScribeResponse(self::THROTTLED_ERROR, status: 429, description: 'Too many test messages.')]
    #[ScribeResponse(self::UNREACHABLE_ERROR, status: 503, description: 'Discord could not be reached.')]
    public function test(TestServerAlertRequest $request, Server $server): Response
    {
        $webhook = $request->webhook() ?? ServerAlertSettings::query()->find($server->id)?->discord_webhook;
        if (! is_string($webhook) || $webhook === '') {
            throw ValidationException::withMessages(['discord_webhook' => 'Set a Discord webhook URL first.']);
        }

        $key = 'server-alerts:discord-test:'.$server->id;
        if (RateLimiter::tooManyAttempts($key, self::TEST_ATTEMPTS)) {
            throw new TooManyRequestsHttpException(RateLimiter::availableIn($key), 'Too many test messages. Try again in a few minutes.');
        }

        RateLimiter::hit($key, self::TEST_DECAY_SECONDS);

        try {
            $this->discord->send($webhook, AlertMessage::test($server)->discord());
        } catch (DiscordWebhookException $discordWebhookException) {
            throw $discordWebhookException->rejected
                ? new UnprocessableEntityHttpException($discordWebhookException->getMessage())
                : new ServiceUnavailableHttpException(null, $discordWebhookException->getMessage());
        }

        Activity::event('server:alerts.discord-test')->subject($server)->log();

        return $this->returnNoContent();
    }

    /**
     * @return array{object: string, attributes: array{discord_webhook_set: bool, discord_webhook_hint: string|null, email: bool}}
     */
    private function payload(Server $server): array
    {
        $webhook = ServerAlertSettings::query()->find($server->id)?->discord_webhook;
        $owner = User::query()->find($server->owner_id);

        return [
            'object' => self::RESOURCE_NAME,
            'attributes' => [
                'discord_webhook_set' => is_string($webhook) && $webhook !== '',
                'discord_webhook_hint' => is_string($webhook) && $webhook !== '' ? DiscordWebhook::hint($webhook) : null,
                'email' => $owner instanceof User ? $owner->server_alert_emails : true,
            ],
        ];
    }
}
