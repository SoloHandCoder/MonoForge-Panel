import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    adminClearTheServerOfTheWeekMutation,
    adminFeatureAServerAsTheServerOfTheWeekMutation,
    adminGetTheServerOfTheWeekOptions,
    adminGetTheServerOfTheWeekQueryKey,
    apiGetTheServerOfTheWeekQueryKey,
} from '@/api/generated/@tanstack/react-query.gen';
import type { AdminGetTheServerOfTheWeekResponse } from '@/api/generated';
import { notifyHttpError } from '@/plugins/notifications';

export type AdminServerOfTheWeek = AdminGetTheServerOfTheWeekResponse;
export type AdminServerOfTheWeekPick = AdminServerOfTheWeek['history'][number];

export const useAdminServerOfTheWeek = () => useQuery(adminGetTheServerOfTheWeekOptions());

/** Refetches the admin view and the public slot after a pick or a clear. */
const useRefresh = () => {
    const queryClient = useQueryClient();

    return () =>
        Promise.all([
            queryClient.invalidateQueries({ queryKey: adminGetTheServerOfTheWeekQueryKey() }),
            queryClient.invalidateQueries({ queryKey: apiGetTheServerOfTheWeekQueryKey() }),
        ]);
};

/** Makes the server the server of the week until next Monday; its owner is told. */
export const useFeatureServerOfTheWeek = () => {
    const refresh = useRefresh();

    return useMutation({
        ...adminFeatureAServerAsTheServerOfTheWeekMutation(),
        onSuccess: async (pick) => {
            await refresh();
            toast.success(`${pick.name} is the server of the week.`);
        },
        onError: (error) => notifyHttpError(error, 'Unable to make this the server of the week'),
    });
};

export const featureServerOfTheWeekInput = (id: number) => ({ path: { server_admin_identifier: String(id) } });

/** Empties the featured slot until next Monday. */
export const useClearServerOfTheWeek = () => {
    const refresh = useRefresh();

    return useMutation({
        ...adminClearTheServerOfTheWeekMutation(),
        onSuccess: async () => {
            await refresh();
            toast.success('The server of the week was cleared.');
        },
        onError: (error) => notifyHttpError(error, 'Unable to clear the server of the week'),
    });
};
