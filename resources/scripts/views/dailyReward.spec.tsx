/** @vitest-environment jsdom */
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { AxiosAdapter } from 'axios';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import type { DailyRewardStatus } from '@/api/account/dailyReward';
import http from '@/api/http';
import type { FeatureKey } from '@/features';
import { createExtensionTestHost, renderView, type ExtensionTestHost } from '@/sdk/testing';
import { View } from '@/views/View';
import { dailyRewardDays } from './dailyReward';

let host: ExtensionTestHost | undefined;
let requests: string[];
let claimed: boolean;
const adapter = http.defaults.adapter;

const status = (): DailyRewardStatus => ({
    tokens: 10,
    streak_days: 7,
    streak_bonus_tokens: 50,
    streak: claimed ? 7 : 6,
    claimed_today: claimed,
    can_claim: !claimed,
    reason: null,
    next: claimed ? { streak_day: 1, tokens: 10, bonus: false } : { streak_day: 7, tokens: 60, bonus: true },
    resets_at: '2026-12-10T00:00:00+00:00',
});

beforeEach(() => {
    requests = [];
    claimed = false;
    http.defaults.adapter = (async (config) => {
        const request = `${(config.method ?? 'get').toUpperCase()} ${config.url ?? ''}`;

        requests.push(request);

        if (request === 'POST /api/client/account/daily-reward') {
            claimed = true;

            return {
                data: { tokens: 10, bonus_tokens: 50, streak: 7, balance: 160 },
                status: 200,
                statusText: 'OK',
                headers: {},
                config,
            };
        }

        return { data: status(), status: 200, statusText: 'OK', headers: {}, config };
    }) satisfies AxiosAdapter;
});

afterEach(() => {
    cleanup();
    host?.dispose();
    host = undefined;
    http.defaults.adapter = adapter;
});

async function renderReward(features: Partial<Record<FeatureKey, boolean>> = { 'daily-rewards': true }) {
    host = createExtensionTestHost({
        siteSettings: { name: 'Test panel', locale: 'en', recaptcha: { enabled: false, siteKey: '' }, features },
    });
    await act(async () => {
        render(<View name='dashboard.dailyReward' />, { wrapper: host!.Wrapper });
    });
}

describe('dailyRewardDays', () => {
    const base = { tokens: 10, streak_days: 4, streak_bonus_tokens: 25 };

    it('marks the days claimed before today and puts the bonus on the last day', () => {
        const days = dailyRewardDays({
            ...base,
            streak: 2,
            claimed_today: false,
            next: { streak_day: 3 },
        });

        expect(days.map((day) => [day.day, day.tokens, day.bonus, day.claimed, day.today])).toEqual([
            [1, 10, false, true, false],
            [2, 10, false, true, false],
            [3, 10, false, false, true],
            [4, 35, true, false, false],
        ]);
    });

    it('counts today as claimed once it is, and starts a new round after the bonus day', () => {
        expect(
            dailyRewardDays({ ...base, streak: 4, claimed_today: true, next: { streak_day: 1 } })
                .filter((day) => day.claimed)
                .map((day) => day.day)
        ).toEqual([1, 2, 3, 4]);
        expect(
            dailyRewardDays({ ...base, streak: 5, claimed_today: true, next: { streak_day: 2 } })
                .filter((day) => day.claimed)
                .map((day) => day.day)
        ).toEqual([1]);
    });

    it('has no bonus day without a bonus', () => {
        const days = dailyRewardDays({
            ...base,
            streak_bonus_tokens: 0,
            streak: 0,
            claimed_today: false,
            next: { streak_day: 1 },
        });

        expect(days.some((day) => day.bonus)).toBe(false);
    });
});

describe('dashboard.dailyReward', () => {
    it('claims the reward and then says to come back tomorrow', async () => {
        await renderReward();

        const button = await screen.findByRole('button', { name: 'Claim 60 tokens' });

        expect(screen.getByText('6 days in a row')).toBeVisible();
        expect(screen.getByRole('list', { name: 'Streak' }).children).toHaveLength(7);

        fireEvent.click(button);
        await waitFor(() => expect(screen.getByText(/Claimed today\. Come back tomorrow/)).toBeVisible());
        expect(requests).toContain('POST /api/client/account/daily-reward');
        expect(screen.queryByRole('button', { name: /^Claim/ })).not.toBeInTheDocument();
    });

    it('renders nothing and asks for nothing while daily rewards are off', async () => {
        await renderReward({ 'daily-rewards': false });

        expect(screen.queryByText('Daily reward')).not.toBeInTheDocument();
        expect(requests).toEqual([]);
    });
});

describe('classic dashboard.dailyReward', () => {
    it('says why the reward cannot be claimed and disables the button', () => {
        renderView('dashboard.dailyReward', { fixture: 'needsLink' });

        expect(screen.getByText(/Link a Discord or Google account/)).toBeVisible();
        expect(screen.getByRole('button', { name: 'Claim 10 tokens' })).toBeDisabled();
    });

    it('names the bonus day and the claimed days for screen readers', () => {
        renderView('dashboard.dailyReward', { fixture: 'bonusDay' });

        expect(screen.getByRole('button', { name: 'Claim 60 tokens' })).toBeEnabled();
        expect(screen.getByLabelText('Day 7: 60 tokens with the streak bonus, today')).toBeInTheDocument();
        expect(screen.getByLabelText('Day 1: 10 tokens, claimed')).toBeInTheDocument();
    });

    it('shows loading, failure and nothing at all when unavailable', () => {
        renderView('dashboard.dailyReward', { fixture: 'failed' });
        expect(screen.getByText('The daily reward could not be loaded.')).toBeVisible();

        renderView('dashboard.dailyReward', { fixture: 'unavailable' });
        expect(screen.queryByText('Daily reward')).not.toBeInTheDocument();
    });
});
