<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Jobs\Alerts\SendServerAlert;
use Pterodactyl\Models\Alerts\ServerAlertIncident;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerCrash;
use Pterodactyl\Services\Features\Features;

/**
 * Crash and downtime alerts (the `crash-alerts` feature). The crash detector reports a server
 * that crashed, failed to start or went offline unexpectedly ({@see down()}), and servers that
 * run again ({@see up()}). Each stretch of downtime is one incident: the owner is alerted when it
 * opens (a panel notice, an email unless they turned those off, and their server's Discord
 * webhook if set) and told "back online" once the server has run steadily for STABLE_SECONDS.
 * More crashes while an incident is open send nothing, and a server that already had
 * MAX_ALERTS alerts within ALERT_WINDOW_HOURS gets no more until that quiets down.
 *
 * Sending happens in a queued job, so the minute-by-minute detector only writes a row.
 */
class ServerAlerts
{
    public const string FEATURE = 'crash-alerts';

    /** A server counts as back online once it has been up this long. */
    public const int STABLE_SECONDS = 300;

    /** Alerts a server may cause within ALERT_WINDOW_HOURS. */
    public const int MAX_ALERTS = 4;

    public const int ALERT_WINDOW_HOURS = 6;

    /** "Back online" is not sent for an incident older than this (the owner long knew). */
    public const int FOLLOW_UP_HOURS = 24;

    public static function enabled(): bool
    {
        return Features::on(self::FEATURE);
    }

    /**
     * The server went down without anyone stopping it. Opens an incident and alerts the owner,
     * unless an incident is already open (null then).
     */
    public function down(Server $server, string $kind, ?ServerCrash $crash = null): ?ServerAlertIncident
    {
        if (! self::enabled()) {
            return null;
        }

        $incident = DB::transaction(function () use ($server, $kind, $crash): ?ServerAlertIncident {
            // One incident at a time per server, even when the console and the detector report
            // the same crash at once.
            Server::query()->whereKey($server->id)->toBase()->lockForUpdate()->value('id');

            $open = ServerAlertIncident::query()->where('server_id', $server->id)->whereNull('resolved_at')->first();
            if ($open instanceof ServerAlertIncident) {
                if ($crash instanceof ServerCrash && $open->server_crash_id === null) {
                    $open->forceFill(['server_crash_id' => $crash->id])->save();
                }

                return null;
            }

            $recent = ServerAlertIncident::query()
                ->where('server_id', $server->id)
                ->where('alerted', true)
                ->where('started_at', '>=', CarbonImmutable::now()->subHours(self::ALERT_WINDOW_HOURS))
                ->count();

            return ServerAlertIncident::query()->create([
                'server_id' => $server->id,
                'kind' => $kind,
                'server_crash_id' => $crash?->id,
                'started_at' => CarbonImmutable::now(),
                'alerted' => $recent < self::MAX_ALERTS,
            ]);
        });

        if ($incident instanceof ServerAlertIncident && $incident->alerted) {
            dispatch(new SendServerAlert($incident->id, AlertMessage::DOWN));
        }

        return $incident;
    }

    /**
     * The IDs of servers with an open incident (one small query; the detector asks once a run).
     *
     * @return array<int, true>
     */
    public function openServerIds(): array
    {
        if (! self::enabled()) {
            return [];
        }

        $open = [];
        foreach (ServerAlertIncident::query()->whereNull('resolved_at')->get(['id', 'server_id']) as $incident) {
            $open[$incident->server_id] = true;
        }

        return $open;
    }

    /**
     * The server has run steadily again: resolves its open incident and, when the owner was
     * alerted about it lately, says it is back online.
     */
    public function up(Server $server): ?ServerAlertIncident
    {
        $incident = ServerAlertIncident::query()->where('server_id', $server->id)->whereNull('resolved_at')->first();
        if (! $incident instanceof ServerAlertIncident) {
            return null;
        }

        $now = CarbonImmutable::now();
        // Only the run that resolves it sends the follow-up.
        $resolved = ServerAlertIncident::query()->whereKey($incident->id)->whereNull('resolved_at')->update(['resolved_at' => $now, 'updated_at' => $now]);
        if ($resolved === 0) {
            return null;
        }

        $incident->forceFill(['resolved_at' => $now])->syncOriginal();

        if ($incident->alerted && $incident->started_at->gte($now->subHours(self::FOLLOW_UP_HOURS)) && self::enabled()) {
            dispatch(new SendServerAlert($incident->id, AlertMessage::UP));
        }

        return $incident;
    }
}
