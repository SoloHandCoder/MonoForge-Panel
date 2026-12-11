<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Admin\Maintenance;

use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Admin\AdminApiRequest;

/** Maintenance windows are announcements with a schedule, so they share the announcement permissions. */
class GetMaintenanceWindowsRequest extends AdminApiRequest
{
    public function permissions(): array
    {
        return [Permissions::AdminAnnouncementsRead];
    }
}
