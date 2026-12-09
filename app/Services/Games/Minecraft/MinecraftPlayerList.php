<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Games\Minecraft;

/**
 * The player lists a Minecraft Java server keeps as JSON files in its root folder. The server
 * reads them when it starts and writes them whenever a command changes them, so the Players
 * page sends the command while the server runs and edits the file while it is stopped.
 */
enum MinecraftPlayerList: string
{
    case Whitelist = 'whitelist';
    case Ops = 'ops';
    case Bans = 'bans';
    case IpBans = 'ip-bans';

    /** The file in the server's root folder. */
    public function file(): string
    {
        return match ($this) {
            self::Whitelist => 'whitelist.json',
            self::Ops => 'ops.json',
            self::Bans => 'banned-players.json',
            self::IpBans => 'banned-ips.json',
        };
    }

    /** The list's name in messages, such as "Steve is already on the whitelist". */
    public function label(): string
    {
        return match ($this) {
            self::Whitelist => 'the whitelist',
            self::Ops => 'the operators',
            self::Bans => 'the banned players',
            self::IpBans => 'the banned IP addresses',
        };
    }

    /** Why a player or address cannot be added twice. */
    public function alreadyMessage(string $target): string
    {
        return match ($this) {
            self::Whitelist => "{$target} is already on the whitelist.",
            self::Ops => "{$target} is already an operator.",
            self::Bans => "{$target} is already banned.",
            self::IpBans => 'That IP address is already banned.',
        };
    }

    /** Why a player or address cannot be removed. */
    public function missingMessage(string $target): string
    {
        return match ($this) {
            self::Whitelist => "{$target} is not on the whitelist.",
            self::Ops => "{$target} is not an operator.",
            self::Bans => "{$target} is not banned.",
            self::IpBans => 'That IP address is not banned.',
        };
    }

    /** Whether the list holds IP addresses rather than players. */
    public function byIp(): bool
    {
        return $this === self::IpBans;
    }

    /** Whether an entry carries a ban reason. */
    public function hasReason(): bool
    {
        return $this === self::Bans || $this === self::IpBans;
    }

    /** The console command that adds a player or an address; $reason is already checked. */
    public function addCommand(string $target, ?string $reason): string
    {
        $command = match ($this) {
            self::Whitelist => "whitelist add {$target}",
            self::Ops => "op {$target}",
            self::Bans => "ban {$target}",
            self::IpBans => "ban-ip {$target}",
        };

        return $reason !== null && $reason !== '' && $this->hasReason() ? "{$command} {$reason}" : $command;
    }

    /** The console command that removes a player or an address. */
    public function removeCommand(string $target): string
    {
        return match ($this) {
            self::Whitelist => "whitelist remove {$target}",
            self::Ops => "deop {$target}",
            self::Bans => "pardon {$target}",
            self::IpBans => "pardon-ip {$target}",
        };
    }
}
