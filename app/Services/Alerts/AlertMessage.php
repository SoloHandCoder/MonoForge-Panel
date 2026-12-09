<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Pterodactyl\Models\Alerts\ServerAlertIncident;
use Pterodactyl\Models\Server;

/**
 * The words of a crash or downtime alert, the same in the panel notice, the email and Discord.
 * It names the server and nothing about where it runs (no addresses or node host names).
 */
final readonly class AlertMessage
{
    public const string DOWN = 'down';

    public const string UP = 'up';

    public const string TEST = 'test';

    /** Discord embed colours. */
    private const int RED = 0xE5484D;

    private const int GREEN = 0x30A46C;

    private const int BLUE = 0x3E63DD;

    public function __construct(
        public string $type,
        public string $level,
        public string $title,
        public string $body,
        public string $serverName,
        public string $path,
        public CarbonImmutable $at,
    ) {}

    public static function down(ServerAlertIncident $incident, Server $server): self
    {
        $name = self::name($server);

        [$title, $body] = match ($incident->kind) {
            ServerAlertIncident::KIND_START_FAILED => [
                "{$name} failed to start",
                "Your server {$name} went offline while it was starting. Open its console to see why.",
            ],
            ServerAlertIncident::KIND_OFFLINE => [
                "{$name} went offline",
                "Your server {$name} went offline unexpectedly, together with other servers on its machine. It usually comes back within minutes; you will hear when it does.",
            ],
            default => [
                "{$name} crashed",
                "Your server {$name} stopped without anyone stopping it. Open its console to see what happened.",
            ],
        };

        return new self(self::DOWN, 'danger', $title, $body, $name, self::path($server), $incident->started_at);
    }

    public static function up(ServerAlertIncident $incident, Server $server): self
    {
        $name = self::name($server);
        $resolved = $incident->resolved_at ?? CarbonImmutable::now();
        $minutes = max(1, (int) round($incident->started_at->diffInSeconds($resolved, true) / 60));
        $downtime = $minutes < 120 ? Str::plural('minute', $minutes, prependCount: true) : Str::plural('hour', intdiv($minutes, 60), prependCount: true);

        return new self(self::UP, 'success', "{$name} is back online", "Your server {$name} is running again after about {$downtime} of downtime.", $name, self::path($server), $resolved);
    }

    public static function test(Server $server): self
    {
        $name = self::name($server);

        return new self(self::TEST, 'info', "Test alert for {$name}", "This is a test. Crash and downtime alerts of {$name} will be posted here.", $name, self::path($server), CarbonImmutable::now());
    }

    /** The server page in the panel, e.g. /server/1a2b3c4d. */
    public static function path(Server $server): string
    {
        return '/server/'.$server->uuidShort;
    }

    /**
     * A Discord webhook message: one embed linking to the server page.
     *
     * @return array<string, mixed>
     */
    public function discord(): array
    {
        return [
            'username' => Str::limit(config()->string('app.name', 'Panel'), 80, ''),
            'embeds' => [[
                'title' => Str::limit($this->title, 256),
                'description' => Str::limit($this->body, 2000),
                'url' => url($this->path),
                'color' => match ($this->type) {
                    self::DOWN => self::RED,
                    self::UP => self::GREEN,
                    default => self::BLUE,
                },
                'timestamp' => $this->at->toIso8601String(),
            ]],
        ];
    }

    private static function name(Server $server): string
    {
        $name = mb_trim((string) preg_replace('/\s+/u', ' ', $server->name));

        return Str::limit($name === '' ? 'Server '.$server->uuidShort : $name, 100);
    }
}
