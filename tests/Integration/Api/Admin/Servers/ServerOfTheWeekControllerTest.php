<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Api\Admin\Servers\ServerOfTheWeekControllerTest;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Share\ServerOfTheWeekPick;
use Pterodactyl\Models\Share\ServerPage;
use Pterodactyl\Models\Share\ServerPageVoteDay;
use Pterodactyl\Models\UserNotice;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\ServerPages\ServerOfTheWeek;
use Pterodactyl\Tests\Integration\Api\Admin\AdminApiIntegrationTestCase;

uses(AdminApiIntegrationTestCase::class);

beforeEach(function (): void {
    Cache::flush();
    CarbonImmutable::setTestNow('2026-12-09 12:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** @param array<string, mixed> $attributes */
function featuredPage(Server $server, string $slug, array $attributes = []): ServerPage
{
    return ServerPage::query()->forceCreate([
        'server_id' => $server->id,
        'slug' => $slug,
        'published' => true,
        ...$attributes,
    ]);
}

test('an administrator features a server, replacing the automatic pick, and its owner is told', function (): void {
    $voted = $this->createServerModel(['status' => null, 'name' => 'Voted Server']);
    $votedPage = featuredPage($voted, 'voted');
    ServerPageVoteDay::query()->create(['server_page_id' => $votedPage->id, 'day' => '2026-12-03', 'votes' => 4]);
    resolve(ServerOfTheWeek::class)->pickAutomatically();
    UserNotice::query()->delete();

    $server = $this->createServerModel(['status' => null, 'name' => 'Skyblock Island']);
    featuredPage($server, 'skyblock');

    $this->postJson(route('api.admin.servers.page.feature', ['server' => $server->id]))
        ->assertOk()
        ->assertJsonPath('server_id', $server->id)
        ->assertJsonPath('name', 'Skyblock Island')
        ->assertJsonPath('slug', 'skyblock')
        ->assertJsonPath('url', mb_rtrim(config()->string('app.url'), '/').'/s/skyblock')
        ->assertJsonPath('week_start', '2026-12-07')
        ->assertJsonPath('source', 'admin')
        ->assertJsonPath('votes', null)
        ->assertJsonPath('picked_by', $this->getAdminUser()->username)
        ->assertJsonPath('ended_at', null);

    // The automatic pick ended; only the new one stands.
    expect(ServerOfTheWeekPick::query()->whereNull('ended_at')->sole()->slug)->toBe('skyblock')
        ->and(ServerOfTheWeekPick::query()->where('slug', 'voted')->sole()->ended_at)->not->toBeNull()
        ->and(UserNotice::query()->where('user_id', $server->owner_id)->sole()->title)->toBe('Server of the week')
        ->and(ActivityLog::query()->where('event', 'admin:server-of-the-week.pick')->exists())->toBeTrue();

    $this->getJson('/api/public/server-of-the-week')->assertOk()
        ->assertJsonPath('server.slug', 'skyblock')
        ->assertJsonPath('source', 'admin');

    $this->getJson('/api/admin/server-of-the-week')
        ->assertOk()
        ->assertJsonPath('week_start', '2026-12-07')
        ->assertJsonPath('current.slug', 'skyblock')
        ->assertJsonCount(2, 'history')
        ->assertJsonPath('history.0.slug', 'skyblock')
        ->assertJsonPath('history.1.slug', 'voted')
        ->assertJsonPath('history.1.source', 'auto')
        ->assertJsonPath('history.1.votes', 4);
});

test('only a server whose page is listed can be featured', function (): void {
    $server = $this->createServerModel(['status' => null]);

    $this->postJson(route('api.admin.servers.page.feature', ['server' => $server->id]))->assertUnprocessable();

    featuredPage($server, 'skyblock', ['hidden_from_discovery' => true]);
    $this->postJson(route('api.admin.servers.page.feature', ['server' => $server->id]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.detail', fn (string $detail): bool => str_contains($detail, 'listed on the discovery page'));

    expect(ServerOfTheWeekPick::query()->count())->toBe(0);
});

test('an administrator clears the server of the week; the pick stays in the history', function (): void {
    $server = $this->createServerModel(['status' => null, 'name' => 'Skyblock Island']);
    featuredPage($server, 'skyblock');
    $this->postJson(route('api.admin.servers.page.feature', ['server' => $server->id]))->assertOk();

    $this->deleteJson(route('api.admin.server-of-the-week.clear'))->assertNoContent();

    expect(ActivityLog::query()->where('event', 'admin:server-of-the-week.clear')->exists())->toBeTrue();
    $this->getJson('/api/admin/server-of-the-week')
        ->assertOk()
        ->assertJsonPath('current', null)
        ->assertJsonCount(1, 'history')
        ->assertJsonPath('history.0.ended_at', CarbonImmutable::now()->toAtomString());
    $this->getJson('/api/public/server-of-the-week')->assertOk()->assertJsonPath('server', null);

    // Clearing an empty slot is fine and logs nothing more.
    $this->deleteJson(route('api.admin.server-of-the-week.clear'))->assertNoContent();
    expect(ActivityLog::query()->where('event', 'admin:server-of-the-week.clear')->count())->toBe(1);
});

test('while the feature is off a server cannot be featured, but the pick and history stay readable', function (): void {
    $server = $this->createServerModel(['status' => null]);
    featuredPage($server, 'skyblock');
    Features::instance()->store(['server-of-the-week' => false]);

    $this->postJson(route('api.admin.servers.page.feature', ['server' => $server->id]))->assertNotFound();
    $this->getJson('/api/admin/server-of-the-week')->assertOk()->assertJsonPath('current', null);
    $this->deleteJson(route('api.admin.server-of-the-week.clear'))->assertNoContent();
    expect(UserNotice::query()->count())->toBe(0);
});

test('a user who is not an administrator cannot see, feature or clear', function (): void {
    $server = $this->createServerModel(['status' => null]);
    featuredPage($server, 'skyblock');
    $this->actingAsNonAdmin();

    $this->assertAccessDeniedJson($this->getJson('/api/admin/server-of-the-week'));
    $this->assertAccessDeniedJson($this->postJson(route('api.admin.servers.page.feature', ['server' => $server->id])));
    $this->assertAccessDeniedJson($this->deleteJson(route('api.admin.server-of-the-week.clear')));
});
