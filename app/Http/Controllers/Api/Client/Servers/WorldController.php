<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Client\Servers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Knuckles\Scribe\Attributes\BodyParam;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\Subgroup;
use Knuckles\Scribe\Attributes\UrlParam;
use Pterodactyl\Enum\JwtScope;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Worlds\WorldTransferException;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseField;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Pterodactyl\Http\Requests\Api\Client\Servers\Worlds\DownloadWorldRequest;
use Pterodactyl\Http\Requests\Api\Client\Servers\Worlds\ImportWorldRequest;
use Pterodactyl\Http\Requests\Api\Client\Servers\Worlds\ReadWorldsRequest;
use Pterodactyl\Http\Requests\Api\Client\Servers\Worlds\UploadWorldRequest;
use Pterodactyl\Jobs\Worlds\CleanUpWorldFileJob;
use Pterodactyl\Jobs\Worlds\ExportWorldJob;
use Pterodactyl\Jobs\Worlds\ImportWorldJob;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Nodes\NodeJwt;
use Pterodactyl\Services\Worlds\WorldImporter;
use Pterodactyl\Services\Worlds\WorldLocator;
use Pterodactyl\Services\Worlds\WorldTransferProgress;
use Pterodactyl\Services\Worlds\WorldWorkspace;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The Worlds page of a Minecraft or Terraria server: download a world as a .zip, or upload a
 * .zip to replace a world or add one. Both run in the background (ExportWorldJob and
 * ImportWorldJob), one transfer per server at a time; the page polls the transfer.
 *
 * @phpstan-import-type VisibleProgress from WorldTransferProgress
 */
#[Group('Client API', 'Endpoints authenticated as a panel user using a client API token.')]
#[Subgroup('Worlds', 'Download and upload Minecraft and Terraria worlds.')]
class WorldController extends ClientApiController
{
    /** How long an upload link (and the folder it uploads into) stays usable. */
    public const int UPLOAD_MINUTES = 120;

    /** How long a download link is valid once the archive is ready. */
    private const int LINK_MINUTES = 15;

    private const array TRANSFER_SCHEMA = [
        'type' => 'object',
        'required' => ['id', 'type', 'status', 'step', 'message', 'world', 'file_name', 'backup', 'download_url'],
        'properties' => [
            'id' => ['type' => 'string', 'description' => 'The transfer ID to poll.'],
            'type' => ['type' => 'string', 'enum' => ['download', 'upload']],
            'status' => ['type' => 'string', 'enum' => ['queued', 'running', 'completed', 'failed']],
            'step' => ['type' => 'string', 'nullable' => true, 'description' => 'What it is doing: compress, check, backup, stop, swap or done.'],
            'message' => ['type' => 'string', 'nullable' => true, 'description' => 'Why it failed, or what an upload did.'],
            'world' => ['type' => 'string', 'description' => 'The world downloaded, replaced or added.'],
            'file_name' => ['type' => 'string', 'nullable' => true, 'description' => 'The archive name of a download, once ready.'],
            'backup' => ['type' => 'string', 'nullable' => true, 'enum' => ['created', 'skipped', null], 'description' => 'Whether an upload backed the server up first.'],
            'download_url' => ['type' => 'string', 'nullable' => true, 'description' => 'A short-lived signed link to the archive of a finished download.'],
        ],
    ];

    private const array TRANSFER_EXAMPLE = [
        'object' => 'world_transfer',
        'attributes' => ['id' => '3f6c2a1e-8b4d-4c7a-9e2f-5d1b0a7c6e48', 'type' => 'download', 'status' => 'queued', 'step' => null, 'message' => null, 'world' => 'world', 'file_name' => null, 'backup' => null, 'download_url' => null],
    ];

    private const array NOT_SUPPORTED_ERROR = [
        'errors' => [['code' => 'WorldTransferException', 'status' => '400', 'detail' => 'World upload and download is only for Minecraft and Terraria servers.']],
    ];

    private const array BUSY_ERROR = [
        'errors' => [['code' => 'WorldTransferException', 'status' => '409', 'detail' => 'Another world transfer is running on this server. Wait for it to finish.']],
    ];

    public function __construct(
        private readonly WorldLocator $locator,
        private readonly WorldWorkspace $workspace,
        private readonly NodeJwt $jwt,
    ) {}

    /**
     * @return array{object: string, attributes: array<string, mixed>}
     *
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    #[Endpoint('List worlds', "Lists the server's worlds and which one it loads, the largest .zip it takes, whether an upload backs the server up first, and the transfer running now. Minecraft worlds are the folders with a level.dat (with their _nether and _the_end folders); Terraria worlds are the .wld files in the worlds folder. Needs world.download or world.upload.")]
    #[ResponseField('object', 'string', required: true)]
    #[ResponseField('attributes.game', 'string', 'minecraft or terraria.', required: true, enum: ['minecraft', 'terraria'])]
    #[ResponseField('attributes.directory', 'string', 'Where the worlds are, relative to the server root: empty for Minecraft, the worlds folder for Terraria.', required: true)]
    #[ResponseField('attributes.current', 'string', 'The world the server loads, or null when the panel cannot tell.', nullable: true)]
    #[ResponseField('attributes.worlds[].name', 'string', 'The world: its folder (Minecraft) or its .wld file without the extension (Terraria).', required: true)]
    #[ResponseField('attributes.worlds[].files', 'string[]', 'The folders or files that make up the world, such as world, world_nether and world_the_end.', required: true)]
    #[ResponseField('attributes.worlds[].modified', 'string', 'When the world folder or file last changed.', nullable: true)]
    #[ResponseField('attributes.worlds[].size', 'integer', 'The size of a Terraria world file in bytes; null for folders.', nullable: true)]
    #[ResponseField('attributes.max_upload_size', 'integer', 'The largest .zip this server takes, in bytes.', required: true)]
    #[ResponseField('attributes.can_back_up', 'boolean', 'Whether an upload backs the server up first: the user may create backups and a backup slot is free.', required: true)]
    #[ResponseField('attributes.transfer', 'object', 'The transfer running on the server now, or null.', nullable: true)]
    #[ResponseField('attributes.transfer.step', 'string', 'What it is doing: compress, check, backup, stop, swap or done.', nullable: true)]
    #[ScribeResponse([
        'object' => 'world_list',
        'attributes' => [
            'game' => 'minecraft',
            'directory' => '',
            'current' => 'world',
            'worlds' => [['name' => 'world', 'current' => true, 'files' => ['world', 'world_nether', 'world_the_end'], 'modified' => '2026-12-01T10:00:00+00:00', 'size' => null]],
            'max_upload_size' => 104857600,
            'can_back_up' => true,
            'transfer' => ['id' => '3f6c2a1e-8b4d-4c7a-9e2f-5d1b0a7c6e48', 'type' => 'download', 'status' => 'running', 'step' => 'compress', 'message' => null, 'world' => 'world', 'file_name' => null, 'backup' => null, 'download_url' => null],
        ],
    ], description: 'Worlds returned.')]
    #[ScribeResponse(self::NOT_SUPPORTED_ERROR, status: 400, description: 'The server does not run Minecraft or Terraria.')]
    public function index(ReadWorldsRequest $request, Server $server): array
    {
        $listing = $this->locator->worlds($server);
        $holder = WorldTransferProgress::holder($server);
        $transfer = $holder === null ? null : WorldTransferProgress::get($server, $holder);

        return [
            'object' => 'world_list',
            'attributes' => [
                ...$listing,
                'max_upload_size' => WorldImporter::maxBytes($server),
                'can_back_up' => WorldImporter::canBackup($server, $request->user()),
                'transfer' => $transfer === null ? null : $this->present($server, $request->user(), $transfer),
            ],
        ];
    }

    /**
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    #[Endpoint('Download world', 'Queues packing a world into a .zip and returns 202 with a transfer ID to poll; once completed, the transfer carries a short-lived signed download link. A running Minecraft server is asked to save first. The archive is deleted an hour later. One transfer runs on a server at a time. Needs world.download.')]
    #[BodyParam('world', 'string', 'The world, by name from the world list.', required: true, example: 'world')]
    #[ResponseField('object', 'string', required: true)]
    #[ResponseField('attributes', 'object', required: true, schema: self::TRANSFER_SCHEMA)]
    #[ScribeResponse(self::TRANSFER_EXAMPLE, status: 202, description: 'Download queued.')]
    #[ScribeResponse(['errors' => [['code' => 'WorldTransferException', 'status' => '404', 'detail' => 'There is no world called world on this server.']]], status: 404, description: 'No such world.')]
    #[ScribeResponse(self::BUSY_ERROR, status: 409, description: 'Another transfer is running.')]
    public function download(DownloadWorldRequest $request, Server $server): JsonResponse
    {
        $world = $request->string('world')->toString();
        $this->locator->find($server, $world) ?? throw new WorldTransferException("There is no world called {$world} on this server.", 404);

        $progress = $this->claim($server, WorldTransferProgress::DOWNLOAD, $world, []);
        dispatch(new ExportWorldJob($server->id, $request->user()->id, $progress['id'], $world));

        return new JsonResponse(['object' => 'world_transfer', 'attributes' => $this->present($server, $request->user(), $progress)], JsonResponse::HTTP_ACCEPTED);
    }

    /**
     * @return array{object: string, attributes: array{id: string, url: string, max_size: int}}
     *
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    #[Endpoint('Get world upload URL', "Makes a folder for one world upload and returns its ID and a signed URL that uploads a .zip into it directly to Wings (POST the file as multipart field \"files\"). The link and the folder last two hours; send the ID to the import endpoint after the upload. The node's upload limit applies. Needs world.upload, file.create and file.update (the signed link can upload any file, as the file manager's can).")]
    #[ResponseField('object', 'string', required: true)]
    #[ResponseField('attributes.id', 'string', 'The upload ID for the import.', required: true)]
    #[ResponseField('attributes.url', 'string', 'The signed upload URL, with the target folder in it.', required: true)]
    #[ResponseField('attributes.max_size', 'integer', 'The largest .zip it takes, in bytes.', required: true)]
    #[ScribeResponse([
        'object' => 'world_upload',
        'attributes' => [
            'id' => 'k2m4p6r8t0v2x4z6b8d0f2h4j6l8n0q2',
            'url' => 'https://node.example.test/upload/file?token=eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.example.signature&directory=.monoforge-worlds%2Fupload-k2m4p6r8t0v2x4z6b8d0f2h4j6l8n0q2',
            'max_size' => 104857600,
        ],
    ], description: 'Upload URL returned.')]
    #[ScribeResponse(self::NOT_SUPPORTED_ERROR, status: 400, description: 'The server does not run Minecraft or Terraria.')]
    public function upload(UploadWorldRequest $request, Server $server): array
    {
        WorldLocator::game($server);
        $user = $request->user();

        $id = Str::lower(Str::random(32));
        $folder = WorldWorkspace::uploadFolder($id);
        $this->workspace->ensure($server);
        Daemon::server($server)->files()->createDirectory(basename($folder), '/'.WorldLocator::WORK_FOLDER);

        Cache::put($this->uploadKey($server, $id), $user->id, self::UPLOAD_MINUTES * 60);
        dispatch(new CleanUpWorldFileJob($server->id, $folder))->delay(now()->addMinutes(self::UPLOAD_MINUTES));

        $token = $this->jwt->issue(
            $server->node,
            JwtScope::FileUpload,
            identifiedBy: 'world-upload'.$server->uuid.$id,
            expiresAt: CarbonImmutable::now()->addMinutes(self::UPLOAD_MINUTES),
            user: $user,
            claims: ['server_uuid' => $server->uuid],
        );

        return [
            'object' => 'world_upload',
            'attributes' => [
                'id' => $id,
                'url' => $server->node->getConnectionAddress().'/upload/file?'.http_build_query(['token' => $token->toString(), 'directory' => $folder], '', '&', PHP_QUERY_RFC3986),
                'max_size' => WorldImporter::maxBytes($server),
            ],
        ];
    }

    /**
     * @throws WorldTransferException
     * @throws DaemonConnectionException
     */
    #[Endpoint('Import uploaded world', "Queues swapping an uploaded world .zip in and returns 202 with a transfer ID to poll. The .zip's file list is checked first (one world: a folder with level.dat, or one .wld file; no paths that leave the folder; no links). The server is backed up first when the user may create backups and a slot is free, then stopped, and started again afterwards if it was running. replace swaps the world named in world, keeping the old one as a copy when keep_old is true; without a backup or keep_old, confirm_without_backup must be true. add puts it in as a new world called world and makes the server load it. Needs world.upload.")]
    #[BodyParam('upload', 'string', 'The upload ID from the upload URL endpoint.', required: true, example: 'k2m4p6r8t0v2x4z6b8d0f2h4j6l8n0q2')]
    #[BodyParam('mode', 'string', 'replace or add.', required: true, example: 'replace')]
    #[BodyParam('world', 'string', 'replace: the world to replace, by name from the world list. add: the name of the new world (letters, digits, spaces, dots, dashes and underscores, up to 48).', required: true, example: 'world')]
    #[BodyParam('keep_old', 'boolean', 'replace only: keep the old world as a copy named "<world>-old-<time>" instead of deleting it.', required: false, example: true)]
    #[BodyParam('confirm_without_backup', 'boolean', 'replace only: delete the old world even though no backup can be made.', required: false, example: false)]
    #[ResponseField('object', 'string', required: true)]
    #[ResponseField('attributes', 'object', required: true, schema: self::TRANSFER_SCHEMA)]
    #[ScribeResponse(['object' => 'world_transfer', 'attributes' => ['id' => '3f6c2a1e-8b4d-4c7a-9e2f-5d1b0a7c6e48', 'type' => 'upload', 'status' => 'queued', 'step' => null, 'message' => null, 'world' => 'world', 'file_name' => null, 'backup' => null, 'download_url' => null]], status: 202, description: 'Import queued.')]
    #[ScribeResponse(['errors' => [['code' => 'WorldTransferException', 'status' => '422', 'detail' => ImportWorldJob::NO_BACKUP_MESSAGE]]], status: 422, description: 'The old world would be deleted without a backup or a confirmation.')]
    #[ScribeResponse(self::BUSY_ERROR, status: 409, description: 'Another transfer is running.')]
    public function import(ImportWorldRequest $request, Server $server): JsonResponse
    {
        WorldLocator::game($server);
        $user = $request->user();
        $upload = $request->string('upload')->toString();
        $mode = $request->string('mode')->toString();
        $world = $request->string('world')->toString();
        $keepOld = $mode === WorldImporter::REPLACE && $request->boolean('keep_old');
        $confirmed = $mode === WorldImporter::REPLACE && $request->boolean('confirm_without_backup');

        throw_if(Cache::get($this->uploadKey($server, $upload)) !== $user->id, WorldTransferException::class, 'That upload was not found. Upload the .zip again.', 404);

        if ($mode === WorldImporter::REPLACE) {
            $this->locator->find($server, $world) ?? throw new WorldTransferException("There is no world called {$world} on this server.", 404);
        } else {
            throw_unless(WorldLocator::validName($world), WorldTransferException::class, 'Use a world name of up to 48 letters, digits, spaces, dots, dashes and underscores.', 422);
            throw_if($this->locator->nameTaken($server, $world), WorldTransferException::class, "Something called {$world} already exists on this server. Pick another name.", 422);
        }

        $backup = WorldImporter::canBackup($server, $user);
        throw_if($mode === WorldImporter::REPLACE && ! $backup && ! $keepOld && ! $confirmed, WorldTransferException::class, ImportWorldJob::NO_BACKUP_MESSAGE, 422);

        $progress = $this->claim($server, WorldTransferProgress::UPLOAD, $world, ['folder' => WorldWorkspace::uploadFolder($upload)]);
        Cache::forget($this->uploadKey($server, $upload));
        dispatch(new ImportWorldJob($server->id, $user->id, $progress['id'], $upload, $mode, $world, $keepOld, $backup, $confirmed));

        return new JsonResponse(['object' => 'world_transfer', 'attributes' => $this->present($server, $user, $progress)], JsonResponse::HTTP_ACCEPTED);
    }

    /**
     * @return array{object: string, attributes: array<string, mixed>}
     */
    #[Endpoint('Get world transfer', 'Returns a world download or upload: queued, running, completed or failed (with why). A completed download carries a fresh short-lived signed link to the archive while it is kept (an hour). Kept for a day.')]
    #[UrlParam('transfer', 'string', 'The transfer ID a download or import returned.', example: '3f6c2a1e-8b4d-4c7a-9e2f-5d1b0a7c6e48')]
    #[ResponseField('object', 'string', required: true)]
    #[ResponseField('attributes', 'object', required: true, schema: self::TRANSFER_SCHEMA)]
    #[ScribeResponse(['object' => 'world_transfer', 'attributes' => ['id' => '3f6c2a1e-8b4d-4c7a-9e2f-5d1b0a7c6e48', 'type' => 'download', 'status' => 'completed', 'step' => 'done', 'message' => null, 'world' => 'world', 'file_name' => 'world-2026-12-09-101500.zip', 'backup' => null, 'download_url' => 'https://node.example.test/download/file?token=eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.example.signature']], description: 'Transfer returned.')]
    #[ScribeResponse(['errors' => [['code' => 'NotFoundHttpException', 'status' => '404', 'detail' => 'That transfer was not found.']]], status: 404, description: 'No such transfer on this server.')]
    public function transfer(ReadWorldsRequest $request, Server $server, string $transfer): array
    {
        $progress = WorldTransferProgress::get($server, $transfer) ?? throw new NotFoundHttpException('That transfer was not found.');

        return ['object' => 'world_transfer', 'attributes' => $this->present($server, $request->user(), $progress)];
    }

    /**
     * Starts a transfer holding the server's slot.
     *
     * @param  array<string, mixed>  $internal
     * @return array{id: string, type: string, status: string, step: string|null, message: string|null, world: string, file_name: string|null, backup: string|null, internal: array<string, mixed>}
     *
     * @throws WorldTransferException when another transfer holds the slot
     */
    private function claim(Server $server, string $type, string $world, array $internal): array
    {
        $progress = WorldTransferProgress::start($server, $type, $world, $internal);
        throw_unless(WorldTransferProgress::acquire($server, $progress['id']), WorldTransferException::class, 'Another world transfer is running on this server. Wait for it to finish.', 409);

        return $progress;
    }

    /**
     * What the page sees of a transfer, with a fresh signed link for a finished download.
     *
     * @param  array{id: string, type: string, status: string, step: string|null, message: string|null, world: string, file_name: string|null, backup: string|null, internal: array<string, mixed>}  $progress
     * @return array<string, mixed>
     */
    private function present(Server $server, User $user, array $progress): array
    {
        $archive = $progress['internal']['archive'] ?? null;
        $url = null;
        if ($progress['type'] === WorldTransferProgress::DOWNLOAD && $progress['status'] === WorldTransferProgress::COMPLETED && is_string($archive) && $user->can(Permissions::WorldDownload->value, $server)) {
            $token = $this->jwt->issue(
                $server->node,
                JwtScope::FileDownload,
                identifiedBy: 'world-download'.$server->uuid.Str::random(16),
                expiresAt: CarbonImmutable::now()->addMinutes(self::LINK_MINUTES),
                user: $user,
                claims: ['file_path' => '/'.$archive, 'server_uuid' => $server->uuid],
            );
            $url = $server->node->getConnectionAddress().'/download/file?token='.$token->toString();
        }

        return [...WorldTransferProgress::visible($progress), 'download_url' => $url];
    }

    private function uploadKey(Server $server, string $upload): string
    {
        return 'worlds:upload:'.$server->uuid.':'.$upload;
    }
}
