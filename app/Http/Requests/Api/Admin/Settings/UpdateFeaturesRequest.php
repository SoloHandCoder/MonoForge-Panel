<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Admin\Settings;

use Illuminate\Validation\Rule;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Admin\AdminApiRequest;
use Pterodactyl\Services\Features\FeatureRegistry;

class UpdateFeaturesRequest extends AdminApiRequest
{
    public function permissions(): array
    {
        return [Permissions::AdminSettingsUpdate];
    }

    /**
     * The switches to change; features left out keep theirs.
     *
     * @return ValidationRules
     */
    public function rules(): array
    {
        return [
            'switches' => ['required', 'array', 'min:1', 'max:'.count(FeatureRegistry::keys())],
            'switches.*' => ['required', 'array:key,enabled'],
            'switches.*.key' => ['required', 'string', 'distinct', Rule::in(FeatureRegistry::keys())],
            'switches.*.enabled' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, bool>
     */
    public function switches(): array
    {
        $switches = [];
        foreach ($this->array('switches') as $feature) {
            if (is_array($feature) && is_string($feature['key'] ?? null)) {
                $switches[$feature['key']] = filter_var($feature['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $switches;
    }
}
