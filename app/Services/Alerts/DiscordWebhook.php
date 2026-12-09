<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Alerts;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Exceptions\Alerts\DiscordWebhookException;
use Pterodactyl\Services\Assistant\Search\PublicUrl;
use Throwable;

/**
 * Posts crash and downtime alerts to a Discord webhook an owner set on their server.
 *
 * Only https URLs on Discord's own hosts with a webhook path are accepted, and the panel calls
 * them only after checking that the host resolves to public addresses (PublicUrl), pinned to
 * those addresses (no DNS rebinding into the panel's private network), without redirects and
 * with short timeouts. The URL holds the webhook's secret token: it is stored encrypted, never
 * returned by the API, and never written into errors or logs.
 */
class DiscordWebhook
{
    /** The hosts a webhook URL may point at. */
    public const array HOSTS = ['discord.com', 'discordapp.com', 'ptb.discord.com', 'canary.discord.com'];

    public const int MAX_LENGTH = 512;

    public const int TIMEOUT_SECONDS = 5;

    public const string INVALID = 'Enter a Discord webhook URL, such as https://discord.com/api/webhooks/123456789012345678/abc... (Channel settings > Integrations > Webhooks > Copy Webhook URL).';

    /** /api/webhooks/<id>/<token>, optionally with an API version. */
    private const string PATH = '#^/api(?:/v\d{1,2})?/webhooks/\d{15,25}/[A-Za-z0-9_-]{20,128}$#';

    public function __construct(private readonly PublicUrl $urls) {}

    /** Whether the URL is a Discord webhook URL the panel may call. */
    public static function valid(string $url): bool
    {
        if ($url === '' || mb_strlen($url) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        if (mb_strtolower($parts['scheme'] ?? '') !== 'https' || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }

        return in_array(mb_strtolower($parts['host'] ?? ''), self::HOSTS, true) && preg_match(self::PATH, $parts['path'] ?? '') === 1;
    }

    /**
     * What the owner sees of a saved webhook: its host and the end of its ID, never the token.
     */
    public static function hint(string $url): string
    {
        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
        $id = preg_match('#/webhooks/(\d+)/#', (string) parse_url($url, PHP_URL_PATH), $match) === 1 ? mb_substr($match[1], -4) : '';

        return $id === '' ? $host : "{$host}, webhook ...{$id}";
    }

    /**
     * Posts the message.
     *
     * @param  array<string, mixed>  $payload  a Discord webhook message (content, embeds...)
     *
     * @throws DiscordWebhookException
     */
    public function send(string $url, array $payload): void
    {
        if (! self::valid($url)) {
            throw new DiscordWebhookException('The Discord webhook URL is not valid any more. Set it again.', rejected: true);
        }

        $ips = $this->urls->resolve($url);
        throw_if($ips === null, DiscordWebhookException::class, 'Discord could not be reached safely, so the message was not sent.');

        $host = (string) parse_url($url, PHP_URL_HOST);
        $pinned = implode(',', array_map(static fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $ips));

        try {
            /** @var Response $response */
            $response = Http::acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(3)
                ->withoutRedirecting()
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$pinned}"]]])
                ->post($url, [
                    ...$payload,
                    // Never ping @everyone, roles or users, whatever the server is called.
                    'allowed_mentions' => ['parse' => []],
                ]);
        } catch (Throwable) {
            // The exception's message would name the URL, token included.
            throw new DiscordWebhookException('Discord could not be reached. Try again in a minute.');
        }

        if ($response->successful()) {
            return;
        }

        throw match (true) {
            in_array($response->status(), [401, 403, 404], true) => new DiscordWebhookException("Discord refused the message (HTTP {$response->status()}). The webhook may have been deleted; copy its URL again.", rejected: true),
            $response->status() === 429 => new DiscordWebhookException('Discord is rate limiting this webhook. Try again in a minute.'),
            $response->clientError() => new DiscordWebhookException("Discord refused the message (HTTP {$response->status()}).", rejected: true),
            default => new DiscordWebhookException("Discord could not take the message (HTTP {$response->status()}). Try again in a minute."),
        };
    }
}
