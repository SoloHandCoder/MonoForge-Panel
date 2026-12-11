import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { invalidateGeneratedOperations, resourceMutationMessages } from '@/api/mutationUtils';
import { MAX_PER_PAGE } from '@/api/pagination';
import {
    adminCreateMaintenanceWindowMutation,
    adminDeleteMaintenanceWindowMutation,
    adminEndMaintenanceWindowMutation,
    adminListMaintenanceWindowsOptions,
    adminUpdateMaintenanceWindowMutation,
} from '@/api/generated/@tanstack/react-query.gen';
import type {
    AdminCreateMaintenanceWindowData,
    AdminDeleteMaintenanceWindowData,
    AdminEndMaintenanceWindowData,
    AdminMaintenanceWindowResource,
    AdminUpdateMaintenanceWindowData,
    Options,
} from '@/api/generated';
import { notifyHttpError } from '@/plugins/notifications';

export type AdminMaintenanceWindow = AdminMaintenanceWindowResource;
export type AdminMaintenanceWindowValues = AdminCreateMaintenanceWindowData['body'];
export type MaintenanceScope = AdminMaintenanceWindowValues['scope'];
export type MaintenanceStatus = AdminMaintenanceWindow['attributes']['status'];

export const createAdminMaintenanceWindowInput = (
    values: AdminMaintenanceWindowValues
): Options<AdminCreateMaintenanceWindowData> => ({ body: values });

export const updateAdminMaintenanceWindowInput = (
    id: number,
    values: AdminMaintenanceWindowValues
): Options<AdminUpdateMaintenanceWindowData> => ({ path: { maintenance_id: id }, body: values });

export const endAdminMaintenanceWindowInput = (id: number, title?: string): Options<AdminEndMaintenanceWindowData> => ({
    path: { maintenance_id: id },
    meta: title ? { name: title } : undefined,
});

export const deleteAdminMaintenanceWindowInput = (
    id: number,
    title?: string
): Options<AdminDeleteMaintenanceWindowData> => ({
    path: { maintenance_id: id },
    meta: title ? { name: title } : undefined,
});

/** Windows are few, so the page lists the latest hundred on one page. */
export const adminMaintenanceWindowsQueryOptions = () =>
    adminListMaintenanceWindowsOptions({ query: { per_page: MAX_PER_PAGE } });

export const useAdminMaintenanceWindows = () => useQuery(adminMaintenanceWindowsQueryOptions());

// The panel's own notice feed and the status page show the windows too, so a change refreshes them.
const maintenanceOperations = ['adminListMaintenanceWindows', 'clientListNotices', 'apiGetPublicStatus'];

/** Refreshes what shows the windows and says what happened. */
const useMaintenanceSuccess = (action: 'create' | 'update' | 'delete') => {
    const queryClient = useQueryClient();

    return async (name?: string) => {
        await invalidateGeneratedOperations(queryClient, maintenanceOperations);
        const messages = resourceMutationMessages('maintenance window', action, name);

        toast.success(messages.success.title, { description: messages.success.description });
    };
};

const errorTitle = (action: 'create' | 'update' | 'delete') =>
    resourceMutationMessages('maintenance window', action).errorTitle;

export const useCreateAdminMaintenanceWindow = () => {
    const onSuccess = useMaintenanceSuccess('create');

    return useMutation({
        ...adminCreateMaintenanceWindowMutation(),
        onSuccess: (window) => onSuccess(window.attributes.title),
        onError: (error) => notifyHttpError(error, errorTitle('create')),
    });
};

export const useUpdateAdminMaintenanceWindow = () => {
    const onSuccess = useMaintenanceSuccess('update');

    return useMutation({
        ...adminUpdateMaintenanceWindowMutation(),
        onSuccess: (window) => onSuccess(window.attributes.title),
        onError: (error) => notifyHttpError(error, errorTitle('update')),
    });
};

/** Ends a window now: one under way ends, a planned one is called off. */
export const useEndAdminMaintenanceWindow = () => {
    const queryClient = useQueryClient();

    return useMutation({
        ...adminEndMaintenanceWindowMutation(),
        onSuccess: async (window) => {
            await invalidateGeneratedOperations(queryClient, maintenanceOperations);
            toast.success('Maintenance ended', { description: `${window.attributes.title} has ended.` });
        },
        onError: (error) => notifyHttpError(error, 'Unable to end maintenance window'),
    });
};

export const useDeleteAdminMaintenanceWindow = () => {
    const onSuccess = useMaintenanceSuccess('delete');

    return useMutation({
        ...adminDeleteMaintenanceWindowMutation(),
        onSuccess: (_data, variables) => onSuccess(variables.meta?.name),
        onError: (error) => notifyHttpError(error, errorTitle('delete')),
    });
};
