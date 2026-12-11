import { getCoreRowModel, useReactTable, type ColumnDef } from '@tanstack/react-table';
import { Square, Wrench } from 'lucide-react';
import { httpErrorToHuman } from '@/api/http';
import {
    deleteAdminMaintenanceWindowInput,
    endAdminMaintenanceWindowInput,
    useAdminMaintenanceWindows,
    useDeleteAdminMaintenanceWindow,
    useEndAdminMaintenanceWindow,
    type AdminMaintenanceWindow,
} from '@/api/admin/maintenance/queries';
import AdminContentBlock from '@/components/admin/AdminContentBlock';
import AdminListEmpty from '@/components/admin/AdminListEmpty';
import FeatureOffNotice from '@/components/admin/FeatureOffNotice';
import MaintenanceFormDialog from '@/components/admin/maintenance/MaintenanceFormDialog';
import { statusLabels, statusTones } from '@/components/admin/maintenance/maintenanceForm';
import Badge from '@/components/elements/Badge';
import { Dialog } from '@/components/elements/dialog';
import { NewButton } from '@/components/elements/NewButton';
import { ServerError } from '@/components/elements/ScreenBlock';
import Spinner from '@/components/elements/Spinner';
import DataTable from '@/components/elements/table/DataTable';
import {
    actionsColumn,
    DeleteAction,
    EditAction,
    RowActionButton,
    RowActions,
} from '@/components/elements/table/RowActions';
import { formatDate } from '@/lib/dates';

const emptyWindows: AdminMaintenanceWindow[] = [];
// The list has no filter to clear.
const noop = () => {};

function PlanMaintenanceButton() {
    return (
        <Dialog.Trigger trigger={({ onClick }) => <NewButton onClick={onClick}>Plan maintenance</NewButton>}>
            {({ open, onClose }) => <MaintenanceFormDialog open={open} onClose={onClose} />}
        </Dialog.Trigger>
    );
}

const scheduleLabel = ({ starts_at: startsAt, ends_at: endsAt }: AdminMaintenanceWindow['attributes']): string =>
    `${formatDate(startsAt, 'MMM D, HH:mm')} to ${formatDate(endsAt, 'MMM D, HH:mm')}`;

const affectsLabel = ({ scope, nodes }: AdminMaintenanceWindow['attributes']): string =>
    scope === 'panel' ? 'Whole panel' : nodes.map((node) => node.name).join(', ');

function MaintenanceActionsCell({ maintenance }: { maintenance: AdminMaintenanceWindow }) {
    const remove = useDeleteAdminMaintenanceWindow();
    const end = useEndAdminMaintenanceWindow();
    const { id, title, status } = maintenance.attributes;

    return (
        <RowActions>
            {status !== 'ended' && (
                <>
                    <Dialog.Trigger
                        trigger={({ onClick }) => <EditAction aria-label={`Edit ${title}`} onClick={onClick} />}
                    >
                        {({ open, onClose }) => (
                            <MaintenanceFormDialog maintenance={maintenance} open={open} onClose={onClose} />
                        )}
                    </Dialog.Trigger>
                    <Dialog.ConfirmTrigger
                        title={status === 'planned' ? 'Call off maintenance' : 'End maintenance'}
                        confirm={status === 'planned' ? 'Call it off' : 'End now'}
                        onConfirmed={async (_event, close) => {
                            try {
                                await end.mutateAsync(endAdminMaintenanceWindowInput(id, title));
                                close();
                            } catch {
                                // Error toast is handled by the mutation.
                            }
                        }}
                        trigger={({ onClick }) => (
                            <RowActionButton
                                icon={Square}
                                label={status === 'planned' ? 'Call off' : 'End now'}
                                aria-label={status === 'planned' ? `Call off ${title}` : `End ${title} now`}
                                onClick={onClick}
                            />
                        )}
                    >
                        <p className='text-sm leading-relaxed text-muted-foreground'>
                            <strong className='text-foreground'>{title}</strong> ends now: its banner and status page
                            entry go away and no more in-game warnings are sent. It stays in this list.
                        </p>
                    </Dialog.ConfirmTrigger>
                </>
            )}
            <Dialog.ConfirmTrigger
                title='Delete maintenance'
                confirm='Delete maintenance'
                onConfirmed={async (_event, close) => {
                    try {
                        await remove.mutateAsync(deleteAdminMaintenanceWindowInput(id, title));
                        close();
                    } catch {
                        // Error toast is handled by the mutation.
                    }
                }}
                trigger={({ onClick }) => <DeleteAction aria-label={`Delete ${title}`} onClick={onClick} />}
            >
                <p className='text-sm leading-relaxed text-muted-foreground'>
                    This permanently deletes <strong className='text-foreground'>{title}</strong> and stops showing it
                    to players.
                </p>
            </Dialog.ConfirmTrigger>
        </RowActions>
    );
}

const columns = [
    {
        id: 'title',
        header: 'Maintenance',
        cell: ({ row }) => (
            <div className='min-w-0'>
                <p className='truncate font-medium text-foreground'>{row.original.attributes.title}</p>
                <p className='truncate text-xs text-muted-foreground'>{affectsLabel(row.original.attributes)}</p>
            </div>
        ),
        meta: { headerClassName: 'w-auto', cellClassName: 'w-auto' },
    },
    {
        id: 'status',
        header: 'Status',
        cell: ({ row }) => (
            <Badge tone={statusTones[row.original.attributes.status]} variant='soft' size='sm'>
                {statusLabels[row.original.attributes.status]}
            </Badge>
        ),
        meta: { headerClassName: 'w-28', cellClassName: 'w-28' },
    },
    {
        id: 'schedule',
        header: 'Schedule',
        cell: ({ row }) => (
            <span className='text-xs text-muted-foreground tabular-nums'>{scheduleLabel(row.original.attributes)}</span>
        ),
        meta: { headerClassName: 'hidden w-64 @xl:table-cell', cellClassName: 'hidden w-64 @xl:table-cell' },
    },
    actionsColumn<AdminMaintenanceWindow>(3, (maintenance) => <MaintenanceActionsCell maintenance={maintenance} />),
] satisfies ColumnDef<AdminMaintenanceWindow>[];

/**
 * Admin > Maintenance: plan a window for the whole panel or some nodes. Affected players see a
 * countdown banner from 24 hours before, the status page lists it, and running servers can be
 * warned in game. A window ends by itself; ending it early or calling it off keeps it listed.
 */
export default function MaintenanceContainer() {
    const { data, error, isFetching, refetch } = useAdminMaintenanceWindows();
    const table = useReactTable({
        data: data?.data ?? emptyWindows,
        columns,
        getCoreRowModel: getCoreRowModel(),
        getRowId: (maintenance) => String(maintenance.attributes.id),
    });

    if (error) {
        return <ServerError message={httpErrorToHuman(error)} onRetry={() => refetch()} />;
    }

    return (
        <AdminContentBlock
            title='Admin · Maintenance'
            heading='Maintenance'
            description='Plan downtime: a countdown banner for the affected players, the status page, and optional in-game warnings.'
        >
            <FeatureOffNotice feature='maintenance-notices' />
            <div className='mb-3 flex justify-end'>
                <PlanMaintenanceButton />
            </div>
            {data ? (
                <DataTable
                    table={table}
                    tableClassName='table-fixed'
                    isFetching={isFetching}
                    emptyState={
                        <AdminListEmpty
                            icon={Wrench}
                            noun='maintenance windows'
                            onClearFilter={noop}
                            description='Plan one to warn players before you take the panel or a node down.'
                            action={<PlanMaintenanceButton />}
                        />
                    }
                />
            ) : (
                <Spinner size='large' centered />
            )}
        </AdminContentBlock>
    );
}
