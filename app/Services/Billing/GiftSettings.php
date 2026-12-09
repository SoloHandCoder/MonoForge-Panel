<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Billing;

use Pterodactyl\Models\Setting;

/**
 * The limits of gift tokens, stored as "settings::monoforge:gifts:*" rows. Whether players can
 * send gifts at all is the `token-gifts` panel feature (off until an administrator turns it on).
 *
 * "A day" is any 24 hours: the limits count the gifts of the last 24 hours, so nothing resets at
 * midnight and no one can send two days' worth around it.
 */
final class GiftSettings
{
    public const int DEFAULT_MIN_TOKENS = 10;

    public const int DEFAULT_MAX_TOKENS = 1000;

    public const int DEFAULT_DAILY_TOKENS = 2000;

    public const int DEFAULT_DAILY_GIFTS = 5;

    public const int DEFAULT_DAILY_RECEIVED_TOKENS = 5000;

    public const int DEFAULT_MIN_ACCOUNT_AGE_DAYS = 7;

    /** The most tokens any of the token limits may be (the cap on an admin token adjustment). */
    public const int MAX_TOKENS = 1_000_000;

    public const int MAX_DAILY_GIFTS = 1000;

    public const int MAX_ACCOUNT_AGE_DAYS = 365;

    private const string PREFIX = 'settings::monoforge:gifts:';

    /** The fewest tokens one gift may be. */
    public static function minTokens(): int
    {
        return min(self::number('min_tokens', self::DEFAULT_MIN_TOKENS, 1), self::maxTokens());
    }

    /** The most tokens one gift may be. */
    public static function maxTokens(): int
    {
        return self::number('max_tokens', self::DEFAULT_MAX_TOKENS, 1);
    }

    /** The most tokens a player may send in 24 hours; 0 is no limit. */
    public static function dailyTokens(): int
    {
        return self::number('daily_tokens', self::DEFAULT_DAILY_TOKENS, 0);
    }

    /** The most gifts a player may send in 24 hours; 0 is no limit. */
    public static function dailyGifts(): int
    {
        return self::number('daily_gifts', self::DEFAULT_DAILY_GIFTS, 0, self::MAX_DAILY_GIFTS);
    }

    /** The most tokens a player may receive as gifts in 24 hours; 0 is no limit. */
    public static function dailyReceivedTokens(): int
    {
        return self::number('daily_received_tokens', self::DEFAULT_DAILY_RECEIVED_TOKENS, 0);
    }

    /** How many days old an account must be to send a gift. */
    public static function minAccountAgeDays(): int
    {
        return self::number('min_account_age_days', self::DEFAULT_MIN_ACCOUNT_AGE_DAYS, 0, self::MAX_ACCOUNT_AGE_DAYS);
    }

    /** Whether gifts may only go to friends. */
    public static function friendsOnly(): bool
    {
        return filter_var(Setting::cached(self::PREFIX.'friends_only') ?? 'false', FILTER_VALIDATE_BOOLEAN);
    }

    /** Whether a gift to an account that signed up from the sender's network (/24 or /48) is refused. */
    public static function blockSameNetwork(): bool
    {
        return filter_var(Setting::cached(self::PREFIX.'block_same_network') ?? 'true', FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array{min_tokens: int, max_tokens: int, daily_tokens: int, daily_gifts: int, daily_received_tokens: int, min_account_age_days: int, friends_only: bool, block_same_network: bool}
     */
    public static function toArray(): array
    {
        return [
            'min_tokens' => self::minTokens(),
            'max_tokens' => self::maxTokens(),
            'daily_tokens' => self::dailyTokens(),
            'daily_gifts' => self::dailyGifts(),
            'daily_received_tokens' => self::dailyReceivedTokens(),
            'min_account_age_days' => self::minAccountAgeDays(),
            'friends_only' => self::friendsOnly(),
            'block_same_network' => self::blockSameNetwork(),
        ];
    }

    /**
     * @param  array{min_tokens: int, max_tokens: int, daily_tokens: int, daily_gifts: int, daily_received_tokens: int, min_account_age_days: int, friends_only: bool, block_same_network: bool}  $settings
     */
    public static function store(array $settings): void
    {
        $max = self::clamp($settings['max_tokens'], 1, self::MAX_TOKENS);

        Setting::put(self::PREFIX.'min_tokens', (string) self::clamp($settings['min_tokens'], 1, $max));
        Setting::put(self::PREFIX.'max_tokens', (string) $max);
        Setting::put(self::PREFIX.'daily_tokens', (string) self::clamp($settings['daily_tokens'], 0, self::MAX_TOKENS));
        Setting::put(self::PREFIX.'daily_gifts', (string) self::clamp($settings['daily_gifts'], 0, self::MAX_DAILY_GIFTS));
        Setting::put(self::PREFIX.'daily_received_tokens', (string) self::clamp($settings['daily_received_tokens'], 0, self::MAX_TOKENS));
        Setting::put(self::PREFIX.'min_account_age_days', (string) self::clamp($settings['min_account_age_days'], 0, self::MAX_ACCOUNT_AGE_DAYS));
        Setting::put(self::PREFIX.'friends_only', $settings['friends_only'] ? 'true' : 'false');
        Setting::put(self::PREFIX.'block_same_network', $settings['block_same_network'] ? 'true' : 'false');
    }

    private static function number(string $key, int $default, int $min, int $max = self::MAX_TOKENS): int
    {
        $value = Setting::cached(self::PREFIX.$key);

        return is_numeric($value) ? self::clamp((int) $value, $min, $max) : $default;
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}
