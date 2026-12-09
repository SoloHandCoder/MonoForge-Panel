<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Features;

use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\App;
use Pterodactyl\Models\Setting;
use Pterodactyl\Services\Seo\SeoFiles;
use Pterodactyl\Services\Settings\EnvironmentSettings;
use Throwable;

/**
 * Whether each FeatureRegistry feature is on, and switching them.
 *
 * A switch is the setting the registry names. Settings the SettingsServiceProvider loads into
 * the configuration (shop, trials, AI, sign-up, Discord and Google) are read from there, so a
 * value set in the environment wins as it does everywhere else; the others are read from the
 * cached settings (one cache read, at most one query, per request). A feature is on when its
 * own switch is on and so is every feature it requires.
 */
#[Scoped]
final class Features
{
    /** @var array<string, string|null>|null */
    private ?array $stored = null;

    /** Setting::writes() when $stored was read. */
    private int $storedAt = -1;

    /** Whether the feature is on (its switch and every feature it requires). */
    public static function on(string $key): bool
    {
        return self::instance()->enabled($key);
    }

    /**
     * A check for `->when()` on scheduled events, read when the schedule runs.
     *
     * @return Closure(): bool
     */
    public static function check(string $key): Closure
    {
        FeatureRegistry::get($key);

        return static fn (): bool => self::on($key);
    }

    public static function instance(): self
    {
        return App::make(self::class);
    }

    public function enabled(string $key): bool
    {
        $definition = FeatureRegistry::get($key);

        if (! $this->switchedOn($definition)) {
            return false;
        }

        return $definition->requires === null || $this->enabled($definition->requires);
    }

    /** The feature's own switch, whatever the features it requires are. */
    public function switchedOn(FeatureDefinition $definition): bool
    {
        $config = $this->configKey($definition);
        if (config()->has($config)) {
            $value = config($config);

            return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        $value = $this->stored()['settings::'.$definition->setting] ?? null;
        if ($value === null || $value === '') {
            return $definition->default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** Whether the environment sets this switch, so the panel cannot change it. */
    public function locked(FeatureDefinition $definition): bool
    {
        return EnvironmentSettings::locked($definition->setting);
    }

    /**
     * Every feature and whether it is on, for the page bootstrap.
     *
     * @return array<string, bool>
     */
    public function states(): array
    {
        $states = [];
        foreach (FeatureRegistry::keys() as $key) {
            $states[$key] = $this->enabled($key);
        }

        return $states;
    }

    /**
     * Stores the given switches (a locked one is left alone) and applies them to this request.
     * Returns the keys whose switch changed.
     *
     * @param  array<string, bool>  $switches
     * @return list<string>
     */
    public function store(array $switches): array
    {
        $changed = [];
        foreach ($switches as $key => $on) {
            $definition = FeatureRegistry::get($key);
            if ($this->locked($definition) || $this->switchedOn($definition) === $on) {
                continue;
            }

            Setting::put('settings::'.$definition->setting, $on ? 'true' : 'false');
            $config = $this->configKey($definition);
            if (config()->has($config)) {
                config()->set($config, $on);
            }

            $changed[] = $key;
        }

        if ($changed !== []) {
            $this->forgetSitemap();
        }

        return $changed;
    }

    private function configKey(FeatureDefinition $definition): string
    {
        return str_replace(':', '.', $definition->setting);
    }

    /** @return array<string, string|null> */
    private function stored(): array
    {
        if ($this->stored === null || $this->storedAt !== Setting::writes()) {
            $this->storedAt = Setting::writes();
            // Without a database (an install in progress, a unit test) every feature has its default,
            // as the SettingsServiceProvider leaves every setting at its default then.
            $this->stored = rescue(Setting::values(...), [], report: false);
        }

        return $this->stored;
    }

    /**
     * The sitemap lists public pages of features that may have just switched, so it is built
     * again. robots.txt is rewritten by the hourly `p:monoforge:robots`; until then the pages
     * of a feature that went off already answer 404.
     */
    private function forgetSitemap(): void
    {
        try {
            App::make(SeoFiles::class)->forget();
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
