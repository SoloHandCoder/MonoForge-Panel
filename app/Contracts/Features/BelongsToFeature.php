<?php

declare(strict_types=1);

namespace Pterodactyl\Contracts\Features;

/**
 * Something that is part of a switchable panel feature (see FeatureRegistry), such as an
 * assistant tool: it is left out while that feature is off.
 */
interface BelongsToFeature
{
    /** The FeatureRegistry key. */
    public function feature(): string;
}
