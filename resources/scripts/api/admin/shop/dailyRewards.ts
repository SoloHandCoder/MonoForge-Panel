import { queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { adminGetDailyRewards } from '@/api/generated';
import { adminUpdateDailyRewardSettingsMutation } from '@/api/generated/@tanstack/react-query.gen';
import { notifyHttpError } from '@/plugins/notifications';

export interface DailyRewardSettings {
    /** The tokens every claim gives. */
    tokens: number;
    /** Every this many days in a row, the claim adds the bonus (2 to 60). */
    streak_days: number;
    /** 0 is no bonus. */
    streak_bonus_tokens: number;
    require_linked_account: boolean;
    require_customer: boolean;
}

export interface DailyRewardTotals {
    claims: number;
    tokens: number;
}

export interface DailyRewardClaimRow {
    id: number;
    user: { id: number; username: string } | null;
    claim_date: string;
    streak: number;
    tokens: number;
    bonus_tokens: number;
    created_at: string;
}

export interface AdminDailyRewards {
    settings: DailyRewardSettings;
    stats: { today: DailyRewardTotals; last_7_days: DailyRewardTotals; last_30_days: DailyRewardTotals };
    claims: DailyRewardClaimRow[];
}

/** The limits the API accepts. */
export const DAILY_REWARD_MAX_TOKENS = 1_000_000;
export const DAILY_REWARD_MIN_STREAK = 2;
export const DAILY_REWARD_MAX_STREAK = 60;

const dailyRewardsKey = ['admin', 'shop', 'daily-rewards'] as const;

// The generated response types mark every field optional (they come from examples), so the payload is
// read through the exact shapes above.
export const adminDailyRewardsQueryOptions = () =>
    queryOptions({
        queryKey: dailyRewardsKey,
        queryFn: async ({ signal }): Promise<AdminDailyRewards> =>
            (await adminGetDailyRewards({ signal })).data as AdminDailyRewards,
    });

export const useAdminDailyRewards = () => useQuery(adminDailyRewardsQueryOptions());

export const useUpdateDailyRewards = () => {
    const queryClient = useQueryClient();

    return useMutation({
        ...adminUpdateDailyRewardSettingsMutation(),
        onSuccess: async () => {
            await queryClient.invalidateQueries({ queryKey: dailyRewardsKey });
            toast.success('Daily rewards updated');
        },
        onError: (error) => notifyHttpError(error, 'Unable to update the daily rewards'),
    });
};
