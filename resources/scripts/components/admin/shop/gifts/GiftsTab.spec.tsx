/** @vitest-environment jsdom */
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { GiftLog, GiftSettings } from '@/api/admin/shop/gifts';
import GiftsTab, { giftLimitProblem } from './GiftsTab';

const settings: GiftSettings = {
    min_tokens: 10,
    max_tokens: 1000,
    daily_tokens: 2000,
    daily_gifts: 5,
    daily_received_tokens: 5000,
    min_account_age_days: 7,
    friends_only: false,
    block_same_network: true,
};

const log: GiftLog = {
    data: [
        {
            id: 1,
            sender: { id: 2, username: 'sam', email: 'sam@example.com' },
            recipient: { id: null, username: 'alex', email: null },
            tokens: 250,
            message: 'Happy birthday!',
            created_at: '2026-12-09T12:00:00+00:00',
        },
    ],
    meta: { current_page: 1, last_page: 1, total: 1 },
};

vi.mock('@/api/admin/shop/gifts', () => ({
    useGiftSettings: () => ({ data: settings, error: null, refetch: vi.fn() }),
    useSaveGiftSettings: () => ({ mutateAsync: vi.fn(), isPending: false }),
    useAdminGifts: () => ({ data: log, error: null, refetch: vi.fn() }),
}));

afterEach(cleanup);

describe('GiftsTab', () => {
    it('shows the limits and the gift log, naming deleted accounts', () => {
        render(<GiftsTab />);

        expect(screen.getByLabelText('Largest gift (tokens)')).toHaveValue('1000');
        expect(screen.getByText('Friends only')).toBeInTheDocument();
        expect(screen.getByText('sam@example.com')).toBeInTheDocument();
        expect(screen.getByText('Deleted account')).toBeInTheDocument();
        expect(screen.getByText('Happy birthday!')).toBeInTheDocument();
    });

    it('checks each limit is a whole number in range', () => {
        expect(giftLimitProblem(5, 1, 10)).toBeUndefined();
        expect(giftLimitProblem(null, 1, 10)).toBe('Between 1 and 10.');
        expect(giftLimitProblem(0, 1, 10)).toBe('Between 1 and 10.');
        expect(giftLimitProblem(1.5, 0, 10)).toBe('Between 0 and 10.');
    });
});
