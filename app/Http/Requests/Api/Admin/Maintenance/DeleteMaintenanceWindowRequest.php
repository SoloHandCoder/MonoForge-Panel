<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Admin\Maintenance;

use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Admin\AdminApiRequest;

class DeleteMaintenanceWindowRequest extends AdminApiRequest
{
    public function permissions(): array
    {
        return [Permissions::AdminAnnouncementsDelete];
    }
}
