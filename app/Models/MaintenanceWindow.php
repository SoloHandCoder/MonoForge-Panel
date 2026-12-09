<?php

declare(strict_types=1);

namespace Pterodactyl\Models;

use Carbon\CarbonImmutable;
use Database\Factories\MaintenanceWindowFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Cache;

/**
 * A planned maintenance window: the whole panel or some nodes are down from `starts_at` to
 * `ends_at`. Affected players see a banner with a countdown, the status page lists it, and
 * servers on the affected nodes can get in-game warnings before it starts. It ends by itself.
 *
 * @property int $id
 * @property string $title
 * @property string $message
 * @property string $scope `panel` or `nodes`
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property bool $in_game_warnings
 * @property int|null $warned_minutes the last in-game warning sent, in minutes before the start
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, Node> $nodes
 */
#[Fillable([
    'title',
    'message',
    'scope',
    'starts_at',
    'ends_at',
    'in_game_warnings',
])]
#[RouteKey('id')]
class MaintenanceWindow extends Model
{
    /** @use HasFactory<MaintenanceWindowFactory> */
    use HasFactory;

    public const string RESOURCE_NAME = 'maintenance_window';

    public const string SCOPE_PANEL = 'panel';

    public const string SCOPE_NODES = 'nodes';

    public const array SCOPES = [self::SCOPE_PANEL, self::SCOPE_NODES];

    /**
     * The windows that have not ended, with their node ids, which every open tab's notice feed and
     * the status page read. Which of them show is decided when they are read.
     */
    public const string CACHE_KEY = 'maintenance:unended';

    /** Bounds how long a write that bypasses the model goes unseen; model writes clear it at once. */
    public const int CACHE_SECONDS = 60;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'in_game_warnings' => 'boolean',
            'warned_minutes' => 'integer',
        ];
    }

    /**
     * The windows that have not ended, soonest first, with their nodes (id and name only), read
     * through the cache store.
     *
     * @return Collection<int, self>
     */
    public static function unended(): Collection
    {
        $unended = rescue(fn (): mixed => Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): Collection => self::queryUnended()), report: false);
        if (! $unended instanceof Collection) {
            $unended = self::queryUnended();
        }

        $now = CarbonImmutable::now();

        /** @var Collection<int, self> */
        return $unended->filter(fn (self $window): bool => $window->ends_at->greaterThan($now))->values();
    }

    public static function forgetCache(): bool
    {
        return (bool) rescue(fn (): bool => Cache::forget(self::CACHE_KEY), false, report: false);
    }

    /**
     * @return BelongsToMany<Node, $this>
     */
    public function nodes(): BelongsToMany
    {
        return $this->belongsToMany(Node::class);
    }

    /**
     * `planned` before it starts, `in_progress` during it and `ended` after it.
     *
     * @return 'planned'|'in_progress'|'ended'
     */
    public function status(): string
    {
        $now = CarbonImmutable::now();

        return match (true) {
            $this->starts_at->greaterThan($now) => 'planned',
            $this->ends_at->greaterThan($now) => 'in_progress',
            default => 'ended',
        };
    }

    public function isPanelWide(): bool
    {
        return $this->scope === self::SCOPE_PANEL;
    }

    /** @return list<int> */
    public function nodeIds(): array
    {
        return array_values($this->nodes->map(fn (Node $node): int => $node->id)->all());
    }

    protected static function booted(): void
    {
        static::saved(fn (): bool => self::forgetCache());
        static::deleted(fn (): bool => self::forgetCache());
    }

    /**
     * @return Collection<int, self>
     */
    private static function queryUnended(): Collection
    {
        return self::query()
            ->where('ends_at', '>', CarbonImmutable::now())
            ->with('nodes:nodes.id,nodes.name')
            ->oldest('starts_at')
            ->orderBy('id')
            ->get();
    }
}
