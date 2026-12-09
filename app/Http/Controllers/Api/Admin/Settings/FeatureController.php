<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Controllers\Api\Admin\Settings;

use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\BodyParam;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;
use Knuckles\Scribe\Attributes\ResponseField;
use Knuckles\Scribe\Attributes\Subgroup;
use Pterodactyl\Enum\FeatureGroup;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Http\Controllers\Api\Admin\AdminApiController;
use Pterodactyl\Http\Requests\Api\Admin\Settings\GetSettingsRequest;
use Pterodactyl\Http\Requests\Api\Admin\Settings\UpdateFeaturesRequest;
use Pterodactyl\Services\Features\FeatureRegistry;
use Pterodactyl\Services\Features\Features;

/**
 * The panel feature switches (Admin > Settings > General > Features). A feature that is off is
 * hidden and its API answers 404; its data is kept.
 */
#[Group('Admin API', 'Root administrator endpoints for managing panel configuration and resources.')]
#[Subgroup('Settings', 'View and update global panel settings.')]
class FeatureController extends AdminApiController
{
    private const array EXAMPLE = [
        'groups' => [
            ['key' => 'shop', 'label' => 'Shop and tokens'],
        ],
        'features' => [
            [
                'key' => 'free-trials',
                'label' => 'Free trials',
                'description' => 'A new player can try a store plan for free once.',
                'group' => 'shop',
                'enabled' => true,
                'active' => false,
                'default' => false,
                'requires' => 'shop',
                'reuses_setting' => true,
                'locked' => false,
                'off_warning' => 'No new trials start. Trials that are running end at their usual time.',
            ],
        ],
    ];

    public function __construct(private readonly Features $features) {}

    #[Endpoint('Get panel features', 'Lists every panel feature that can be switched off, by group: whether its switch is on (`enabled`) and whether it is in effect (`active`: its switch and every feature it requires are on). A feature that is not active is hidden from players and its player API answers 404 "This feature is turned off."; administrators can still set it up, and its data is kept.')]
    #[ResponseField('groups', 'object[]', 'The groups in the order they are shown.')]
    #[ResponseField('groups[].key', 'string', 'The group key.', enum: ['players', 'servers', 'shop', 'community', 'ai', 'hosting'])]
    #[ResponseField('groups[].label', 'string', 'The group name.')]
    #[ResponseField('features', 'object[]', 'Every feature, in the order they are shown within their group.')]
    #[ResponseField('features[].key', 'string', 'The feature key, as `feature:<key>` route middleware names it.')]
    #[ResponseField('features[].label', 'string', 'The feature name.')]
    #[ResponseField('features[].description', 'string', 'What the feature does, in one line.')]
    #[ResponseField('features[].group', 'string', 'The key of its group.', enum: ['players', 'servers', 'shop', 'community', 'ai', 'hosting'])]
    #[ResponseField('features[].enabled', 'boolean', 'Whether its own switch is on.')]
    #[ResponseField('features[].active', 'boolean', 'Whether it is in effect: its switch and those of every feature it requires are on.')]
    #[ResponseField('features[].default', 'boolean', 'Whether it is on while it was never switched.')]
    #[ResponseField('features[].requires', 'string', 'The key of a feature it needs; null when none.', nullable: true)]
    #[ResponseField('features[].reuses_setting', 'boolean', 'Whether the switch is a setting the feature already had (for example the store or sign-up switch), which stays the same value here and on its own settings page.')]
    #[ResponseField('features[].locked', 'boolean', 'Whether the environment sets the switch on a panel that reads its settings from the environment only; it cannot be changed here.')]
    #[ResponseField('features[].off_warning', 'string', 'What switching it off does to live data, which the admin confirms first; null when nothing needs confirming.', nullable: true)]
    #[ScribeResponse(self::EXAMPLE, description: 'Panel features returned.')]
    public function index(GetSettingsRequest $request): JsonResponse
    {
        return new JsonResponse($this->payload());
    }

    #[Endpoint('Update panel features', 'Switches the given features on or off; features left out keep their switch, and a switch the environment sets is left alone. A switch that is a setting the feature already had (the store, sign-up, AI...) is that same setting. Returns every feature as the GET endpoint does.')]
    #[BodyParam('switches', 'object[]', 'The switches to change.', required: true, example: [['key' => 'shop', 'enabled' => true]])]
    #[BodyParam('switches[].key', 'string', 'The feature key.', required: true, example: 'shop')]
    #[BodyParam('switches[].enabled', 'boolean', 'Whether the feature is on.', required: true, example: true)]
    #[ResponseField('groups', 'object[]', 'The groups in the order they are shown.')]
    #[ResponseField('groups[].key', 'string', 'The group key.', enum: ['players', 'servers', 'shop', 'community', 'ai', 'hosting'])]
    #[ResponseField('groups[].label', 'string', 'The group name.')]
    #[ResponseField('features', 'object[]', 'Every feature, in the order they are shown within their group.')]
    #[ResponseField('features[].key', 'string', 'The feature key, as `feature:<key>` route middleware names it.')]
    #[ResponseField('features[].label', 'string', 'The feature name.')]
    #[ResponseField('features[].description', 'string', 'What the feature does, in one line.')]
    #[ResponseField('features[].group', 'string', 'The key of its group.', enum: ['players', 'servers', 'shop', 'community', 'ai', 'hosting'])]
    #[ResponseField('features[].enabled', 'boolean', 'Whether its own switch is on.')]
    #[ResponseField('features[].active', 'boolean', 'Whether it is in effect: its switch and those of every feature it requires are on.')]
    #[ResponseField('features[].default', 'boolean', 'Whether it is on while it was never switched.')]
    #[ResponseField('features[].requires', 'string', 'The key of a feature it needs; null when none.', nullable: true)]
    #[ResponseField('features[].reuses_setting', 'boolean', 'Whether the switch is a setting the feature already had (for example the store or sign-up switch), which stays the same value here and on its own settings page.')]
    #[ResponseField('features[].locked', 'boolean', 'Whether the environment sets the switch on a panel that reads its settings from the environment only; it cannot be changed here.')]
    #[ResponseField('features[].off_warning', 'string', 'What switching it off does to live data, which the admin confirms first; null when nothing needs confirming.', nullable: true)]
    #[ScribeResponse(self::EXAMPLE, description: 'Panel features updated.')]
    public function update(UpdateFeaturesRequest $request): JsonResponse
    {
        $switches = $request->switches();

        foreach ($this->features->store($switches) as $key) {
            Activity::event('admin:feature.update')
                ->property('feature', FeatureRegistry::get($key)->label)
                ->property('state', $switches[$key] ? 'on' : 'off')
                ->log();
        }

        return new JsonResponse($this->payload());
    }

    /**
     * @return array{groups: list<array{key: string, label: string}>, features: list<array{key: string, label: string, description: string, group: string, enabled: bool, active: bool, default: bool, requires: string|null, reuses_setting: bool, locked: bool, off_warning: string|null}>}
     */
    private function payload(): array
    {
        $features = [];
        foreach (FeatureRegistry::all() as $definition) {
            $features[] = [
                'key' => $definition->key,
                'label' => $definition->label,
                'description' => $definition->description,
                'group' => $definition->group->value,
                'enabled' => $this->features->switchedOn($definition),
                'active' => $this->features->enabled($definition->key),
                'default' => $definition->default,
                'requires' => $definition->requires,
                'reuses_setting' => $definition->reusesSetting(),
                'locked' => $this->features->locked($definition),
                'off_warning' => $definition->offWarning,
            ];
        }

        return [
            'groups' => array_map(fn (FeatureGroup $group): array => ['key' => $group->value, 'label' => $group->label()], FeatureGroup::cases()),
            'features' => $features,
        ];
    }
}
