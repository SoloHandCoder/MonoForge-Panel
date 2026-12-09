/** @vitest-environment jsdom */

import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { AdminServerPageDiscovery } from '@/api/admin/servers/pageDiscovery';
import type * as WeeklyQueries from '@/api/admin/servers/serverOfTheWeek';
import type { AdminServerOfTheWeek, AdminServerOfTheWeekPick } from '@/api/admin/servers/serverOfTheWeek';
import ServerOfTheWeekCard from './ServerOfTheWeekCard';

const state = vi.hoisted(() => ({
    weekly: undefined as AdminServerOfTheWeek | undefined,
    listed: true,
    featureOn: true,
    feature: vi.fn(),
    clear: vi.fn(),
}));

vi.mock('@/api/admin/servers/serverOfTheWeek', async (importOriginal) => ({
    ...(await importOriginal<typeof WeeklyQueries>()),
    useAdminServerOfTheWeek: () => ({ data: state.weekly, isError: false }),
    useFeatureServerOfTheWeek: () => ({ mutate: state.feature, isPending: false }),
    useClearServerOfTheWeek: () => ({ mutate: state.clear, isPending: false }),
}));
vi.mock('@/api/admin/servers/pageDiscovery', () => ({
    useAdminServerPageDiscovery: () => ({
        data: { exists: true, listed: state.listed } as AdminServerPageDiscovery,
        isError: false,
    }),
}));
vi.mock('@/features', () => ({ useFeature: () => state.featureOn }));

const pick = (overrides: Partial<AdminServerOfTheWeekPick> = {}): AdminServerOfTheWeekPick => ({
    id: 12,
    server_id: 7,
    name: 'Castle Wars',
    slug: 'castle',
    url: 'https://panel.example.com/s/castle',
    week_start: '2026-12-07',
    source: 'auto',
    votes: 31,
    picked_by: null,
    ended_at: null,
    created_at: '2026-12-07T00:05:00+00:00',
    ...overrides,
});

afterEach(cleanup);
beforeEach(() => {
    vi.clearAllMocks();
    state.listed = true;
    state.featureOn = true;
    state.weekly = { week_start: '2026-12-07', current: pick(), history: [pick()] };
});

describe('server of the week card', () => {
    it('names the current pick and features this server instead', async () => {
        const user = userEvent.setup();

        render(<ServerOfTheWeekCard serverId={3} />);

        expect(
            screen.getByText(/The server of the week is Castle Wars \(\/s\/castle, picked from 31 votes\)/)
        ).toBeInTheDocument();
        expect(screen.getByText(/the week of 7 Dec 2026/)).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Make server of the week' }));
        expect(state.feature).toHaveBeenCalledWith({ path: { server_admin_identifier: '3' } });

        await user.click(screen.getByRole('button', { name: 'Clear this week' }));
        expect(state.clear).toHaveBeenCalled();
    });

    it('says when this server is the pick and cannot be featured twice', () => {
        state.weekly = {
            week_start: '2026-12-07',
            current: pick({ server_id: 3, source: 'admin', votes: null, picked_by: 'ada' }),
            history: [],
        };
        render(<ServerOfTheWeekCard serverId={3} />);

        expect(screen.getByText(/This server is the server of the week \(picked by ada\)/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Server of the week' })).toBeDisabled();
    });

    it('cannot feature a server whose page is not listed, or while the feature is off', () => {
        state.weekly = { week_start: '2026-12-07', current: null, history: [] };
        state.listed = false;
        const { unmount } = render(<ServerOfTheWeekCard serverId={3} />);

        expect(screen.getByText(/There is no server of the week right now/)).toBeInTheDocument();
        expect(screen.getByText(/Only a server whose public page is listed/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Make server of the week' })).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Clear this week' })).not.toBeInTheDocument();
        unmount();

        state.listed = true;
        state.featureOn = false;
        render(<ServerOfTheWeekCard serverId={3} />);
        expect(screen.getByRole('button', { name: 'Make server of the week' })).toBeDisabled();
    });
});
