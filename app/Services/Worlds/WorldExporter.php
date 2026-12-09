<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Worlds;

use Carbon\CarbonImmutable;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Worlds\WorldTransferException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Games\GameDetector;

/**
 * Packs a world into a .zip in the server's `.monoforge-worlds` folder, ready for a signed
 * download link. A running Minecraft server is asked to save first (`save-all flush`), so the
 * archive holds what the players see. Wings writes the archive beside the world (wings-rs as a
 * .zip with the name the panel picks; Pterodactyl Wings as a .tar.gz it names itself), then
 * the panel moves it into the work folder.
 */
final readonly class WorldExporter
{
    /** How long a running Minecraft server gets to write the world after `save-all flush`. */
    private const int SAVE_SECONDS = 3;

    public function __construct(private WorldLocator $locator, private WorldWorkspace $workspace) {}

    /** A world name as a safe file name. */
    public static function fileName(string $world): string
    {
        $name = Str::of($world)->ascii()->replaceMatches('/[^A-Za-z0-9_.-]+/', '-')->trim('-.')->limit(48, '')->toString();

        return $name === '' ? 'world' : $name;
    }

    /**
     * @return string the archive, relative to the server root
     *
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    public function export(Server $server, string $world): string
    {
        $game = WorldLocator::game($server);
        $found = $this->locator->find($server, $world) ?? throw new WorldTransferException("There is no world called {$world} on this server.", 404);

        $this->workspace->sweep($server);
        $this->workspace->ensure($server);

        if ($game === GameDetector::MINECRAFT) {
            $this->save($server);
        }

        $root = $game === GameDetector::MINECRAFT ? '' : ($this->locator->terrariaFolder($server) ?? throw new WorldTransferException('This server has no worlds folder.', 404));
        $base = self::fileName($world).'-'.CarbonImmutable::now()->format('Y-m-d-His');

        $archive = Daemon::server($server)->files()->compressFiles('/'.$root, $found['files'], ['format' => 'zip', 'name' => $base.'.zip']);

        $made = basename(str_replace('\\', '/', (string) ($archive['name'] ?? $base.'.zip')));
        $extension = str_ends_with(mb_strtolower($made), '.zip') ? '.zip' : (str_ends_with(mb_strtolower($made), '.tar.gz') ? '.tar.gz' : '.'.pathinfo($made, PATHINFO_EXTENSION));
        $target = WorldLocator::WORK_FOLDER.'/'.$base.$extension;

        Daemon::server($server)->files()->renameFiles('/', [['from' => mb_ltrim($root.'/'.$made, '/'), 'to' => $target]]);

        return $target;
    }

    /** Asks a running Minecraft server to write its world to disk; an offline one has nothing to save. */
    private function save(Server $server): void
    {
        try {
            if ((Daemon::server($server)->details()['state'] ?? 'offline') !== 'running') {
                return;
            }

            Daemon::server($server)->commands('save-all flush');
        } catch (DaemonConnectionException) {
            return;
        }

        Sleep::for(self::SAVE_SECONDS)->seconds();
    }
}
