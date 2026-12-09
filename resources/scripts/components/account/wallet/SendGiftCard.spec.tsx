/** @vitest-environment jsdom */
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import type { PropsWithChildren } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type * as Gifts from '@/api/account/wallet/gifts';
import { validateGift, type GiftOverview } from '@/api/account/wallet/gifts';
import SendGiftCard, { giftSummary } from './SendGiftCard';

const mocks = vi.hoisted(() => ({ useGifts: vi.fn(), mutate: vi.fn() }));

vi.mock('@/api/account/wallet/gifts', async (importOriginal) => ({
    ...(await importOriginal<typeof Gifts>()),
    useGifts: mocks.useGifts,
    useSendGift: () => ({ mutate: mocks.mutate, isPending: false }),
}));
vi.mock('@/api/account/friends/queries', () => ({
    useFriends: () => ({ data: { attributes: { friends: [{ uuid: 'f1', username: 'alex' }] } } }),
}));

afterEach(() => {
    cleanup();
    vi.clearAllMocks();
});

const overview: GiftOverview = {
    limits: {
        min_tokens: 10,
        max_tokens: 1000,
        daily_tokens: 2000,
        daily_gifts: 5,
        friends_only: false,
        message_length: 140,
    },
    usage: { sent_tokens: 250, sent_gifts: 1, remaining_tokens: 1750, remaining_gifts: 4 },
    can_send: true,
    problem: null,
    balance: 600,
    recent: [
        {
            id: 2,
            direction: 'received',
            username: 'sam',
            tokens: 40,
            message: 'Thanks!',
            created_at: '2026-12-09T12:00:00+00:00',
        },
        {
            id: 1,
            direction: 'sent',
            username: 'alex',
            tokens: 250,
            message: null,
            created_at: '2026-12-08T12:00:00+00:00',
        },
    ],
};

const wrapper = ({ children }: PropsWithChildren) => (
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        {children}
    </QueryClientProvider>
);

const renderCard = (data: GiftOverview = overview) => {
    mocks.useGifts.mockReturnValue({ data, error: null, refetch: vi.fn() });

    return render(<SendGiftCard />, { wrapper });
};

describe('SendGiftCard', () => {
    it('lists the latest gifts both ways with their messages', () => {
        renderCard();

        expect(screen.getByText('Received 40 tokens from sam')).toBeInTheDocument();
        expect(screen.getByText('Sent 250 tokens to alex')).toBeInTheDocument();
        expect(screen.getByText(/Thanks!/)).toBeInTheDocument();
        expect(screen.getByText('You can send 1,750 more tokens in the next 24 hours.')).toBeInTheDocument();
    });

    it('checks the gift before asking to confirm it', () => {
        renderCard();

        fireEvent.change(screen.getByLabelText('Tokens'), { target: { value: '700' } });
        fireEvent.click(screen.getByRole('button', { name: 'Send gift' }));

        expect(screen.getByText('Enter the username of the player.')).toBeInTheDocument();
        expect(screen.getByText('Your balance is 600 tokens.')).toBeInTheDocument();
        expect(mocks.mutate).not.toHaveBeenCalled();
    });

    it('sends the gift once it is confirmed, with one idempotency key', () => {
        renderCard();

        fireEvent.change(screen.getByLabelText('Player'), { target: { value: ' alex ' } });
        fireEvent.change(screen.getByLabelText('Tokens'), { target: { value: '250' } });
        fireEvent.change(screen.getByLabelText('Message (optional)'), { target: { value: 'Have fun' } });
        fireEvent.click(screen.getByRole('button', { name: 'Send gift' }));

        expect(screen.getByText(/250 tokens go from your wallet to alex/)).toBeInTheDocument();

        fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Send gift' }));

        expect(mocks.mutate).toHaveBeenCalledTimes(1);
        expect(mocks.mutate.mock.calls[0][0]).toEqual({
            body: { username: 'alex', tokens: 250, message: 'Have fun', idempotency_key: expect.any(String) },
        });
    });

    it('explains when the account cannot send gifts yet', () => {
        renderCard({ ...overview, can_send: false, problem: 'Accounts can send gifts once they are 7 days old.' });

        expect(screen.getByText('Accounts can send gifts once they are 7 days old.')).toBeInTheDocument();
        expect(screen.queryByLabelText('Tokens')).not.toBeInTheDocument();
    });
});

describe('validateGift', () => {
    const { limits } = overview;

    it('accepts a gift inside the limits and the balance', () => {
        expect(validateGift({ username: 'alex', tokens: '100', message: '' }, limits, 600)).toEqual({});
    });

    it('refuses amounts outside the limits, fractions and long messages', () => {
        expect(validateGift({ username: 'alex', tokens: '5', message: '' }, limits, 600).tokens).toBe(
            'A gift is 10 to 1,000 tokens.'
        );
        expect(validateGift({ username: 'alex', tokens: '1.5', message: '' }, limits, 600).tokens).toBeDefined();
        expect(validateGift({ username: 'alex', tokens: '50', message: 'a'.repeat(141) }, limits, 600).message).toBe(
            'At most 140 characters.'
        );
    });

    it('words a gift from either side', () => {
        expect(giftSummary(overview.recent[1])).toBe('Sent 250 tokens to alex');
    });
});
