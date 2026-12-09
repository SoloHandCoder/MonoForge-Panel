import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { invalidateGeneratedOperations } from '@/api/mutationUtils';
import {
    clientGetServerCrashAlertsOptions,
    clientSendATestCrashAlertMutation,
    clientUpdateCrashAlertSettingsMutation,
    clientUpdateServerCrashAlertsMutation,
} from '@/api/generated/@tanstack/react-query.gen';
import type { ClientServerAlertsAttributes } from '@/api/generated';
import { notifyHttpError } from '@/plugins/notifications';

export type ServerAlertSettings = ClientServerAlertsAttributes;

/** Where the crash and downtime alerts of a server go; only its owner may ask. */
export const useServerAlerts = (uuid: string, enabled: boolean): ServerAlertSettings | null =>
    useQuery({
        ...clientGetServerCrashAlertsOptions({ path: { server_uuid: uuid } }),
        enabled,
        select: (resource) => resource.attributes,
    }).data ?? null;

const refresh = (queryClient: ReturnType<typeof useQueryClient>) =>
    invalidateGeneratedOperations(queryClient, ['clientGetServerCrashAlerts', 'clientGetCrashAlertSettings']);

/** Saves the Discord webhook URL; an empty string removes it. */
export const useUpdateServerAlerts = () => {
    const queryClient = useQueryClient();

    return useMutation({
        ...clientUpdateServerCrashAlertsMutation(),
        onSuccess: async (_, { body }) => {
            await refresh(queryClient);
            toast.success(body.discord_webhook === '' ? 'Discord webhook removed.' : 'Discord webhook saved.');
        },
        onError: (error) => notifyHttpError(error, 'Unable to save the Discord webhook'),
    });
};

/** Posts a test alert to the given webhook, or to the saved one. */
export const useTestServerAlert = () =>
    useMutation({
        ...clientSendATestCrashAlertMutation(),
        onSuccess: () => {
            toast.success('Test alert sent. Check your Discord channel.');
        },
        onError: (error) => notifyHttpError(error, 'The test alert was not delivered'),
    });

/** Turns the alert emails of all the user's servers on or off. */
export const useUpdateAlertEmails = () => {
    const queryClient = useQueryClient();

    return useMutation({
        ...clientUpdateCrashAlertSettingsMutation(),
        onSuccess: async (_, { body }) => {
            await refresh(queryClient);
            toast.success(body.email ? 'Crash alert emails turned on.' : 'Crash alert emails turned off.');
        },
        onError: (error) => notifyHttpError(error, 'Unable to change the alert emails'),
    });
};
