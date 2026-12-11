<?php

declare(strict_types=1);

namespace Pterodactyl\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Console\PruneCommand;
use Illuminate\Database\QueryException;
use Pterodactyl\Console\Commands\Assistant\DetectCrashesCommand;
use Pterodactyl\Console\Commands\Billing\AutoSleepCommand;
use Pterodactyl\Console\Commands\Billing\PayReferralsCommand;
use Pterodactyl\Console\Commands\Billing\ProcessSubscriptionsCommand;
use Pterodactyl\Console\Commands\Billing\PruneAntiAbuseHashesCommand;
use Pterodactyl\Console\Commands\Billing\PruneTebexPayloadsCommand;
use Pterodactyl\Console\Commands\Maintenance\CleanServiceBackupFilesCommand;
use Pterodactyl\Console\Commands\Maintenance\PruneOrphanedBackupsCommand;
use Pterodactyl\Console\Commands\Maintenance\WarnMaintenanceCommand;
use Pterodactyl\Console\Commands\MonoForge\PickServerOfTheWeekCommand;
use Pterodactyl\Console\Commands\MonoForge\RefreshServerDiscoveryCommand;
use Pterodactyl\Console\Commands\MonoForge\RobotsCommand;
use Pterodactyl\Console\Commands\MonoForge\UpdateCommand;
use Pterodactyl\Console\Commands\Schedule\ProcessRunnableCommand;
use Pterodactyl\Console\Commands\Server\CompactUsageCommand;
use Pterodactyl\Console\Commands\Server\SampleUsageCommand;
use Pterodactyl\Console\Commands\Status\CheckStatusCommand;
use Pterodactyl\Console\Commands\Support\PruneSupportAttachmentsCommand;
use Pterodactyl\Console\Commands\Tunnels\PruneOldPlayitSecretsCommand;
use Pterodactyl\Console\Commands\Tunnels\SyncTunnelsCommand;
use Pterodactyl\Contracts\Telemetry\SendsTelemetry;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Alerts\ServerAlertIncident;
use Pterodactyl\Models\Billing\DailyRewardFingerprint;
use Pterodactyl\Models\Billing\TebexCheckout;
use Pterodactyl\Models\FriendRequest;
use Pterodactyl\Models\ServerCrash;
use Pterodactyl\Models\ServerUsageSample;
use Pterodactyl\Models\Setting;
use Pterodactyl\Models\Share\ServerPageSlugHold;
use Pterodactyl\Models\Share\ServerPageVote;
use Pterodactyl\Models\Share\ServerPageVoteDay;
use Pterodactyl\Models\Status\StatusCheck;
use Pterodactyl\Models\Status\StatusDay;
use Pterodactyl\Services\Assistant\CrashDoctor\CrashDetector;
use Pterodactyl\Services\Features\Features;
use Pterodactyl\Services\Maintenance\MaintenanceWarnings;
use Ramsey\Uuid\Uuid;

final class Scheduler
{
    public function __invoke(Schedule $schedule): void
    {
        // https://laravel.com/docs/10.x/upgrade#redis-cache-tags
        $schedule->command('cache:prune-stale-tags')->hourly();

        // Execute scheduled commands for servers every minute, as if there was a normal cron running.
        $schedule->command(ProcessRunnableCommand::class)->everyMinute()->withoutOverlapping(60)->onOneServer();
        $schedule->command(CleanServiceBackupFilesCommand::class)->daily()->withoutOverlapping();

        if (config('backups.prune_age')) {
            // Every 30 minutes, run the backup pruning command so that any abandoned backups can be deleted.
            $schedule->command(PruneOrphanedBackupsCommand::class)->everyThirtyMinutes()->withoutOverlapping();
        }

        if (config('activity.prune_days')) {
            $schedule->command(PruneCommand::class, ['--model' => [ActivityLog::class]])->daily()->withoutOverlapping();
        }

        // Shop billing: renewals, suspensions, warnings and deletions after the grace period. Every
        // step is safe to repeat, so a missed or overlapping run only delays it. It runs while the
        // store is switched off too: servers already bought keep renewing.
        $schedule->command(ProcessSubscriptionsCommand::class)->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
        // Pay-as-you-play: one batched Wings read and one player query per running auto-sleep
        // server a minute; idle servers are stopped and sleeping ones that were started noticed.
        // Scheduled work of a panel feature that is switched off skips (`->when(Features::check())`);
        // pruning old data always runs.
        $schedule->command(AutoSleepCommand::class)->everyMinute()->withoutOverlapping(5)->onOneServer()->when(Features::check('auto-sleep'));

        // Tebex webhook bodies carry the buyer's personal details; keep them 90 days.
        $schedule->command(PruneTebexPayloadsCommand::class)->daily()->withoutOverlapping()->onOneServer();
        // Referral rewards whose hold has passed: one indexed query an hour, usually nothing to pay.
        // While referrals are off the rewards wait, and are paid once they are back on.
        $schedule->command(PayReferralsCommand::class)->hourly()->withoutOverlapping(30)->onOneServer()->when(Features::check('referrals'));
        // The network and linked-account hashes against trial, coupon and referral abuse: 12 months.
        $schedule->command(PruneAntiAbuseHashesCommand::class)->daily()->withoutOverlapping()->onOneServer();
        // Token checkouts no payment was ever linked to, after 30 days (abandoned baskets).
        $schedule->command(PruneCommand::class, ['--model' => [TebexCheckout::class]])->daily()->withoutOverlapping()->onOneServer();

        // Link tunnels made in the playit.gg dashboard, retry failed ones and pick up addresses for pending ones.
        $schedule->command(SyncTunnelsCommand::class)->everyTenMinutes()->withoutOverlapping(30)->onOneServer()->when(Features::check('playit-tunnels'));
        // The old agent key of a node switched to a self-managed agent: 30 days after the switch.
        $schedule->command(PruneOldPlayitSecretsCommand::class)->daily()->withoutOverlapping()->onOneServer();

        // The public status page: one cheap reachability check of the panel and each shown node
        // a minute, and the checks and their daily sums dropped after 90 days.
        $schedule->command(CheckStatusCommand::class)->everyMinute()->withoutOverlapping(5)->onOneServer()->when(Features::check('status-page'));
        $schedule->command(PruneCommand::class, ['--model' => [StatusCheck::class, StatusDay::class]])->daily()->withoutOverlapping()->onOneServer();

        // Planned maintenance: the in-game warnings 30, 10 and 1 minutes before a window starts. The
        // command only starts while a window with warnings is that close (one indexed query here);
        // it claims each warning once and a queued job sends it to the running servers.
        $schedule->command(WarnMaintenanceCommand::class)->everyMinute()->withoutOverlapping(5)->onOneServer()->when(Features::check('maintenance-notices'))->when(MaintenanceWarnings::pending(...));

        // Public server page votes only matter while they block the next one (24 hours).
        // Their daily tallies are kept 30 days for the server of the week.
        $schedule->command(PruneCommand::class, ['--model' => [ServerPageVote::class, ServerPageSlugHold::class, ServerPageVoteDay::class]])->daily()->withoutOverlapping()->onOneServer();
        // The status the server discovery page shows for listed pages nobody opened lately, a few
        // pages a run so the game servers and the host are never asked all at once.
        $schedule->command(RefreshServerDiscoveryCommand::class)->everyFiveMinutes()->withoutOverlapping(10)->onOneServer()->when(Features::check('server-discovery'));
        // The server of the week: picked from last week's votes once the week has begun (hourly, so
        // a Monday the host missed is caught up; a week that has its pick costs one indexed query).
        $schedule->command(PickServerOfTheWeekCommand::class)->hourly()->withoutOverlapping(10)->onOneServer()->when(Features::check('server-of-the-week'));
        // The AI crash doctor and the crash alerts: compare the servers' states each minute (cached
        // Wings readings, one pool per node), record crashes and open or resolve alert incidents
        // (the alerts themselves are sent by a queued job); crashes and incidents go after 30 days.
        $schedule->command(DetectCrashesCommand::class)->everyMinute()->withoutOverlapping(5)->onOneServer()->when(CrashDetector::active(...));
        $schedule->command(PruneCommand::class, ['--model' => [ServerCrash::class, ServerAlertIncident::class]])->daily()->withoutOverlapping()->onOneServer();
        // Usage history: one row per running server a minute from the cached readings the crash
        // doctor just took (one Wings pool per 100 servers when they are stale). Old rows are merged
        // into 5-minute and hourly rows each night and dropped after 30 days, whatever the switch.
        $schedule->command(SampleUsageCommand::class)->everyMinute()->withoutOverlapping(5)->onOneServer()->when(Features::check('usage-history'));
        $schedule->command(CompactUsageCommand::class)->dailyAt('03:40')->withoutOverlapping(60)->onOneServer();
        $schedule->command(PruneCommand::class, ['--model' => [ServerUsageSample::class]])->daily()->withoutOverlapping()->onOneServer();
        // The daily reward network and linked-account hashes only matter on the day of the claim:
        // cleared the night after, whether daily rewards are on or not (they are personal data).
        $schedule->command(PruneCommand::class, ['--model' => [DailyRewardFingerprint::class]])->daily()->withoutOverlapping()->onOneServer();
        // Friend requests nobody answered within 30 days.
        $schedule->command(PruneCommand::class, ['--model' => [FriendRequest::class]])->daily()->withoutOverlapping()->onOneServer();
        // Images on support tickets closed more than 180 days ago (the messages stay).
        $schedule->command(PruneSupportAttachmentsCommand::class)->daily()->withoutOverlapping()->onOneServer();

        // robots.txt names the sitemap by the full panel address, which only the panel knows.
        $schedule->command(RobotsCommand::class)->hourly()->withoutOverlapping()->onOneServer();

        $this->scheduleMonoForgeUpdates($schedule);

        if (config('pterodactyl.telemetry.enabled')) {
            $this->scheduleTelemetry($schedule);
        }
    }

    /**
     * Every minute: recover an update that died part way and pick up updates requested
     * from the admin area. Then check for MonoForge builds daily (notify) or check and
     * install them hourly (auto). These run as the panel user from cron, so updating never
     * needs root.
     */
    private function scheduleMonoForgeUpdates(Schedule $schedule): void
    {
        $schedule->command(UpdateCommand::class, ['--pending'])->everyMinute()->withoutOverlapping(120)->runInBackground();

        $mode = config('monoforge.update.mode');
        if ($mode !== 'notify' && $mode !== 'auto') {
            return;
        }

        if ($mode === 'auto') {
            $schedule->command(UpdateCommand::class)->hourly()->withoutOverlapping(120)->runInBackground();

            return;
        }

        $schedule->command(UpdateCommand::class, ['--check'])->daily()->withoutOverlapping();
    }

    /**
     * Push telemetry daily at a time derived from the install uuid.
     */
    private function scheduleTelemetry(Schedule $schedule): void
    {
        try {
            $uuid = Setting::fetch('app:telemetry:uuid');
        } catch (QueryException) {
            return;
        }

        if ($uuid === null) {
            try {
                $uuid = Uuid::uuid4()->toString();
                Setting::put('app:telemetry:uuid', $uuid);
            } catch (QueryException) {
                return;
            }
        }

        $time = hexdec(str_replace('-', '', mb_substr($uuid, 27))) % 1440;
        $hour = intdiv($time, 60);
        $minute = $time % 60;

        $schedule->call(static function (SendsTelemetry $telemetry): void {
            $telemetry->send();
        })->description('Collect Telemetry')->dailyAt(sprintf('%02d:%02d', $hour, $minute))->withoutOverlapping();
    }
}
