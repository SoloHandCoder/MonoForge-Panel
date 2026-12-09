<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Admin\Maintenance;

use Pterodactyl\Enum\Permissions;

class UpdateMaintenanceWindowRequest extends StoreMaintenanceWindowRequest
{
    public function permissions(): array
    {
        return [Permissions::AdminAnnouncementsUpdate];
    }
}
