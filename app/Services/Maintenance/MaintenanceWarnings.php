<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Maintenance;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Pterodactyl\Jobs\Maintenance\SendMaintenanceWarnings;
use Pterodactyl\Models\Game;
use Pterodactyl\Models\MaintenanceWindow;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Games\GameResolver;

/**
 * The in-game warnings before a maintenance window: once a minute one indexed query finds the
 * windows with warnings that start within the next WARNING_MINUTES, and each warning that is due
 * (30, 10 and 1 minutes before the start) is claimed with a conditional update, so it goes out
 * once even when two schedulers run, and sent by a queued job. A window planned at short notice
 * only gets the warnings still ahead of it, each saying the real time left.
 */
final class MaintenanceWarnings
{
    /** When the warnings go out, in minutes before the start, latest first. */
    public const array WARNING_MINUTES = [1, 10, 30];

    /** Minecraft's console takes up to 256 characters a command; the rest of the panel follows. */
    public const int MAX_LENGTH = 200;

    /** Whether a window with in-game warnings starts soon enough to warn about (the scheduler's check). */
    public static function pending(): bool
    {
        return self::upcoming(CarbonImmutable::now())->exists();
    }

    /** The whole minutes until the window starts, rounded up. */
    public static function minutesLeft(MaintenanceWindow $window, CarbonImmutable $now): int
    {
        return max(1, (int) ceil($now->diffInSeconds($window->starts_at, true) / 60));
    }

    /** The warning a window this many minutes away is due, or null when it is further than the first. */
    public static function dueWarning(int $minutesLeft): ?int
    {
        foreach (self::WARNING_MINUTES as $minutes) {
            if ($minutesLeft <= $minutes) {
                return $minutes;
            }
        }

        return null;
    }

    /**
     * What the players read: one line, without control characters (a line break would end the
     * console command and start another one), and short enough for any game's console.
     */
    public static function text(MaintenanceWindow $window, int $minutesLeft): string
    {
        $title = mb_trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $window->title));
        $when = $minutesLeft === 1 ? '1 minute' : "{$minutesLeft} minutes";

        return mb_substr("[Maintenance] Starts in {$when}: {$title}", 0, self::MAX_LENGTH);
    }

    /**
     * The console command that shows the text to the players: `say` for Minecraft and for every
     * other game in Admin > Games (Terraria, Source and most dedicated servers broadcast with it);
     * none for an egg no game claims (a bot or a database), whose console is not a game's.
     */
    public static function commandFor(Server $server, string $text): ?string
    {
        return GameResolver::forServer($server) instanceof Game ? "say {$text}" : null;
    }

    /**
     * Claims and queues the warnings that are due.
     *
     * @return int the warnings queued
     */
    public function run(): int
    {
        if (! MaintenanceNotices::enabled()) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $windows = self::upcoming($now)->get();

        $queued = 0;
        foreach ($windows as $window) {
            $left = self::minutesLeft($window, $now);
            $due = self::dueWarning($left);
            if ($due === null || ($window->warned_minutes !== null && $window->warned_minutes <= $due)) {
                continue;
            }

            $claimed = MaintenanceWindow::query()
                ->whereKey($window->id)
                ->where(fn (Builder $query): Builder => $query->whereNull('warned_minutes')->orWhere('warned_minutes', '>', $due))
                ->update(['warned_minutes' => $due]);
            if ($claimed !== 1) {
                continue;
            }

            dispatch(new SendMaintenanceWarnings($window->id, $left));
            $queued++;
        }

        return $queued;
    }

    /**
     * The windows with in-game warnings that start within the first warning.
     *
     * @return Builder<MaintenanceWindow>
     */
    private static function upcoming(CarbonImmutable $now): Builder
    {
        return MaintenanceWindow::query()
            ->where('in_game_warnings', true)
            ->where('starts_at', '>', $now)
            ->where('starts_at', '<=', $now->addMinutes(max(self::WARNING_MINUTES)));
    }
}
