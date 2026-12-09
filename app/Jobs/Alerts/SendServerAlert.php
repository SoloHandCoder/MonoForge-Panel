<?php

declare(strict_types=1);

namespace Pterodactyl\Jobs\Alerts;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Exceptions\Alerts\DiscordWebhookException;
use Pterodactyl\Models\Alerts\ServerAlertIncident;
use Pterodactyl\Models\Alerts\ServerAlertSettings;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Notifications\ServerAlertNotification;
use Pterodactyl\Services\Alerts\AlertMessage;
use Pterodactyl\Services\Alerts\DiscordWebhook;
use Pterodactyl\Services\Alerts\ServerAlerts;
use Pterodactyl\Services\Notices\NoticeService;
use RuntimeException;
use Throwable;

/**
 * Tells a server's owner about a crash or downtime incident ("down"), or that the server is
 * back online ("up"): a panel notice, an email unless they turned alert emails off, and a
 * Discord message when the server has a webhook. Nothing is sent once the feature is off.
 * Each channel fails on its own, without failing the others.
 */
class SendServerAlert implements ShouldQueue
{
    use Queueable;

    /** Discord messages a server may send an hour, test messages aside. */
    public const int DISCORD_PER_HOUR = 10;

    public int $tries = 1;

    public function __construct(public readonly int $incidentId, public readonly string $type)
    {
        $this->afterCommit();
    }

    public static function noticeKind(Server $server): string
    {
        return 'server-alert.'.$server->id;
    }

    public function handle(NoticeService $notices, DiscordWebhook $discord): void
    {
        if (! ServerAlerts::enabled()) {
            return;
        }

        $incident = ServerAlertIncident::query()->with('server.user')->find($this->incidentId);
        $server = $incident?->server;
        $owner = $server?->user;
        if (! $incident instanceof ServerAlertIncident || ! $server instanceof Server || ! $owner instanceof User) {
            return;
        }

        $message = $this->type === AlertMessage::UP ? AlertMessage::up($incident, $server) : AlertMessage::down($incident, $server);

        // The "back online" notice replaces the unread crash notice of the same server.
        $this->safely(fn (): mixed => $notices->notify($owner, $message->level, $message->title, $message->body, self::noticeKind($server), 'Open server', $message->path));

        if ($owner->server_alert_emails) {
            $this->safely(fn () => $owner->notifyNow(new ServerAlertNotification($message, $owner->username)));
        }

        $webhook = ServerAlertSettings::query()->find($server->id)?->discord_webhook;
        if (is_string($webhook) && $webhook !== '') {
            $this->safely(function () use ($discord, $webhook, $message, $server): void {
                $sent = RateLimiter::attempt('server-alerts:discord:'.$server->id, self::DISCORD_PER_HOUR, fn () => $discord->send($webhook, $message->discord()), 3600);
                if ($sent === false) {
                    throw new RuntimeException("Server #{$server->id} sent too many Discord alerts this hour; this one was skipped.");
                }
            });
        }
    }

    /**
     * @param  callable(): mixed  $send
     */
    private function safely(callable $send): void
    {
        try {
            $send();
        } catch (DiscordWebhookException $exception) {
            // Its message never names the webhook URL; a deleted webhook is the owner's to fix.
            report_unless($exception->rejected, $exception);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
