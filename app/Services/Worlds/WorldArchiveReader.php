<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Worlds;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Enum\JwtScope;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Worlds\WorldTransferException;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Nodes\NodeJwt;

/**
 * Reads the end of an uploaded archive, where a .zip keeps its list of files, so the panel can
 * check the list before Wings extracts anything. Wings refuses its contents endpoint for
 * archives, so the bytes come through a short-lived signed download link (as FileHasher does).
 * wings-rs answers a Range request with just the tail; a Wings that ignores the Range header
 * streams the whole file, of which only the tail is kept in memory.
 */
final readonly class WorldArchiveReader
{
    private const int LINK_MINUTES = 10;

    private const int CHUNK = 1024 * 1024;

    public function __construct(private NodeJwt $jwt) {}

    /**
     * The entries of the archive at $path (relative to the server root).
     *
     * @return list<array{name: string, directory: bool, symlink: bool}>
     *
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    public function entries(Server $server, string $path, int $notLargerThan, int $timeout = 600): array
    {
        [$tail, $size] = $this->tail($server, $path, $notLargerThan, $timeout);

        return WorldArchive::entries($tail, $size);
    }

    /**
     * @return array{string, int} the last WorldArchive::TAIL_BYTES bytes (or fewer) and the full size
     *
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    private function tail(Server $server, string $path, int $notLargerThan, int $timeout): array
    {
        $node = $server->node;
        $file = '/'.mb_ltrim($path, '/');
        $token = $this->jwt->issue(
            $node,
            JwtScope::FileDownload,
            identifiedBy: 'world'.$server->uuid.$file,
            expiresAt: CarbonImmutable::now()->addMinutes(self::LINK_MINUTES),
            claims: ['file_path' => $file, 'server_uuid' => $server->uuid],
        );

        try {
            $response = Http::withOptions(['stream' => true, 'verify' => App::isProduction()])
                ->withHeaders(['Range' => 'bytes=-'.WorldArchive::TAIL_BYTES])
                ->timeout($timeout)
                ->connectTimeout(config()->integer('pterodactyl.guzzle.connect_timeout', 5))
                ->get($node->getConnectionAddress().'/download/file', ['token' => $token->toString()]);
        } catch (ConnectionException $connectionException) {
            throw new DaemonConnectionException($connectionException);
        }

        throw_if($response->status() === 416, WorldTransferException::class, 'The upload is empty or not a .zip file.');

        try {
            $response->throw();
        } catch (RequestException $requestException) {
            throw new DaemonConnectionException($requestException);
        }

        $body = $response->toPsrResponse()->getBody();

        if ($response->status() === 206 && preg_match('#/(\d+)$#', $response->header('Content-Range'), $match) === 1) {
            $size = (int) $match[1];
            throw_if($size > $notLargerThan, WorldTransferException::class, 'The upload is larger than this server allows.');

            $tail = '';
            while (! $body->eof() && mb_strlen($tail, '8bit') <= WorldArchive::TAIL_BYTES) {
                $tail .= $body->read(self::CHUNK);
            }

            $body->close();

            return [$tail, $size];
        }

        $tail = '';
        $size = 0;
        while (! $body->eof()) {
            $chunk = $body->read(self::CHUNK);
            $size += mb_strlen($chunk, '8bit');
            if ($size > $notLargerThan) {
                $body->close();

                throw new WorldTransferException('The upload is larger than this server allows.');
            }

            $tail .= $chunk;
            if (mb_strlen($tail, '8bit') > 2 * WorldArchive::TAIL_BYTES) {
                $tail = mb_substr($tail, -WorldArchive::TAIL_BYTES, null, '8bit');
            }
        }

        $body->close();

        return [mb_substr($tail, -WorldArchive::TAIL_BYTES, null, '8bit'), $size];
    }
}
