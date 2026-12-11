<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Billing;

use Pterodactyl\Models\Setting;

/**
 * The daily rewards' amounts and rules, stored as "settings::monoforge:daily-rewards:*" rows.
 * Whether the feature is on at all is its switch in Admin > Settings > Features (off until an
 * administrator has set the amounts and turns it on), not a setting here.
 */
final class DailyRewardSettings
{
    public const int DEFAULT_TOKENS = 10;

    /** The most tokens a daily reward or a streak bonus may be. */
    public const int MAX_TOKENS = 1_000_000;

    public const int DEFAULT_STREAK_DAYS = 7;

    public const int MIN_STREAK_DAYS = 2;

    public const int MAX_STREAK_DAYS = 60;

    public const int DEFAULT_STREAK_BONUS = 50;

    private const string PREFIX = 'settings::monoforge:daily-rewards:';

    /** The tokens every claim credits. */
    public static function tokens(): int
    {
        return self::int('tokens', self::DEFAULT_TOKENS, 1, self::MAX_TOKENS);
    }

    /** Every this many days in a row, the claim also credits the streak bonus. */
    public static function streakDays(): int
    {
        return self::int('streak_days', self::DEFAULT_STREAK_DAYS, self::MIN_STREAK_DAYS, self::MAX_STREAK_DAYS);
    }

    /** The extra tokens the last day of a streak credits; 0 is no bonus. */
    public static function streakBonus(): int
    {
        return self::int('streak_bonus_tokens', self::DEFAULT_STREAK_BONUS, 0, self::MAX_TOKENS);
    }

    /**
     * Whether only accounts with a linked Discord or Google account may claim (on by default:
     * the panel does not verify email addresses, so a linked login is what verifies an account).
     */
    public static function requireLinkedAccount(): bool
    {
        return self::bool('require_linked_account', true);
    }

    /** Whether only accounts that own a server or bought something may claim. */
    public static function requireCustomer(): bool
    {
        return self::bool('require_customer', false);
    }

    /**
     * @return array{tokens: int, streak_days: int, streak_bonus_tokens: int, require_linked_account: bool, require_customer: bool}
     */
    public static function toArray(): array
    {
        return [
            'tokens' => self::tokens(),
            'streak_days' => self::streakDays(),
            'streak_bonus_tokens' => self::streakBonus(),
            'require_linked_account' => self::requireLinkedAccount(),
            'require_customer' => self::requireCustomer(),
        ];
    }

    /**
     * @param  array{tokens: int, streak_days: int, streak_bonus_tokens: int, require_linked_account: bool, require_customer: bool}  $settings
     */
    public static function store(array $settings): void
    {
        Setting::put(self::PREFIX.'tokens', (string) max(1, min(self::MAX_TOKENS, $settings['tokens'])));
        Setting::put(self::PREFIX.'streak_days', (string) max(self::MIN_STREAK_DAYS, min(self::MAX_STREAK_DAYS, $settings['streak_days'])));
        Setting::put(self::PREFIX.'streak_bonus_tokens', (string) max(0, min(self::MAX_TOKENS, $settings['streak_bonus_tokens'])));
        Setting::put(self::PREFIX.'require_linked_account', $settings['require_linked_account'] ? 'true' : 'false');
        Setting::put(self::PREFIX.'require_customer', $settings['require_customer'] ? 'true' : 'false');
    }

    private static function int(string $key, int $default, int $min, int $max): int
    {
        $value = Setting::cached(self::PREFIX.$key);

        return is_numeric($value) ? max($min, min($max, (int) $value)) : $default;
    }

    private static function bool(string $key, bool $default): bool
    {
        $value = Setting::cached(self::PREFIX.$key);

        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
