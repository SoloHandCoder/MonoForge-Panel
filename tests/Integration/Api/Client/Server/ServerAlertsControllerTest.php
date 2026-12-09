<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Client\Server\ServerAlertsControllerTest;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Alerts\ServerAlertSettings;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Assistant\Search\PublicUrl;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

uses(ClientApiIntegrationTestCase::class);

const TOKEN = 'SuperSecretToken_abcdefghijklmnopqrstuvwxyz0123456789';
const HOOK = 'https://discord.com/api/webhooks/123456789012345678/'.TOKEN;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->discordStatus = 204;
    Http::fake(['discord.com/*' => fn () => Http::response($this->discordStatus === 204 ? null : ['message' => 'no'], $this->discordStatus)]);
    $this->app->instance(PublicUrl::class, new PublicUrl(fn (string $host): array => ['162.159.128.233']));
});

test('the owner sets the Discord webhook; it is stored encrypted and never returned', function (): void {
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/alerts")
        ->assertOk()
        ->assertExactJson(['object' => 'server_alerts', 'attributes' => ['discord_webhook_set' => false, 'discord_webhook_hint' => null, 'email' => true]]);

    $response = $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/alerts", ['discord_webhook' => ' '.HOOK.' '])
        ->assertOk()
        ->assertJsonPath('attributes.discord_webhook_set', true)
        ->assertJsonPath('attributes.discord_webhook_hint', 'discord.com, webhook ...5678');
    expect($response->getContent())->not->toContain(TOKEN);

    $settings = ServerAlertSettings::query()->findOrFail($server->id);
    expect($settings->discord_webhook)->toBe(HOOK)
        ->and($settings->getRawOriginal('discord_webhook'))->not->toContain(TOKEN)
        ->and($settings->toArray())->not->toHaveKey('discord_webhook');

    $this->assertActivityFor('server:alerts.discord-set', $user, $server);
    expect(ActivityLog::query()->get()->toJson())->not->toContain(TOKEN);

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/alerts")
        ->assertOk()
        ->assertJsonPath('attributes.discord_webhook_set', true);

    $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/alerts", ['discord_webhook' => null])
        ->assertOk()
        ->assertJsonPath('attributes.discord_webhook_set', false);
    expect(ServerAlertSettings::query()->findOrFail($server->id)->discord_webhook)->toBeNull();
    $this->assertActivityFor('server:alerts.discord-removed', $user, $server);
});

test('a URL that is not a Discord webhook is refused', function (string $url): void {
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/alerts", ['discord_webhook' => $url])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.meta.source_field', 'discord_webhook');
    expect(ServerAlertSettings::query()->count())->toBe(0);
})->with([
    'http' => 'http://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz',
    'other host' => 'https://example.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz',
    'private address' => 'https://127.0.0.1/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz',
    'metadata' => 'http://169.254.169.254/latest/meta-data/',
    'not a url' => 'discord',
]);

test('subusers cannot see or change where the alerts go, whatever their permissions', function (): void {
    [$user, $server] = $this->generateTestAccount([Permissions::WebsocketConnect->value, Permissions::SettingsRename->value]);

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/alerts")->assertForbidden();
    $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/alerts", ['discord_webhook' => HOOK])->assertForbidden();
    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test")->assertForbidden();
    Http::assertNothingSent();
});

test('the test button posts to the given or the saved webhook', function (): void {
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test")
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', 'Set a Discord webhook URL first.');

    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test", ['discord_webhook' => HOOK])->assertNoContent();
    Http::assertSent(fn (Request $request): bool => $request->url() === HOOK && str_starts_with($request['embeds'][0]['title'], 'Test alert for '));
    $this->assertActivityFor('server:alerts.discord-test', $user, $server);
    // Trying a URL does not save it.
    expect(ServerAlertSettings::query()->count())->toBe(0);

    ServerAlertSettings::query()->create(['server_id' => $server->id, 'discord_webhook' => HOOK]);
    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test")->assertNoContent();
    Http::assertSentCount(2);
});

test('the test button says why Discord refused, without the token, and is rate limited', function (): void {
    [$user, $server] = $this->generateTestAccount();
    ServerAlertSettings::query()->create(['server_id' => $server->id, 'discord_webhook' => HOOK]);

    $this->discordStatus = 404;
    $response = $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test")
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'UnprocessableEntityHttpException');
    expect($response->getContent())->toContain('webhook may have been deleted')->not->toContain(TOKEN);

    $this->discordStatus = 502;
    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test")->assertStatus(503);

    $this->discordStatus = 204;
    // Five tests per server every ten minutes.
    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test")->assertNoContent();
    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test")->assertNoContent();
    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test")->assertNoContent();
    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test")->assertTooManyRequests();
});

test('the owner turns alert emails off and on for all their servers', function (): void {
    [$user, $server] = $this->generateTestAccount();

    $this->actingAs($user)->getJson('/api/client/account/alerts')
        ->assertOk()
        ->assertExactJson(['object' => 'alert_settings', 'attributes' => ['email' => true]]);

    $this->actingAs($user)->putJson('/api/client/account/alerts', ['email' => false])
        ->assertOk()
        ->assertJsonPath('attributes.email', false);
    expect($user->fresh()->server_alert_emails)->toBeFalse();
    $this->assertActivityFor('user:account.alert-emails', $user, $user);

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/alerts")->assertJsonPath('attributes.email', false);
    $this->actingAs($user)->putJson('/api/client/account/alerts', ['email' => 'maybe'])->assertUnprocessable();
    // Not part of the account resource.
    $this->actingAs($user)->getJson('/api/client/account')->assertJsonMissingPath('attributes.server_alert_emails');
});

test('every alert endpoint answers 404 while the feature is off, the data is kept', function (): void {
    [$user, $server] = $this->generateTestAccount();
    ServerAlertSettings::query()->create(['server_id' => $server->id, 'discord_webhook' => HOOK]);
    Features::instance()->store(['crash-alerts' => false]);

    $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/alerts")->assertNotFound()->assertJsonPath('errors.0.code', 'FeatureDisabledException');
    $this->actingAs($user)->putJson("/api/client/servers/{$server->uuid}/alerts", ['discord_webhook' => null])->assertNotFound();
    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/alerts/test")->assertNotFound();
    $this->actingAs($user)->getJson('/api/client/account/alerts')->assertNotFound();
    $this->actingAs($user)->putJson('/api/client/account/alerts', ['email' => false])->assertNotFound();

    expect(ServerAlertSettings::query()->findOrFail($server->id)->discord_webhook)->toBe(HOOK);
    Http::assertNothingSent();
});

test('a root administrator may manage the alerts of any server', function (): void {
    [, $server] = $this->generateTestAccount();
    $admin = User::factory()->create(['root_admin' => true]);

    $this->actingAs($admin)->getJson("/api/client/servers/{$server->uuid}/alerts")->assertOk();
});
