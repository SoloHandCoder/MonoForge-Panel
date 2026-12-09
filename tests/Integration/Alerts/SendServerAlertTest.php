<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Alerts\SendServerAlertTest;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Pterodactyl\Exceptions\Alerts\DiscordWebhookException;
use Pterodactyl\Jobs\Alerts\SendServerAlert;
use Pterodactyl\Models\Alerts\ServerAlertIncident;
use Pterodactyl\Models\Alerts\ServerAlertSettings;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\UserNotice;
use Pterodactyl\Notifications\ServerAlertNotification;
use Pterodactyl\Services\Alerts\DiscordWebhook;
use Pterodactyl\Services\Assistant\Search\PublicUrl;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

uses(IntegrationTestCase::class);
uses(DatabaseTransactions::class);

const WEBHOOK = 'https://discord.com/api/webhooks/123456789012345678/SuperSecretToken_abcdefghijklmnopqrstuvwxyz0123456789';

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-20 12:00:00');
    Notification::fake();
    Http::preventStrayRequests();
    $this->discordStatus = 204;
    Http::fake(['discord.com/*' => fn () => Http::response($this->discordStatus === 204 ? null : ['message' => 'no'], $this->discordStatus)]);
    $this->app->instance(PublicUrl::class, new PublicUrl(fn (string $host): array => ['162.159.128.233']));

    $this->server = $this->createServerModel(['name' => 'Survival @everyone']);
    $this->incident = ServerAlertIncident::query()->create([
        'server_id' => $this->server->id,
        'kind' => 'crashed',
        'started_at' => CarbonImmutable::now()->subMinutes(12),
        'alerted' => true,
    ]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function sendAlert(ServerAlertIncident $incident, string $type): void
{
    app()->call([new SendServerAlert($incident->id, $type), 'handle']);
}

function withWebhook(Server $server, string $url = WEBHOOK): void
{
    ServerAlertSettings::query()->create(['server_id' => $server->id, 'discord_webhook' => $url]);
}

test('a crash alert is a panel notice, an email and a Discord message without pings', function (): void {
    withWebhook($this->server);
    sendAlert($this->incident, 'down');

    $owner = $this->server->user;
    $notice = UserNotice::query()->where('user_id', $owner->id)->sole();
    expect($notice->title)->toBe('Survival @everyone crashed')
        ->and($notice->level->value)->toBe('danger')
        ->and($notice->kind)->toBe('server-alert.'.$this->server->id)
        ->and($notice->action_url)->toBe('/server/'.$this->server->uuidShort);

    Notification::assertSentTo($owner, ServerAlertNotification::class, function (ServerAlertNotification $notification) use ($owner): bool {
        $mail = $notification->toMail();

        return $mail->subject === 'Survival @everyone crashed'
            && $mail->actionUrl === url('/server/'.$this->server->uuidShort)
            && ! str_contains(implode(' ', $mail->introLines), (string) $this->server->node->fqdn)
            && $notification->username === $owner->username;
    });

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === WEBHOOK
        && $request['allowed_mentions'] === ['parse' => []]
        && $request['embeds'][0]['title'] === 'Survival @everyone crashed'
        && $request['embeds'][0]['url'] === url('/server/'.$this->server->uuidShort));
});

test('"back online" replaces the unread crash notice', function (): void {
    sendAlert($this->incident, 'down');
    $this->incident->forceFill(['resolved_at' => CarbonImmutable::now()])->save();
    sendAlert($this->incident, 'up');

    $notice = UserNotice::query()->where('user_id', $this->server->owner_id)->sole();
    expect($notice->title)->toBe('Survival @everyone is back online')
        ->and($notice->body)->toContain('about 12 minutes of downtime')
        ->and($notice->level->value)->toBe('success');
    Notification::assertSentToTimes($this->server->user, ServerAlertNotification::class, 2);
});

test('no email for an owner who turned alert emails off', function (): void {
    $this->server->user->forceFill(['server_alert_emails' => false])->save();
    sendAlert($this->incident, 'down');

    Notification::assertNothingSent();
    expect(UserNotice::query()->where('user_id', $this->server->owner_id)->count())->toBe(1);
});

test('nothing is sent once the feature is off', function (): void {
    withWebhook($this->server);
    Features::instance()->store(['crash-alerts' => false]);
    sendAlert($this->incident, 'down');

    Notification::assertNothingSent();
    Http::assertNothingSent();
    expect(UserNotice::query()->count())->toBe(0);
});

test('a Discord failure is reported without the webhook token, and the other channels still go out', function (): void {
    Exceptions::fake();
    $this->discordStatus = 500;
    withWebhook($this->server);
    sendAlert($this->incident, 'down');

    Exceptions::assertReported(fn (DiscordWebhookException $exception): bool => ! str_contains($exception->getMessage(), 'SuperSecretToken') && str_contains($exception->getMessage(), 'HTTP 500'));
    Notification::assertSentTo($this->server->user, ServerAlertNotification::class);
    expect(UserNotice::query()->count())->toBe(1);
});

test('a deleted webhook is not reported as a panel error', function (): void {
    Exceptions::fake();
    $this->discordStatus = 404;
    withWebhook($this->server);
    sendAlert($this->incident, 'down');

    Exceptions::assertNothingReported();
});

test('a server sends at most so many Discord messages an hour', function (): void {
    withWebhook($this->server);
    for ($i = 0; $i < SendServerAlert::DISCORD_PER_HOUR + 3; $i++) {
        sendAlert($this->incident, 'down');
    }

    Http::assertSentCount(SendServerAlert::DISCORD_PER_HOUR);
});

test('Discord is never called when its name resolves into a private network', function (): void {
    $this->app->instance(PublicUrl::class, new PublicUrl(fn (string $host): array => ['10.0.0.5']));
    withWebhook($this->server);
    sendAlert($this->incident, 'down');

    Http::assertNothingSent();
    expect(UserNotice::query()->count())->toBe(1);
});

test('only Discord webhook URLs are accepted', function (string $url, bool $valid): void {
    expect(DiscordWebhook::valid($url))->toBe($valid);
})->with([
    'discord.com' => [WEBHOOK, true],
    'discordapp.com' => ['https://discordapp.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz', true],
    'canary with version' => ['https://canary.discord.com/api/v10/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz', true],
    'http' => ['http://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz', false],
    'other host' => ['https://discord.com.evil.example/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz', false],
    'look-alike host' => ['https://evildiscord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz', false],
    'user info' => ['https://discord.com@169.254.169.254/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz', false],
    'port' => ['https://discord.com:8443/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz', false],
    'query' => [WEBHOOK.'?wait=true', false],
    'other path' => ['https://discord.com/api/users/@me', false],
    'traversal' => ['https://discord.com/api/webhooks/123456789012345678/../../users/@me', false],
    'ip address' => ['https://162.159.128.233/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz', false],
    'whitespace' => ['https://discord.com/api/webhooks/123456789012345678/abc defghijklmnopqrstuvwxyz', false],
]);

test('the hint shows the host and the end of the ID, never the token', function (): void {
    expect(DiscordWebhook::hint(WEBHOOK))->toBe('discord.com, webhook ...5678');
});
