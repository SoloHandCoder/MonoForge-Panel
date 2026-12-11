// Gift tokens on the Wallet page (the token-gifts feature), through the generated client.
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { formatTokens, walletQueryKey } from '@/api/account/wallet/queries';
import { clientGetGiftsOptions, clientSendGiftMutation } from '@/api/generated/@tanstack/react-query.gen';
import type { ClientTokenGiftsAttributes } from '@/api/generated';
import { invalidateGeneratedOperations } from '@/api/mutationUtils';
import { notifyHttpError } from '@/plugins/notifications';

/** The gift limits, what the player sent in the last 24 hours, and their latest gifts. */
export type GiftOverview = ClientTokenGiftsAttributes;

export type RecentGift = GiftOverview['recent'][number];

export const useGifts = (enabled = true) =>
    useQuery({ ...clientGetGiftsOptions(), enabled, select: (data): GiftOverview => data.attributes });

/** Sends a gift, then refreshes the balance, the history and the gift overview. */
export const useSendGift = () => {
    const queryClient = useQueryClient();

    return useMutation({
        ...clientSendGiftMutation(),
        onSuccess: ({ attributes }) => {
            toast.success('Gift sent', {
                description: `${formatTokens(attributes.tokens)} tokens went to ${attributes.username}.`,
            });
        },
        onSettled: async () => {
            await Promise.all([
                queryClient.invalidateQueries({ queryKey: walletQueryKey }),
                invalidateGeneratedOperations(queryClient, ['clientGetGifts']),
            ]);
        },
        onError: (error) => notifyHttpError(error, 'Unable to send the gift'),
    });
};

export interface GiftDraft {
    username: string;
    tokens: string;
    message: string;
}

export type GiftProblems = Partial<Record<keyof GiftDraft, string>>;

/** Whole tokens typed into the amount field, or null. */
export const parseGiftTokens = (value: string): number | null => {
    const trimmed = value.trim();

    return /^\d{1,9}$/.test(trimmed) ? Number(trimmed) : null;
};

/** What is wrong with a gift before it is sent; the server checks everything again. */
export const validateGift = (draft: GiftDraft, limits: GiftOverview['limits'], balance: number): GiftProblems => {
    const problems: GiftProblems = {};
    const tokens = parseGiftTokens(draft.tokens);

    if (draft.username.trim() === '') {
        problems.username = 'Enter the username of the player.';
    }

    if (tokens === null || tokens < limits.min_tokens || tokens > limits.max_tokens) {
        problems.tokens = `A gift is ${formatTokens(limits.min_tokens)} to ${formatTokens(limits.max_tokens)} tokens.`;
    } else if (tokens > balance) {
        problems.tokens = `Your balance is ${formatTokens(balance)} tokens.`;
    }

    if (draft.message.length > limits.message_length) {
        problems.message = `At most ${limits.message_length} characters.`;
    }

    return problems;
};
