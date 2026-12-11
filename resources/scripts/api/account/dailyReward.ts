import { queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { formatTokens, walletQueryKey } from '@/api/account/wallet/queries';
import { clientGetDailyReward } from '@/api/generated';
import { clientClaimDailyRewardMutation } from '@/api/generated/@tanstack/react-query.gen';
import { notifyHttpError } from '@/plugins/notifications';

/** Today's daily reward of the signed-in player (GET /api/client/account/daily-reward). */
export interface DailyRewardStatus {
    /** The tokens every claim gives. */
    tokens: number;
    /** Every this many days in a row, a claim also gives the streak bonus. */
    streak_days: number;
    streak_bonus_tokens: number;
    /** Days in a row claimed up to today or yesterday; 0 once a day was missed. */
    streak: number;
    claimed_today: boolean;
    can_claim: boolean;
    /** Why today's reward cannot be claimed; null when it can or was claimed. */
    reason: string | null;
    next: { streak_day: number; tokens: number; bonus: boolean };
    /** When the next calendar day starts in the panel's timezone. */
    resets_at: string;
}

/** What a claim gave (POST /api/client/account/daily-reward). */
export interface DailyRewardClaim {
    tokens: number;
    bonus_tokens: number;
    streak: number;
    balance: number;
}

export const dailyRewardQueryKey = ['account', 'daily-reward'] as const;

// The generated response types mark every field optional (they come from examples), so the payload is
// read through the exact shapes above.
export const dailyRewardQueryOptions = () =>
    queryOptions({
        queryKey: dailyRewardQueryKey,
        queryFn: async ({ signal }): Promise<DailyRewardStatus> =>
            (await clientGetDailyReward({ signal })).data as DailyRewardStatus,
        staleTime: 60_000,
    });

/** The daily reward, read only while `enabled` (the feature is on). */
export const useDailyReward = (enabled = true) => useQuery({ ...dailyRewardQueryOptions(), enabled });

/** The toast after a claim: the tokens, and the streak bonus when there was one. */
export const claimedMessage = ({ tokens, bonus_tokens: bonus, streak }: DailyRewardClaim): string =>
    bonus > 0
        ? `${formatTokens(tokens + bonus)} tokens with a streak bonus of ${formatTokens(bonus)} for ${streak} days in a row.`
        : `${formatTokens(tokens)} tokens were added to your wallet.`;

/** Claims today's reward and refreshes the reward, the balance and the history. */
export const useClaimDailyReward = () => {
    const queryClient = useQueryClient();

    return useMutation({
        ...clientClaimDailyRewardMutation(),
        onSuccess: (data) => {
            toast.success('Daily reward claimed', { description: claimedMessage(data as DailyRewardClaim) });
        },
        onSettled: async () => {
            await Promise.all([
                queryClient.invalidateQueries({ queryKey: dailyRewardQueryKey }),
                queryClient.invalidateQueries({ queryKey: walletQueryKey }),
            ]);
        },
        onError: (error) => notifyHttpError(error, 'Unable to claim the daily reward'),
    });
};
