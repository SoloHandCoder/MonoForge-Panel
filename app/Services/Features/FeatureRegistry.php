<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Features;

use InvalidArgumentException;
use Pterodactyl\Enum\FeatureGroup;

/**
 * Every panel feature an administrator can switch off (Admin > Settings > General > Features).
 *
 * A feature that is off is hidden and blocked for players: its client, public and base routes
 * answer 404 "This feature is turned off." (even to API keys), its links and pages disappear
 * from the SPA, its scheduled work skips, the sitemap and robots.txt leave its public pages out
 * and the assistant does not offer its tools. Administrators keep its admin pages and admin API
 * so they can set it up before turning it on; only admin actions that use the feature or reach
 * players (the admin chat, ticket replies, referral reviews) are blocked. Nothing is ever deleted,
 * so switching it back on restores everything.
 *
 * ADDING A FEATURE (the whole recipe):
 *
 *  1. Add one entry to definitions() below: a kebab-case key, a label, a one-line description,
 *     its group and its default (new features default to on; one the owner must set up first,
 *     such as one that moves tokens, may start off and is listed in FeatureSettingsTest's
 *     defaults test). Leave `setting` to the default
 *     "monoforge:features:<key>" unless the feature already has an on/off setting, which it
 *     then reuses so there is exactly one switch. Add `requires` if it needs another feature
 *     and `offWarning` if switching it off affects live data (the admin confirms that text).
 *  2. Add the key to FEATURE_KEYS in resources/scripts/features.ts (a test fails if the two
 *     lists differ).
 *  3. Put `feature:<key>` on every player-facing route of the feature: client, public and base
 *     routes (e.g. `->middleware('feature:<key>')` on its group), plus admin routes that act on
 *     players. Its admin configuration routes stay open. Several keys, `feature:a,b`, need all.
 *  4. In the UI: `feature: '<key>'` on its player nav entries in routeTree.ts, `beforeLoad:
 *     requireFeature('<key>')` on its player routes, `useFeature('<key>')` around any other
 *     button, card or link to it, and `<FeatureOffNotice feature='<key>' />` on its admin pages.
 *  5. Scheduled work: `->when(Features::check('<key>'))` on its schedule entries. Assistant
 *     tools: implement BelongsToFeature. Anything else that runs on its own (listeners, jobs,
 *     mails with links): `if (! Features::on('<key>')) return;`.
 *  6. Tests: the route middleware (tests/Integration/Http/FeatureRoutesTest.php lists the
 *     routes each feature guards and the admin configuration routes that stay open), and the
 *     feature's own behaviour while it is off.
 */
final class FeatureRegistry
{
    /** Where a feature without a setting of its own keeps its switch. */
    public const string SETTING_PREFIX = 'monoforge:features:';

    /** @var array<string, FeatureDefinition>|null */
    private static ?array $definitions = null;

    /**
     * Every feature by key, in the order the admin page lists them within their group.
     *
     * @return array<string, FeatureDefinition>
     */
    public static function all(): array
    {
        if (self::$definitions === null) {
            self::$definitions = [];
            foreach (self::definitions() as $definition) {
                self::$definitions[$definition->key] = $definition;
            }
        }

        return self::$definitions;
    }

    public static function find(string $key): ?FeatureDefinition
    {
        return self::all()[$key] ?? null;
    }

    /** The feature of this key; an unknown key is a programming error. */
    public static function get(string $key): FeatureDefinition
    {
        return self::find($key) ?? throw new InvalidArgumentException("Unknown panel feature [{$key}].");
    }

    public static function has(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /** @return list<FeatureDefinition> */
    private static function definitions(): array
    {
        $own = static fn (string $key): string => self::SETTING_PREFIX.$key;

        return [
            // Players
            new FeatureDefinition(
                key: 'sign-up',
                label: 'Sign-up',
                description: 'Visitors can create their own account at /auth/register.',
                group: FeatureGroup::Players,
                default: false,
                setting: 'monoforge:auth:registration:enabled',
            ),
            new FeatureDefinition(
                key: 'discord-login',
                label: 'Discord login',
                description: 'Sign in and link accounts with Discord (set up under Login providers).',
                group: FeatureGroup::Players,
                default: false,
                setting: 'monoforge:auth:discord:enabled',
                offWarning: 'Players who only sign in with Discord must use their password or a password reset instead. Linked accounts are kept.',
            ),
            new FeatureDefinition(
                key: 'google-login',
                label: 'Google login',
                description: 'Sign in and link accounts with Google (set up under Login providers).',
                group: FeatureGroup::Players,
                default: false,
                setting: 'monoforge:auth:google:enabled',
                offWarning: 'Players who only sign in with Google must use their password or a password reset instead. Linked accounts are kept.',
            ),
            new FeatureDefinition(
                key: 'friends',
                label: 'Friends',
                description: 'Players add friends and pick them when they invite a subuser.',
                group: FeatureGroup::Players,
                default: true,
                setting: $own('friends'),
            ),
            new FeatureDefinition(
                key: 'permission-templates',
                label: 'Permission templates',
                description: 'Saved sets of subuser permissions, global and per player.',
                group: FeatureGroup::Players,
                default: true,
                setting: $own('permission-templates'),
            ),

            // Servers
            new FeatureDefinition(
                key: 'auto-sleep',
                label: 'Auto-sleep',
                description: 'Shop servers whose plan allows it stop when nobody plays and are billed less while they sleep.',
                group: FeatureGroup::Servers,
                default: true,
                setting: $own('auto-sleep'),
                offWarning: 'Servers stop going to sleep. A server that is asleep now stays stopped until someone starts it; the time it already slept is still discounted at renewal.',
            ),
            new FeatureDefinition(
                key: 'plugins',
                label: 'Plugins and mods',
                description: 'One-click plugins and mods from Modrinth, Hangar and CurseForge on Minecraft servers.',
                group: FeatureGroup::Servers,
                default: true,
                setting: $own('plugins'),
            ),
            new FeatureDefinition(
                key: 'modpacks',
                label: 'Modpacks',
                description: 'Installing a Modrinth modpack from the Plugins and mods page.',
                group: FeatureGroup::Servers,
                default: true,
                setting: $own('modpacks'),
                requires: 'plugins',
            ),
            new FeatureDefinition(
                key: 'minecraft-versions',
                label: 'Minecraft versions',
                description: 'The Versions page that switches a Minecraft server between Vanilla, Paper, Fabric, Forge and others.',
                group: FeatureGroup::Servers,
                default: true,
                setting: $own('minecraft-versions'),
            ),
            new FeatureDefinition(
                key: 'minecraft-players',
                label: 'Minecraft players',
                description: 'The Players page on Minecraft servers: who is online, the whitelist, operators and bans.',
                group: FeatureGroup::Servers,
                default: true,
                setting: $own('minecraft-players'),
            ),
            new FeatureDefinition(
                key: 'schedule-presets',
                label: 'Schedule quick setup',
                description: 'Ready-made schedules (restarts, backups, messages) on the Schedules page.',
                group: FeatureGroup::Servers,
                default: true,
                setting: $own('schedule-presets'),
            ),
            new FeatureDefinition(
                key: 'crash-alerts',
                label: 'Crash and downtime alerts',
                description: 'Owners hear when a server crashes or goes offline unexpectedly: a panel notice, an email and an optional Discord webhook.',
                group: FeatureGroup::Servers,
                default: true,
                setting: $own('crash-alerts'),
                offWarning: 'Owners stop getting crash and downtime alerts. Their email choice and Discord webhooks are kept for when it is switched back on.',
            ),
            new FeatureDefinition(
                key: 'world-transfer',
                label: 'World upload and download',
                description: 'Players download a Minecraft or Terraria world as a .zip and upload one to replace or add a world.',
                group: FeatureGroup::Servers,
                default: true,
                setting: $own('world-transfer'),
                offWarning: 'Players can no longer upload or download worlds. A transfer that already started finishes, and its temporary files are still cleaned up.',
            ),
            new FeatureDefinition(
                key: 'usage-history',
                label: 'Usage history',
                description: 'CPU, memory, disk, network and player graphs over the last day, week and month on the console page.',
                group: FeatureGroup::Servers,
                default: true,
                setting: $own('usage-history'),
                offWarning: 'Servers stop being sampled and the graphs hide. The history already recorded is kept for 30 days.',
            ),

            // Shop and tokens
            new FeatureDefinition(
                key: 'shop',
                label: 'Store',
                description: 'Players buy servers with tokens in the store.',
                group: FeatureGroup::Shop,
                default: false,
                setting: 'monoforge:shop:enabled',
                offWarning: 'Players can no longer see the store or buy servers. Servers already bought keep renewing from their wallets, and players can still renew, keep or cancel them from the server.',
            ),
            new FeatureDefinition(
                key: 'free-trials',
                label: 'Free trials',
                description: 'A new player can try a store plan for free once.',
                group: FeatureGroup::Shop,
                default: false,
                setting: 'monoforge:shop:trials:enabled',
                requires: 'shop',
                offWarning: 'No new trials start. Trials that are running end at their usual time.',
            ),
            new FeatureDefinition(
                key: 'coupons',
                label: 'Coupons',
                description: 'Free-tokens codes on the wallet page and discount codes at checkout.',
                group: FeatureGroup::Shop,
                default: true,
                setting: $own('coupons'),
                offWarning: 'Codes can no longer be redeemed or used at checkout. Servers already bought with a discount keep their price.',
            ),
            new FeatureDefinition(
                key: 'token-packs',
                label: 'Token packs',
                description: 'Players buy tokens through Tebex.',
                group: FeatureGroup::Shop,
                default: true,
                setting: $own('token-packs'),
                offWarning: 'Players can no longer buy tokens. Payments already made are still credited, and Tebex payments stay under Shop > Tebex.',
            ),
            new FeatureDefinition(
                key: 'referrals',
                label: 'Referrals',
                description: 'Players invite friends with a link and both get tokens after the first purchase.',
                group: FeatureGroup::Shop,
                default: false,
                setting: 'monoforge:referrals:enabled',
                offWarning: 'Referral links stop counting new sign-ups. Rewards that are waiting are paid once referrals are back on.',
            ),
            new FeatureDefinition(
                key: 'token-gifts',
                label: 'Gift tokens',
                description: 'Players send tokens from their wallet to a friend or another player, within the limits under Shop > Gifts.',
                group: FeatureGroup::Shop,
                default: false,
                setting: $own('token-gifts'),
                offWarning: 'Players can no longer send gifts. Gifts already sent stay in both wallets and in the gift log.',
            ),

            // Off by default although it is new: it gives tokens away, so an administrator sets
            // the amounts under Shop > Daily rewards first and then turns it on.
            new FeatureDefinition(
                key: 'daily-rewards',
                label: 'Daily rewards',
                description: 'Players claim free tokens once a day, with a bonus for a streak of days in a row.',
                group: FeatureGroup::Shop,
                default: false,
                setting: $own('daily-rewards'),
                offWarning: 'Players can no longer claim daily rewards and the reward cards hide. Tokens already claimed stay in their wallets; streaks break when a day is missed while it is off.',
            ),

            // Community
            new FeatureDefinition(
                key: 'support-tickets',
                label: 'Support tickets',
                description: 'Players open tickets and staff answer them.',
                group: FeatureGroup::Community,
                default: true,
                setting: $own('support-tickets'),
                offWarning: 'Players can no longer open or answer tickets, and open tickets hide until support is back on.',
            ),
            new FeatureDefinition(
                key: 'help-center',
                label: 'Help center',
                description: 'The public help articles at /help.',
                group: FeatureGroup::Community,
                default: true,
                setting: $own('help-center'),
            ),
            new FeatureDefinition(
                key: 'status-page',
                label: 'Status page',
                description: 'The public status page at /status and its uptime checks.',
                group: FeatureGroup::Community,
                default: true,
                setting: 'monoforge:status:enabled',
            ),
            new FeatureDefinition(
                key: 'maintenance-notices',
                label: 'Maintenance notices',
                description: 'Planned maintenance windows: a countdown banner for affected players, the status page and in-game warnings.',
                group: FeatureGroup::Community,
                default: true,
                setting: $own('maintenance-notices'),
            ),
            new FeatureDefinition(
                key: 'public-server-pages',
                label: 'Public server pages',
                description: 'Shareable server pages at /s/<name> with votes and a wake button.',
                group: FeatureGroup::Community,
                default: true,
                setting: $own('public-server-pages'),
                offWarning: 'Every public server page and its links go offline. Pages, banners and votes are kept.',
            ),
            new FeatureDefinition(
                key: 'server-discovery',
                label: 'Server discovery',
                description: 'The list of public server pages at /servers.',
                group: FeatureGroup::Community,
                default: true,
                setting: $own('server-discovery'),
                requires: 'public-server-pages',
            ),
            new FeatureDefinition(
                key: 'server-of-the-week',
                label: 'Server of the week',
                description: 'A featured server at the top of /servers and the homepage, picked from the votes each Monday or by an admin.',
                group: FeatureGroup::Community,
                default: true,
                setting: $own('server-of-the-week'),
                requires: 'server-discovery',
            ),
            new FeatureDefinition(
                key: 'sitemap',
                label: 'Sitemap',
                description: 'The /sitemap.xml search engines read, and its line in robots.txt.',
                group: FeatureGroup::Community,
                default: true,
                setting: $own('sitemap'),
            ),

            // AI
            new FeatureDefinition(
                key: 'ai-assistant',
                label: 'AI assistant',
                description: 'The AI assistant as a whole (set up under AI Assistant).',
                group: FeatureGroup::Ai,
                default: false,
                setting: 'monoforge:ai:enabled',
                offWarning: 'Nobody can chat with the assistant. Conversations, providers and token balances are kept.',
            ),
            new FeatureDefinition(
                key: 'ai-server-assistant',
                label: 'Server assistant',
                description: 'The assistant on each server for players with the assistant permission.',
                group: FeatureGroup::Ai,
                default: true,
                setting: 'monoforge:ai:server_enabled',
                requires: 'ai-assistant',
            ),
            new FeatureDefinition(
                key: 'ai-admin-assistant',
                label: 'Admin assistant',
                description: 'The assistant in the admin area.',
                group: FeatureGroup::Ai,
                default: true,
                setting: 'monoforge:ai:admin_enabled',
                requires: 'ai-assistant',
            ),
            new FeatureDefinition(
                key: 'ai-crash-doctor',
                label: 'AI crash doctor',
                description: 'Spots crashes and explains them with the server assistant.',
                group: FeatureGroup::Ai,
                default: true,
                setting: 'monoforge:ai:crash_doctor_enabled',
                requires: 'ai-server-assistant',
            ),
            new FeatureDefinition(
                key: 'ai-web-search',
                label: 'AI web search',
                description: 'The assistant may search the web (set up under AI Assistant > Settings).',
                group: FeatureGroup::Ai,
                default: false,
                setting: 'monoforge:ai:web_search_enabled',
                requires: 'ai-assistant',
            ),

            // Hosting
            new FeatureDefinition(
                key: 'playit-tunnels',
                label: 'Playit tunnels',
                description: 'Automatic playit.gg tunnels for servers on nodes behind NAT.',
                group: FeatureGroup::Hosting,
                default: true,
                setting: $own('playit-tunnels'),
                offWarning: 'New servers get no tunnel and tunnels are no longer synced or retried. Tunnels that exist keep forwarding players.',
            ),
            new FeatureDefinition(
                key: 'game-gateway',
                label: 'Game gateway',
                description: 'A VPS that forwards game ports to a node.',
                group: FeatureGroup::Hosting,
                default: true,
                setting: $own('game-gateway'),
                offWarning: 'Gateway settings and the setup script hide. Gateways already set up keep forwarding players.',
            ),
            new FeatureDefinition(
                key: 'minecraft-entrance',
                label: 'Shared Minecraft entrance',
                description: 'Minecraft servers joined by name through one shared address per node.',
                group: FeatureGroup::Hosting,
                default: true,
                setting: $own('minecraft-entrance'),
                offWarning: 'Entrance settings, the router script and the hostname setting on servers hide. Entrances already set up keep routing players.',
            ),
        ];
    }
}
