<?php

declare(strict_types=1);

namespace Pterodactyl\Services\ServerPages;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Exceptions\ServerPages\ServerOfTheWeekException;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Share\ServerOfTheWeekPick;
use Pterodactyl\Models\Share\ServerPage;
use Pterodactyl\Models\Share\ServerPageVoteDay;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Notices\NoticeService;
use Pterodactyl\Support\LockedCache;
use Throwable;

/**
 * The server of the week: a featured slot at the top of the server discovery page and the
 * homepage. Each week (from Monday 00:00 in the panel's timezone) it is picked automatically from
 * the listed pages with the most votes in the 7 days before, ties going to the most players
 * online, or an administrator picks one. Only a page the discovery page lists can be picked or
 * shown: one that is unpublished, unlisted, hidden or whose server is suspended later simply stops
 * showing. The owner of a picked server gets a notice. Every pick is kept as the history.
 *
 * A week is decided once it has a pick, even one an administrator cleared since, so a cleared
 * week is not filled again automatically. A week whose past 7 days had no votes has no pick.
 *
 * @phpstan-import-type DiscoveryEntry from ServerDiscovery
 *
 * @phpstan-type FeaturedServer array{
 *     server: DiscoveryEntry|null,
 *     week_start: string,
 *     source: 'auto'|'admin'|null,
 * }
 */
final readonly class ServerOfTheWeek
{
    public const string FEATURE = 'server-of-the-week';

    /** The public payload is read on every homepage visit: cached for a minute. */
    public const int CACHE_SECONDS = 60;

    /** The picks the admin history lists. */
    public const int HISTORY_LIMIT = 26;

    private const string LOCK = 'monoforge:server-of-the-week:pick';

    public function __construct(
        private CacheRepository $cache,
        private ServerDiscovery $discovery,
        private NoticeService $notices,
    ) {}

    /** Monday 00:00 of the week of the given moment (now by default), in the panel's timezone. */
    public static function weekStart(?CarbonImmutable $at = null): CarbonImmutable
    {
        return ($at ?? CarbonImmutable::now())->startOfWeek(CarbonInterface::MONDAY);
    }

    /**
     * What the featured slot shows now, cached for a minute.
     *
     * @return FeaturedServer
     */
    public function featured(): array
    {
        $week = self::weekStart();

        return LockedCache::remember($this->cache, $this->cacheKey($week), self::CACHE_SECONDS, function () use ($week): array {
            $pick = $this->current($week);
            $entry = $pick?->server_page_id === null ? null : $this->discovery->listedEntry($pick->server_page_id);
            $source = null;
            if ($pick instanceof ServerOfTheWeekPick && $entry !== null) {
                $source = $pick->source === ServerOfTheWeekPick::SOURCE_ADMIN ? 'admin' : 'auto';
            }

            return [
                'server' => $entry,
                'week_start' => $week->toDateString(),
                'source' => $source,
            ];
        });
    }

    /** This week's pick that is still standing (not cleared or replaced), if any. */
    public function current(?CarbonImmutable $week = null): ?ServerOfTheWeekPick
    {
        return ServerOfTheWeekPick::query()
            ->where('week_start', ($week ?? self::weekStart())->toDateString())
            ->whereNull('ended_at')
            ->latest('id')
            ->first();
    }

    /**
     * The latest picks, newest first, with the administrators who made them.
     *
     * @return Collection<int, ServerOfTheWeekPick>
     */
    public function history(int $limit = self::HISTORY_LIMIT): Collection
    {
        return ServerOfTheWeekPick::query()->with(['picker', 'page'])->latest('week_start')->latest('id')->limit($limit)->get()->toBase();
    }

    /**
     * Picks this week's server from the votes of the past 7 days, when the week has no pick yet.
     * Returns the new pick, or null when the week was already decided or nobody voted.
     */
    public function pickAutomatically(): ?ServerOfTheWeekPick
    {
        if (! Features::on(self::FEATURE)) {
            return null;
        }

        $week = self::weekStart();

        $pick = $this->exclusively(function () use ($week): ?ServerOfTheWeekPick {
            if (ServerOfTheWeekPick::query()->where('week_start', $week->toDateString())->exists()) {
                return null;
            }

            $winner = $this->winner($week);
            if ($winner === null) {
                return null;
            }

            [$page, $votes] = $winner;

            return $this->record($page, $week, ServerOfTheWeekPick::SOURCE_AUTO, $votes, null);
        });

        if ($pick instanceof ServerOfTheWeekPick) {
            $this->notifyOwner($pick);
        }

        return $pick;
    }

    /**
     * An administrator makes this server the server of the week until next Monday, replacing the
     * current pick. Its public page must be listed on the discovery page.
     *
     * @throws ServerOfTheWeekException
     */
    public function pick(Server $server, User $admin): ServerOfTheWeekPick
    {
        $week = self::weekStart();

        $pick = $this->exclusively(function () use ($server, $admin, $week): ServerOfTheWeekPick {
            $page = $this->discovery->listed()->where('server_pages.server_id', $server->id)->with('server.user')->first();
            if (! $page instanceof ServerPage) {
                throw ServerOfTheWeekException::notListed();
            }

            return DB::transaction(function () use ($page, $admin, $week): ServerOfTheWeekPick {
                $this->endCurrent($week);

                return $this->record($page, $week, ServerOfTheWeekPick::SOURCE_ADMIN, null, $admin);
            });
        });

        $this->notifyOwner($pick);

        return $pick;
    }

    /** An administrator empties the slot until next Monday. Returns the pick that was cleared. */
    public function clear(): ?ServerOfTheWeekPick
    {
        $week = self::weekStart();

        return $this->exclusively(function () use ($week): ?ServerOfTheWeekPick {
            $current = $this->current($week);
            $this->endCurrent($week);

            return $current;
        });
    }

    /**
     * The listed page with the most votes in the 7 days before the week (ties: most players online
     * by a fresh status, then the oldest page), and its votes; null when no listed page had a vote.
     *
     * @return array{0: ServerPage, 1: int}|null
     */
    private function winner(CarbonImmutable $week): ?array
    {
        $tally = ServerPageVoteDay::query()
            ->select('server_page_id')
            ->selectRaw('SUM(votes) AS week_votes')
            ->whereBetween('day', [$week->subDays(7)->toDateString(), $week->subDay()->toDateString()])
            ->groupBy('server_page_id');

        $page = $this->discovery->listed()
            ->joinSub($tally, 'tally', 'tally.server_page_id', '=', 'server_pages.id')
            ->addSelect('tally.week_votes')
            ->where('tally.week_votes', '>', 0)
            ->orderByDesc('tally.week_votes')
            ->orderByRaw(
                'CASE WHEN server_pages.status_checked_at >= ? THEN COALESCE(server_pages.last_players_online, 0) ELSE 0 END DESC',
                [CarbonImmutable::now()->subSeconds(ServerDiscovery::STALE_SECONDS)->toDateTimeString()],
            )
            ->orderBy('server_pages.id')
            ->with('server.user')
            ->first();

        if (! $page instanceof ServerPage) {
            return null;
        }

        $votes = $page->getAttribute('week_votes');

        return [$page, is_numeric($votes) ? (int) $votes : 0];
    }

    private function record(ServerPage $page, CarbonImmutable $week, string $source, ?int $votes, ?User $admin): ServerOfTheWeekPick
    {
        $pick = ServerOfTheWeekPick::query()->create([
            'server_page_id' => $page->id,
            'server_id' => $page->server_id,
            'name' => ServerPageText::line($page->server->name ?? $page->slug, ServerPageText::NAME_MAX),
            'slug' => $page->slug,
            'week_start' => $week->toDateString(),
            'source' => $source,
            'votes' => $votes,
            'picked_by' => $admin?->id,
        ]);
        $pick->setRelation('page', $page);
        $this->forget($week);

        return $pick;
    }

    private function endCurrent(CarbonImmutable $week): void
    {
        ServerOfTheWeekPick::query()
            ->where('week_start', $week->toDateString())
            ->whereNull('ended_at')
            ->update(['ended_at' => CarbonImmutable::now()]);
        $this->forget($week);
    }

    /** The owner of the picked server hears of it; a failed notice never undoes the pick. */
    private function notifyOwner(ServerOfTheWeekPick $pick): void
    {
        $owner = $pick->page?->server?->user;
        if (! $owner instanceof User) {
            return;
        }

        try {
            $this->notices->notify(
                $owner,
                'success',
                'Server of the week',
                "{$pick->name} is the server of the week! It is featured at the top of the server discovery page and the homepage until Monday.",
                'server-of-the-week',
                'Discover servers',
                '/servers',
            );
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    private function forget(CarbonImmutable $week): void
    {
        $this->cache->forget($this->cacheKey($week));
    }

    private function cacheKey(CarbonImmutable $week): string
    {
        return 'monoforge:public:server-of-the-week:'.$week->toDateString();
    }

    /**
     * Runs one pick, clear or automatic pick at a time, so two never leave two standing picks.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function exclusively(Closure $callback): mixed
    {
        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $callback();
        }

        return $store->lock(self::LOCK, 30)->block(10, $callback);
    }
}
