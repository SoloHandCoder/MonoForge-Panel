<?php

declare(strict_types=1);

namespace Pterodactyl\Enum;

/**
 * The groups Admin > Settings > General > Features lists the feature switches under, in this order.
 */
enum FeatureGroup: string
{
    case Players = 'players';
    case Servers = 'servers';
    case Shop = 'shop';
    case Community = 'community';
    case Ai = 'ai';
    case Hosting = 'hosting';

    public function label(): string
    {
        return match ($this) {
            self::Players => 'Players',
            self::Servers => 'Servers',
            self::Shop => 'Shop and tokens',
            self::Community => 'Community',
            self::Ai => 'AI',
            self::Hosting => 'Hosting',
        };
    }
}
