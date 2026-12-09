<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Client\Servers\Minecraft;

use Illuminate\Http\Response;
use Knuckles\Scribe\Attributes\BodyParam;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\Subgroup;
use Knuckles\Scribe\Attributes\UrlParam;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Exceptions\Games\MinecraftPlayerException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Extensions\Scribe\Attributes\ResponseField;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Pterodactyl\Http\Requests\Api\Client\Servers\Minecraft\AddMinecraftPlayerRequest;
use Pterodactyl\Http\Requests\Api\Client\Servers\Minecraft\KickMinecraftPlayerRequest;
use Pterodactyl\Http\Requests\Api\Client\Servers\Minecraft\ManageMinecraftPlayersRequest;
use Pterodactyl\Http\Requests\Api\Client\Servers\Minecraft\ReadMinecraftPlayersRequest;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Games\GameResolver;
use Pterodactyl\Services\Games\Minecraft\MinecraftPlayerList;
use Pterodactyl\Services\Games\Minecraft\MinecraftPlayers;
use Pterodactyl\Services\Games\Minecraft\MojangProfiles;

/**
 * The Players page of a Minecraft server: the players online, the whitelist, the operators and
 * the bans. Only for servers whose egg belongs to Minecraft in Admin > Games (or is detected as
 * Minecraft). While the server runs a change is sent as the console command, so it applies at
 * once; while it is stopped the panel edits the list file the server reads when it starts.
 *
 * @phpstan-import-type Overview from MinecraftPlayers
 */
#[Group('Client API', 'Endpoints authenticated as a panel user using a client API token.')]
#[Subgroup('Minecraft Players', "See and manage a Minecraft server's players: who is online, the whitelist, operators and bans.")]
class MinecraftPlayerController extends ClientApiController
{
    private const array CHANGE_EXAMPLE = [
        'object' => 'minecraft_player_change',
        'attributes' => ['list' => 'whitelist', 'method' => 'file', 'name' => 'Notch', 'uuid' => '069a79f4-44e9-4726-a5be-fca90e38aaf5'],
    ];

    private const array NOT_MINECRAFT_ERROR = [
        'errors' => [['code' => 'MinecraftPlayerException', 'status' => '400', 'detail' => 'This server does not run Minecraft Java.']],
    ];

    private const array BUSY_ERROR = [
        'errors' => [['code' => 'MinecraftPlayerException', 'status' => '409', 'detail' => 'The server is starting or stopping. Try again once it is running or stopped.']],
    ];

    public function __construct(private readonly MinecraftPlayers $players) {}

    /**
     * @return array{object: string, attributes: Overview}
     *
     * @throws MinecraftPlayerException
     * @throws DaemonConnectionException
     */
    #[Endpoint('Get Minecraft players', "Returns the players online (asked from the game, so only while it runs and answers; the game may share only some names), the whitelist, the operators and the banned players, read from the server's list files. The banned IP addresses are only returned to users with the players.manage permission (null otherwise). Needs the players.read permission.")]
    #[ResponseField('object', 'string', required: true)]
    #[ResponseField('attributes.state', 'string', 'The power state Wings reports: running, starting, stopping or offline.', required: true)]
    #[ResponseField('attributes.running', 'boolean', 'Whether changes are sent as console commands (the server runs) rather than file edits.', required: true)]
    #[ResponseField('attributes.online_mode', 'boolean', 'Whether server.properties has online-mode on (players are looked up at Mojang); false for offline-mode servers.', required: true)]
    #[ResponseField('attributes.whitelist_enabled', 'boolean', 'Whether server.properties has the whitelist switched on.', required: true)]
    #[ResponseField('attributes.online.available', 'boolean', 'Whether the game answered when asked who is online.', required: true)]
    #[ResponseField('attributes.online.count', 'integer', 'The number of players online, or null when the game did not answer.', required: true, nullable: true)]
    #[ResponseField('attributes.online.max', 'integer', 'The most players the server allows, or null.', required: true, nullable: true)]
    #[ResponseField('attributes.online.players', 'string[]', 'The names the game shares, which may be fewer than the count.', required: true)]
    #[ResponseField('attributes.whitelist', description: 'The whitelisted players, by name.', required: true)]
    #[ResponseField('attributes.whitelist[].uuid', 'string', 'The player UUID, or null when the file has none.', nullable: true)]
    #[ResponseField('attributes.ops', description: 'The operators, by name.', required: true)]
    #[ResponseField('attributes.ops[].uuid', 'string', 'The player UUID, or null when the file has none.', nullable: true)]
    #[ResponseField('attributes.ops[].level', 'integer', 'The operator permission level, 1 to 4.')]
    #[ResponseField('attributes.bans', description: 'The banned players, by name.', required: true)]
    #[ResponseField('attributes.bans[].uuid', 'string', 'The player UUID, or null when the file has none.', nullable: true)]
    #[ResponseField('attributes.bans[].created', 'string', 'When the ban was made, as the server wrote it.', nullable: true)]
    #[ResponseField('attributes.bans[].source', 'string', 'Who made the ban, as the server wrote it.', nullable: true)]
    #[ResponseField('attributes.bans[].expires', 'string', 'When the ban ends, or "forever".', nullable: true)]
    #[ResponseField('attributes.bans[].reason', 'string', 'The ban reason.', nullable: true)]
    #[ResponseField('attributes.ip_bans', description: 'The banned IP addresses, or null without the players.manage permission.', required: true, nullable: true)]
    #[ResponseField('attributes.ip_bans[].created', 'string', 'When the ban was made, as the server wrote it.', nullable: true)]
    #[ResponseField('attributes.ip_bans[].source', 'string', 'Who made the ban, as the server wrote it.', nullable: true)]
    #[ResponseField('attributes.ip_bans[].expires', 'string', 'When the ban ends, or "forever".', nullable: true)]
    #[ResponseField('attributes.ip_bans[].reason', 'string', 'The ban reason.', nullable: true)]
    #[ResponseField('attributes.problems', 'string[]', 'List files the panel could not read (shown as empty), such as one that is not valid JSON.', required: true)]
    #[ScribeResponse([
        'object' => 'minecraft_players',
        'attributes' => [
            'state' => 'running',
            'running' => true,
            'online_mode' => true,
            'whitelist_enabled' => true,
            'online' => ['available' => true, 'count' => 1, 'max' => 20, 'players' => ['Notch']],
            'whitelist' => [['uuid' => '069a79f4-44e9-4726-a5be-fca90e38aaf5', 'name' => 'Notch']],
            'ops' => [['uuid' => '069a79f4-44e9-4726-a5be-fca90e38aaf5', 'name' => 'Notch', 'level' => 4, 'bypasses_player_limit' => false]],
            'bans' => [['uuid' => '853c80ef-3c37-49fd-aa49-938b674adae6', 'name' => 'jeb_', 'created' => '2026-12-09 12:00:00 +0000', 'source' => 'Server', 'expires' => 'forever', 'reason' => 'Griefing']],
            'ip_bans' => [['ip' => '203.0.113.7', 'created' => '2026-12-01 10:00:00 +0000', 'source' => 'Server', 'expires' => 'forever', 'reason' => 'Spam bots']],
            'problems' => [],
        ],
    ], description: 'Players returned.')]
    #[ScribeResponse(self::NOT_MINECRAFT_ERROR, status: 400, description: 'The server does not run Minecraft Java.')]
    public function index(ReadMinecraftPlayersRequest $request, Server $server): array
    {
        $this->assertMinecraft($server);

        return [
            'object' => 'minecraft_players',
            'attributes' => $this->players->overview($server, $request->user()->can(Permissions::PlayersManage->value, $server)),
        ];
    }

    /**
     * @return array{object: string, attributes: array{list: string, method: 'command'|'file', name: string|null, uuid: string|null}}
     *
     * @throws MinecraftPlayerException
     * @throws DaemonConnectionException
     */
    #[Endpoint('Add to a Minecraft player list', 'Adds a player to the whitelist, the operators or the banned players, or an IP address to the banned addresses. While the server runs this sends the console command (whitelist add, op, ban or ban-ip) so it applies at once; while it is stopped the panel edits the list file. The name is looked up at Mojang for its UUID (cached), except on offline-mode servers. Refused while the server is starting or stopping. Needs the players.manage permission.')]
    #[UrlParam('list', 'string', 'The player list: whitelist, ops, bans or ip-bans.', example: 'whitelist')]
    #[BodyParam('name', 'string', 'The Minecraft name, 1 to 16 letters, digits and underscores (not for ip-bans).', required: false, example: 'Notch')]
    #[BodyParam('ip', 'string', 'The IP address to ban (ip-bans only).', required: false, example: '203.0.113.7')]
    #[BodyParam('reason', 'string', 'The ban reason, one line of up to 100 characters (bans and ip-bans only).', required: false, example: 'Griefing')]
    #[ResponseField('object', 'string', required: true)]
    #[ResponseField('attributes.list', 'string', 'The player list: whitelist, ops, bans or ip-bans.', required: true, enum: ['whitelist', 'ops', 'bans', 'ip-bans'])]
    #[ResponseField('attributes.method', 'string', "command: sent to the running server, which applies it at once and saves the list a moment later. file: the stopped server's list file was edited.", required: true, enum: ['command', 'file'])]
    #[ResponseField('attributes.name', 'string', 'The player as the account is spelled, or null for an IP address.', required: true, nullable: true)]
    #[ResponseField('attributes.uuid', 'string', 'The player UUID, when the panel knows it.', required: true, nullable: true)]
    #[ScribeResponse(self::CHANGE_EXAMPLE, description: 'Added.')]
    #[ScribeResponse(['errors' => [['code' => 'MinecraftPlayerException', 'status' => '422', 'detail' => 'No Minecraft account is called Notch_.']]], status: 422, description: 'No account has that name, or it is already on the list.')]
    #[ScribeResponse(self::BUSY_ERROR, status: 409, description: 'The server is starting or stopping.')]
    public function store(AddMinecraftPlayerRequest $request, Server $server, string $list): array
    {
        $this->assertMinecraft($server);
        $playerList = $request->playerList();
        $target = $request->string($playerList->byIp() ? 'ip' : 'name')->toString();

        $change = $this->players->add($server, $playerList, $target, $playerList->hasReason() ? $request->reason() : null);

        $activity = Activity::event(match ($playerList) {
            MinecraftPlayerList::Whitelist => 'server:players.whitelist-add',
            MinecraftPlayerList::Ops => 'server:players.op',
            MinecraftPlayerList::Bans => 'server:players.ban',
            MinecraftPlayerList::IpBans => 'server:players.ban-ip',
        });
        if ($change['name'] !== null) {
            $activity->property('name', $change['name']);
        }

        $activity->log();

        return ['object' => 'minecraft_player_change', 'attributes' => ['list' => $playerList->value, ...$change]];
    }

    /**
     * @return array{object: string, attributes: array{list: string, method: 'command'|'file', name: string|null, uuid: string|null}}
     *
     * @throws MinecraftPlayerException
     * @throws DaemonConnectionException
     */
    #[Endpoint('Remove from a Minecraft player list', 'Removes a player (by name, any case) or an IP address from a list: whitelist remove, deop, pardon or pardon-ip while the server runs, a file edit while it is stopped. Refused while the server is starting or stopping. Needs the players.manage permission.')]
    #[UrlParam('list', 'string', 'The player list: whitelist, ops, bans or ip-bans.', example: 'whitelist')]
    #[UrlParam('entry', 'string', 'The Minecraft name, or the IP address for ip-bans.', example: 'Notch')]
    #[ResponseField('object', 'string', required: true)]
    #[ResponseField('attributes.list', 'string', 'The player list: whitelist, ops, bans or ip-bans.', required: true, enum: ['whitelist', 'ops', 'bans', 'ip-bans'])]
    #[ResponseField('attributes.method', 'string', "command: sent to the running server, which applies it at once and saves the list a moment later. file: the stopped server's list file was edited.", required: true, enum: ['command', 'file'])]
    #[ResponseField('attributes.name', 'string', 'The player as the account is spelled, or null for an IP address.', required: true, nullable: true)]
    #[ResponseField('attributes.uuid', 'string', 'The player UUID, when the panel knows it.', required: true, nullable: true)]
    #[ScribeResponse(self::CHANGE_EXAMPLE, description: 'Removed.')]
    #[ScribeResponse(['errors' => [['code' => 'MinecraftPlayerException', 'status' => '404', 'detail' => 'Notch is not on the whitelist.']]], status: 404, description: 'Not on the list.')]
    #[ScribeResponse(self::BUSY_ERROR, status: 409, description: 'The server is starting or stopping.')]
    public function destroy(ManageMinecraftPlayersRequest $request, Server $server, string $list, string $entry): array
    {
        $this->assertMinecraft($server);
        $playerList = $request->playerList();
        $valid = $playerList->byIp()
            ? filter_var($entry, FILTER_VALIDATE_IP) !== false
            : preg_match(MojangProfiles::NAME_PATTERN, $entry) === 1;
        throw_unless($valid, MinecraftPlayerException::class, $playerList->byIp() ? 'That is not an IP address.' : 'A Minecraft name has 1 to 16 letters, digits and underscores.');

        $change = $this->players->remove($server, $playerList, $entry);

        $activity = Activity::event(match ($playerList) {
            MinecraftPlayerList::Whitelist => 'server:players.whitelist-remove',
            MinecraftPlayerList::Ops => 'server:players.deop',
            MinecraftPlayerList::Bans => 'server:players.pardon',
            MinecraftPlayerList::IpBans => 'server:players.pardon-ip',
        });
        if ($change['name'] !== null) {
            $activity->property('name', $change['name']);
        }

        $activity->log();

        return ['object' => 'minecraft_player_change', 'attributes' => ['list' => $playerList->value, ...$change]];
    }

    /**
     * @throws MinecraftPlayerException
     * @throws DaemonConnectionException
     */
    #[Endpoint('Kick a Minecraft player', 'Kicks a player from the running server with the kick console command. Needs the players.manage permission.')]
    #[BodyParam('name', 'string', 'The Minecraft name.', required: true, example: 'Notch')]
    #[BodyParam('reason', 'string', 'The message the player sees, one line of up to 100 characters.', required: false, example: 'Be right back')]
    #[ScribeResponse(status: 204, description: 'Kick sent.')]
    #[ScribeResponse(['errors' => [['code' => 'MinecraftPlayerException', 'status' => '409', 'detail' => 'Players can only be kicked while the server is running.']]], status: 409, description: 'The server is not running.')]
    public function kick(KickMinecraftPlayerRequest $request, Server $server): Response
    {
        $this->assertMinecraft($server);
        $name = $request->string('name')->toString();

        $this->players->kick($server, $name, $request->reason());

        Activity::event('server:players.kick')->property('name', $name)->log();

        return $this->returnNoContent();
    }

    /** @throws MinecraftPlayerException */
    private function assertMinecraft(Server $server): void
    {
        throw_unless(GameResolver::isMinecraft($server), MinecraftPlayerException::class, 'This server does not run Minecraft Java.', 400);
    }
}
