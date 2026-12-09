// The admin Shop → Gifts tab (the token-gifts feature), through the generated client.
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    adminGetGiftSettingsOptions,
    adminListGiftsOptions,
    adminUpdateGiftSettingsMutation,
} from '@/api/generated/@tanstack/react-query.gen';
import type { AdminGetGiftSettingsResponseBody, AdminListGiftsResponseBody } from '@/api/generated';
import { invalidateGeneratedOperations } from '@/api/mutationUtils';
import { notifyHttpError } from '@/plugins/notifications';

export type GiftSettings = AdminGetGiftSettingsResponseBody;

export type GiftLog = AdminListGiftsResponseBody;

export type AdminGift = GiftLog['data'][number];

export const useGiftSettings = () => useQuery(adminGetGiftSettingsOptions());

export const useSaveGiftSettings = () => {
    const queryClient = useQueryClient();

    return useMutation({
        ...adminUpdateGiftSettingsMutation(),
        onSuccess: () => {
            toast.success('Gift settings saved');
        },
        onSettled: () => invalidateGeneratedOperations(queryClient, ['adminGetGiftSettings']),
        onError: (error) => notifyHttpError(error, 'Unable to save the gift settings'),
    });
};

export const useAdminGifts = (page: number) =>
    useQuery({ ...adminListGiftsOptions({ query: { page } }), placeholderData: keepPreviousData });
