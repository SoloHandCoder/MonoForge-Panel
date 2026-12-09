<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Integration\Http\Controllers\Base\ServerOfTheWeekTest;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Share\ServerOfTheWeekPick;
use Pterodactyl\Models\Share\ServerPage;
use Pterodactyl\Models\Share\ServerPageVoteDay;
use Pterodactyl\Models\UserNotice;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\ServerPages\ServerOfTheWeek;
use Pterodactyl\Services\ServerPages\ServerPageVisitor;
use Pterodactyl\Tests\Integration\Http\HttpTestCase;

use function pterodactylTestCase;

uses(HttpTestCase::class);

beforeEach(function (): void {
    Cache::flush();
    // A Wednesday: the week began on Monday 2026-12-07, the votes counted are 2026-11-30 to 2026-12-06.
    CarbonImmutable::setTestNow('2026-12-09 12:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/**
 * A listed page with a fresh status.
 *
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $server
 */
function weeklyPage(string $slug, array $attributes = [], array $server = []): ServerPage
{
    $model = pterodactylTestCase()->createServerModel(['name' => ucfirst($slug).' Server', 'status' => null, ...$server]);

    return ServerPage::query()->forceCreate([
        'server_id' => $model->id,
        'slug' => $slug,
        'published' => true,
        'last_status' => 'online',
        'last_players_online' => 1,
        'last_players_max' => 20,
        'status_checked_at' => CarbonImmutable::now()->subMinute(),
        ...$attributes,
    ])->setRelation('server', $model);
}

/** Records a day's votes for a page. */
function votesOn(ServerPage $page, string $day, int $votes): void
{
    ServerPageVoteDay::query()->create(['server_page_id' => $page->id, 'day' => $day, 'votes' => $votes]);
}

function pickNow(): ?ServerOfTheWeekPick
{
    return resolve(ServerOfTheWeek::class)->pickAutomatically();
}

test('a counted vote adds to the page tally of the day, a refused one does not', function (): void {
    $page = weeklyPage('skyblock');
    $this->withHeaders(['Origin' => mb_rtrim(config()->string('app.url'), '/'), 'X-Requested-With' => 'XMLHttpRequest']);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
    $this->withCredentials()->withUnencryptedCookies([ServerPageVisitor::COOKIE => 'none']);

    $this->postJson('/api/public/servers/skyblock/vote', ['vote' => true])->assertOk()->assertJsonPath('counted', true);
    // The same visitor again: not counted.
    $this->postJson('/api/public/servers/skyblock/vote', ['vote' => true])->assertOk()->assertJsonPath('counted', false);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9']);
    $this->withUnencryptedCookies([ServerPageVisitor::COOKIE => 'other']);
    $this->postJson('/api/public/servers/skyblock/vote', ['vote' => true])->assertOk()->assertJsonPath('counted', true);

    $tally = ServerPageVoteDay::query()->where('server_page_id', $page->id)->sole();
    expect($tally->day->toDateString())->toBe('2026-12-09')
        ->and($tally->votes)->toBe(2);
});

test('the page with the most votes of the past 7 days is picked and its owner is told', function (): void {
    $winner = weeklyPage('winner');
    $runnerUp = weeklyPage('runner-up');
    votesOn($winner, '2026-11-30', 3);
    votesOn($winner, '2026-12-06', 4);
    votesOn($runnerUp, '2026-12-05', 6);
    // Outside the window: before it, and this week (counted next Monday).
    votesOn($runnerUp, '2026-11-29', 50);
    votesOn($runnerUp, '2026-12-08', 50);

    $pick = pickNow();

    expect($pick)->toBeInstanceOf(ServerOfTheWeekPick::class)
        ->and($pick?->server_page_id)->toBe($winner->id)
        ->and($pick?->server_id)->toBe($winner->server_id)
        ->and($pick?->name)->toBe('Winner Server')
        ->and($pick?->slug)->toBe('winner')
        ->and($pick?->week_start->toDateString())->toBe('2026-12-07')
        ->and($pick?->source)->toBe(ServerOfTheWeekPick::SOURCE_AUTO)
        ->and($pick?->votes)->toBe(7);

    $notice = UserNotice::query()->where('user_id', $winner->server?->owner_id)->sole();
    expect($notice->title)->toBe('Server of the week')
        ->and($notice->body)->toContain('Winner Server')
        ->and($notice->action_url)->toBe('/servers');
});

test('a tie goes to the most players online, by a fresh status only', function (): void {
    $quiet = weeklyPage('quiet', ['last_players_online' => 2]);
    $busy = weeklyPage('busy', ['last_players_online' => 9]);
    $stale = weeklyPage('stale', ['last_players_online' => 40, 'status_checked_at' => CarbonImmutable::now()->subDay()]);
    foreach ([$quiet, $busy, $stale] as $page) {
        votesOn($page, '2026-12-03', 5);
    }

    expect(pickNow()?->server_page_id)->toBe($busy->id);
});

test('only listed pages of installed servers that are not suspended can be picked', function (): void {
    $listed = weeklyPage('listed');
    votesOn($listed, '2026-12-01', 1);
    foreach ([
        weeklyPage('unpublished', ['published' => false]),
        weeklyPage('opted-out', ['discoverable' => false]),
        weeklyPage('hidden', ['hidden_from_discovery' => true]),
        weeklyPage('suspended', server: ['status' => Server::STATUS_SUSPENDED]),
        weeklyPage('installing', server: ['status' => Server::STATUS_INSTALLING]),
    ] as $page) {
        votesOn($page, '2026-12-01', 100);
    }

    expect(pickNow()?->server_page_id)->toBe($listed->id);
});

test('a week is picked once, a cleared week is not filled again, and a week without votes has no pick', function (): void {
    expect(pickNow())->toBeNull()
        ->and(ServerOfTheWeekPick::query()->count())->toBe(0);

    votesOn(weeklyPage('skyblock'), '2026-12-02', 3);
    expect(pickNow())->not->toBeNull()
        ->and(pickNow())->toBeNull()
        ->and(ServerOfTheWeekPick::query()->count())->toBe(1);

    resolve(ServerOfTheWeek::class)->clear();
    expect(pickNow())->toBeNull()
        ->and(resolve(ServerOfTheWeek::class)->current())->toBeNull();

    // Next Monday the week is new.
    CarbonImmutable::setTestNow('2026-12-14 00:30:00');
    expect(pickNow())->toBeNull();
});

test('the hourly command picks the server of the week and skips while the feature is off', function (): void {
    votesOn(weeklyPage('skyblock'), '2026-12-02', 3);

    Features::instance()->store(['server-of-the-week' => false]);
    Artisan::call('p:monoforge:server-of-the-week');
    expect(ServerOfTheWeekPick::query()->count())->toBe(0);

    Features::instance()->store(['server-of-the-week' => true]);
    Artisan::call('p:monoforge:server-of-the-week');
    expect(ServerOfTheWeekPick::query()->sole()->slug)->toBe('skyblock');
});

test('the public endpoint shows the pick as the discovery page lists it, never an ip address', function (): void {
    $this->getJson('/api/public/server-of-the-week')
        ->assertOk()
        ->assertExactJson(['server' => null, 'week_start' => '2026-12-07', 'source' => null]);

    $page = weeklyPage('skyblock', ['tagline' => 'Islands and events', 'votes' => 12]);
    votesOn($page, '2026-12-02', 3);
    pickNow();

    $response = $this->getJson('/api/public/server-of-the-week')
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=60, public')
        ->assertJsonPath('server.slug', 'skyblock')
        ->assertJsonPath('server.url', '/s/skyblock')
        ->assertJsonPath('server.name', 'Skyblock Server')
        ->assertJsonPath('server.tagline', 'Islands and events')
        ->assertJsonPath('server.votes', 12)
        ->assertJsonPath('server.players', ['online' => 1, 'max' => 20])
        ->assertJsonPath('week_start', '2026-12-07')
        ->assertJsonPath('source', 'auto');

    $server = $page->server;
    expect((string) $response->getContent())->not->toContain($server?->allocation->ip ?? 'none')
        ->not->toContain($server?->node->fqdn ?? 'none');
});

test('a pick whose page stops being listed is no longer shown', function (): void {
    $page = weeklyPage('skyblock');
    votesOn($page, '2026-12-02', 3);
    pickNow();

    $page->forceFill(['hidden_from_discovery' => true])->save();
    Cache::flush();

    $this->getJson('/api/public/server-of-the-week')->assertOk()->assertJsonPath('server', null)->assertJsonPath('source', null);
});

test('the public endpoint answers 404 while the feature or discovery is off', function (): void {
    Features::instance()->store(['server-of-the-week' => false]);
    $this->getJson('/api/public/server-of-the-week')->assertNotFound();

    Features::instance()->store(['server-of-the-week' => true, 'server-discovery' => false]);
    $this->getJson('/api/public/server-of-the-week')->assertNotFound();
});

test('daily tallies older than 30 days are pruned', function (): void {
    $page = weeklyPage('skyblock');
    votesOn($page, '2026-11-01', 3);
    votesOn($page, '2026-12-01', 3);

    Artisan::call('model:prune', ['--model' => [ServerPageVoteDay::class]]);

    expect(ServerPageVoteDay::query()->pluck('day')->map->toDateString()->all())->toBe(['2026-12-01']);
});
