<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Admin\Maintenance;

use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Admin\AdminApiRequest;
use Pterodactyl\Models\MaintenanceWindow;

class StoreMaintenanceWindowRequest extends AdminApiRequest
{
    /** The longest window, so a typo in the year does not keep a banner up for good. */
    public const int MAX_DAYS = 14;

    public function permissions(): array
    {
        return [Permissions::AdminAnnouncementsCreate];
    }

    /**
     * A window needs a start and an end after it that has not passed, and the nodes it takes down
     * unless it is panel-wide.
     *
     * @return ValidationRules
     */
    public function rules(): array
    {
        $nodes = $this->input('scope') === MaintenanceWindow::SCOPE_NODES;

        return [
            'title' => ['required', 'string', 'max:191'],
            'message' => ['required', 'string', 'max:2000'],
            'scope' => ['required', 'string', Rule::in(MaintenanceWindow::SCOPES)],
            'nodes' => $nodes ? ['required', 'array', 'min:1', 'max:100'] : ['sometimes', 'array'],
            'nodes.*' => ['integer', 'distinct', 'exists:nodes,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at', 'after:now'],
            'in_game_warnings' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                ['starts_at' => $starts, 'ends_at' => $ends] = $this->windowAttributes();
                if ($starts->diffInDays($ends, true) > self::MAX_DAYS) {
                    $validator->errors()->add('ends_at', sprintf('A maintenance window lasts at most %d days.', self::MAX_DAYS));
                }
            },
        ];
    }

    /**
     * @return array{title: string, message: string, scope: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable, in_game_warnings: bool}
     */
    public function windowAttributes(): array
    {
        return [
            'title' => $this->string('title')->trim()->toString(),
            'message' => $this->string('message')->trim()->toString(),
            'scope' => $this->string('scope')->toString(),
            'starts_at' => CarbonImmutable::parse($this->string('starts_at')->toString()),
            'ends_at' => CarbonImmutable::parse($this->string('ends_at')->toString()),
            'in_game_warnings' => $this->boolean('in_game_warnings'),
        ];
    }

    /**
     * The nodes the window takes down: none for a panel-wide one.
     *
     * @return list<int>
     */
    public function nodeIds(): array
    {
        $nodes = $this->input('nodes');
        if ($this->input('scope') !== MaintenanceWindow::SCOPE_NODES || ! is_array($nodes)) {
            return [];
        }

        return array_values(array_unique(array_map(intval(...), array_filter($nodes, is_numeric(...)))));
    }
}
