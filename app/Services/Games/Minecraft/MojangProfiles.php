<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Games\Minecraft;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Exceptions\Games\MinecraftPlayerException;
use Pterodactyl\Services\Plugins\MarketplaceHttp;

/**
 * Looks up a Minecraft Java account by name through Mojang's public API, for the Players page.
 *
 * Answers are cached (a day for an account, ten minutes for a name nobody has) and the lookups
 * that reach Mojang are limited panel-wide, well under Mojang's own limit of 600 per ten minutes
 * per address. Offline-mode servers do not ask Mojang at all: their players' UUIDs come from the
 * name, the way the server works them out itself.
 */
class MojangProfiles
{
    public const string LOOKUP_URL = 'https://api.mojang.com/users/profiles/minecraft/';

    /** A Minecraft Java name: 1 to 16 letters, digits and underscores. */
    public const string NAME_PATTERN = '/^[A-Za-z0-9_]{1,16}$/';

    public const int FOUND_SECONDS = 86400;

    public const int MISSING_SECONDS = 600;

    /** Lookups that reach Mojang, panel-wide, per ten minutes. */
    public const int LOOKUPS_PER_WINDOW = 300;

    public const int WINDOW_SECONDS = 600;

    /** The UUID an offline-mode server gives a player: a version 3 UUID of "OfflinePlayer:<name>". */
    public static function offlineUuid(string $name): string
    {
        // Minecraft defines this ID as an MD5 of the name; it is an identifier, not a security hash.
        $hash = hash('md5', 'OfflinePlayer:'.$name, true);
        $hash[6] = chr((ord($hash[6]) & 0x0F) | 0x30);
        $hash[8] = chr((ord($hash[8]) & 0x3F) | 0x80);

        return self::dashed(bin2hex($hash));
    }

    /** A UUID in the dashed form the server's JSON files use. */
    public static function dashed(string $hex): string
    {
        $hex = mb_strtolower(str_replace('-', '', $hex));

        return mb_substr($hex, 0, 8).'-'.mb_substr($hex, 8, 4).'-'.mb_substr($hex, 12, 4).'-'.mb_substr($hex, 16, 4).'-'.mb_substr($hex, 20, 12);
    }

    /**
     * The account with this name, or null when nobody has it.
     *
     * @return array{uuid: string, name: string}|null
     *
     * @throws MinecraftPlayerException when Mojang does not answer or the panel asked too often
     */
    public function find(string $name): ?array
    {
        /** @var array{profile: array{uuid: string, name: string}|null} $cached */
        $cached = Cache::get($this->cacheKey($name)) ?? $this->lookup($name);

        return $cached['profile'];
    }

    private function cacheKey(string $name): string
    {
        return 'mojang-profile:'.mb_strtolower($name);
    }

    /**
     * @return array{profile: array{uuid: string, name: string}|null}
     *
     * @throws MinecraftPlayerException
     */
    private function lookup(string $name): array
    {
        throw_unless(
            RateLimiter::attempt('mojang-profile-lookups', self::LOOKUPS_PER_WINDOW, fn (): bool => true, self::WINDOW_SECONDS),
            MinecraftPlayerException::class,
            'The panel looked up too many Minecraft names. Try again in a few minutes.',
            429,
        );

        try {
            $response = Http::withUserAgent(MarketplaceHttp::USER_AGENT)
                ->acceptJson()
                ->timeout(5)
                ->connectTimeout(3)
                ->get(self::LOOKUP_URL.rawurlencode($name));
        } catch (ConnectionException) {
            throw new MinecraftPlayerException('Mojang did not answer. Try again in a minute.', 502);
        }

        if ($response->status() === 204 || $response->status() === 404) {
            $result = ['profile' => null];
            Cache::put($this->cacheKey($name), $result, self::MISSING_SECONDS);

            return $result;
        }

        $id = $response->successful() ? $response->json('id') : null;
        $found = $response->successful() ? $response->json('name') : null;
        throw_unless(
            is_string($id) && preg_match('/^[0-9a-f]{32}$/i', $id) === 1 && is_string($found) && preg_match(self::NAME_PATTERN, $found) === 1,
            MinecraftPlayerException::class,
            'Mojang did not answer. Try again in a minute.',
            502,
        );

        $result = ['profile' => ['uuid' => self::dashed($id), 'name' => $found]];
        Cache::put($this->cacheKey($name), $result, self::FOUND_SECONDS);

        return $result;
    }
}
