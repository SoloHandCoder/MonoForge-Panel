<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Features;

use Pterodactyl\Enum\FeatureGroup;

/**
 * One switchable panel feature, as FeatureRegistry declares it.
 */
final readonly class FeatureDefinition
{
    /**
     * @param  string  $key  kebab-case; used in `feature:<key>` route middleware and `useFeature('<key>')`.
     * @param  string  $setting  The settings key that holds the switch (stored as "settings::<setting>"):
     *                           a setting the feature already had, or "monoforge:features:<key>".
     * @param  bool  $default  Whether the feature is on while nothing is stored.
     * @param  string|null  $requires  The key of a feature this one needs; it is off while that one is.
     * @param  string|null  $offWarning  What happens to live data when it is switched off; the admin
     *                                   confirms this before turning it off. Null switches off without asking.
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $description,
        public FeatureGroup $group,
        public bool $default,
        public string $setting,
        public ?string $requires = null,
        public ?string $offWarning = null,
    ) {}

    /** Whether the switch is a setting the feature had before the registry (and is still edited there too). */
    public function reusesSetting(): bool
    {
        return $this->setting !== FeatureRegistry::SETTING_PREFIX.$this->key;
    }
}
