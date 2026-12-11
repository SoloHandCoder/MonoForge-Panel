import { useMemo } from 'react';
import { useClaimDailyReward, useDailyReward, type DailyRewardStatus } from '@/api/account/dailyReward';
import { useFeature } from '@/features';
import { implementViews } from './registry';

/** One day of the streak's cycle; the last one adds the bonus. */
export interface DailyRewardDay {
    /** 1 to `streakDays`. */
    readonly day: number;
    /** The tokens that day gives, the bonus included. */
    readonly tokens: number;
    readonly bonus: boolean;
    /** Claimed in the current streak. */
    readonly claimed: boolean;
    /** The day today's claim is (or was). */
    readonly today: boolean;
}

/** Free tokens once a day with a streak bonus, on the dashboard and the wallet page. */
export interface DailyRewardModel {
    /** Daily rewards are switched on; the view renders nothing otherwise. */
    readonly available: boolean;
    /** The first answer has not arrived yet. */
    readonly loading: boolean;
    /** The reward could not be loaded. */
    readonly failed: boolean;
    /** The tokens every claim gives. */
    readonly tokens: number;
    /** Every this many days in a row, the claim adds the bonus. */
    readonly streakDays: number;
    readonly streakBonus: number;
    /** Days in a row claimed, up to today or yesterday; 0 once a day was missed. */
    readonly streak: number;
    readonly claimedToday: boolean;
    /** Today's reward can be claimed now. */
    readonly canClaim: boolean;
    /** Why today's reward cannot be claimed (for example a Discord or Google account must be linked). */
    readonly reason: string | null;
    /** The tokens of the next claim (today's, or tomorrow's once today's was claimed), the bonus included. */
    readonly nextTokens: number;
    readonly nextIsBonus: boolean;
    /** When a new reward can be claimed (the next calendar day in the panel's timezone). */
    readonly resetsAt: Date | null;
    /** The days of the current streak cycle. */
    readonly days: readonly DailyRewardDay[];
    /** A claim is on its way. */
    readonly claiming: boolean;
    readonly claim: () => void;
}

declare module './registry' {
    interface ViewModels {
        'dashboard.dailyReward': DailyRewardModel;
    }
}

/** What the streak track is drawn from, as GET /api/client/account/daily-reward answers. */
export interface DailyRewardDaysInput {
    readonly tokens: number;
    readonly streak_days: number;
    readonly streak_bonus_tokens: number;
    readonly streak: number;
    readonly claimed_today: boolean;
    readonly next: { readonly streak_day: number };
}

/** The days of the current cycle of the streak, marked claimed up to today. */
export function dailyRewardDays(status: DailyRewardDaysInput): DailyRewardDay[] {
    const length = Math.max(1, status.streak_days);
    // Today's place in the cycle: the claimed day, or the day the next claim is.
    const today = status.claimed_today ? ((Math.max(1, status.streak) - 1) % length) + 1 : status.next.streak_day;

    return Array.from({ length }, (_, index) => {
        const day = index + 1;
        const bonus = day === length && status.streak_bonus_tokens > 0;

        return {
            day,
            tokens: status.tokens + (bonus ? status.streak_bonus_tokens : 0),
            bonus,
            claimed: day < today || (day === today && status.claimed_today),
            today: day === today,
        };
    });
}

type StatusParts = Omit<DailyRewardModel, 'available' | 'loading' | 'failed' | 'claiming' | 'claim'>;

/** The model's parts that come from the API's answer. */
function fromStatus(status: DailyRewardStatus): StatusParts {
    return {
        tokens: status.tokens,
        streakDays: status.streak_days,
        streakBonus: status.streak_bonus_tokens,
        streak: status.streak,
        claimedToday: status.claimed_today,
        canClaim: status.can_claim,
        reason: status.reason,
        nextTokens: status.next.tokens,
        nextIsBonus: status.next.bonus,
        resetsAt: new Date(status.resets_at),
        days: dailyRewardDays(status),
    };
}

const EMPTY: StatusParts = {
    tokens: 0,
    streakDays: 0,
    streakBonus: 0,
    streak: 0,
    claimedToday: false,
    canClaim: false,
    reason: null,
    nextTokens: 0,
    nextIsBonus: false,
    resetsAt: null,
    days: [],
};

function useDailyRewardModel(): DailyRewardModel {
    const available = useFeature('daily-rewards');
    const query = useDailyReward(available);
    const claim = useClaimDailyReward();
    const status = query.data;

    return useMemo(() => {
        const pending = claim.isPending;
        const loaded = status ? fromStatus(status) : EMPTY;

        return {
            ...loaded,
            available,
            loading: available && !status && !query.isError,
            failed: query.isError && !status,
            canClaim: loaded.canClaim && !pending,
            claiming: pending,
            claim: () => claim.mutate({}),
        };
    }, [available, status, query.isError, claim]);
}

const noop = () => {};

const TOMORROW = new Date(Date.UTC(2026, 11, 10));

/** Day 6 of a 7-day streak, today's reward waiting. */
function rewardFixture(overrides: Partial<DailyRewardModel> = {}): DailyRewardModel {
    const status = {
        tokens: 10,
        streak_days: 7,
        streak_bonus_tokens: 50,
        streak: 5,
        claimed_today: false,
        next: { streak_day: 6 },
    };

    return {
        available: true,
        loading: false,
        failed: false,
        tokens: 10,
        streakDays: 7,
        streakBonus: 50,
        streak: 5,
        claimedToday: false,
        canClaim: true,
        reason: null,
        nextTokens: 10,
        nextIsBonus: false,
        resetsAt: TOMORROW,
        days: dailyRewardDays(status),
        claiming: false,
        claim: noop,
        ...overrides,
    };
}

implementViews({
    'dashboard.dailyReward': {
        use: useDailyRewardModel,
        fixtures: {
            ready: () => rewardFixture(),
            bonusDay: () =>
                rewardFixture({
                    streak: 6,
                    nextTokens: 60,
                    nextIsBonus: true,
                    days: dailyRewardDays({
                        tokens: 10,
                        streak_days: 7,
                        streak_bonus_tokens: 50,
                        streak: 6,
                        claimed_today: false,
                        next: { streak_day: 7 },
                    }),
                }),
            claimed: () =>
                rewardFixture({
                    streak: 6,
                    claimedToday: true,
                    canClaim: false,
                    nextTokens: 60,
                    nextIsBonus: true,
                    days: dailyRewardDays({
                        tokens: 10,
                        streak_days: 7,
                        streak_bonus_tokens: 50,
                        streak: 6,
                        claimed_today: true,
                        next: { streak_day: 7 },
                    }),
                }),
            needsLink: () =>
                rewardFixture({
                    streak: 0,
                    canClaim: false,
                    reason: 'Link a Discord or Google account on your account page to claim daily rewards.',
                    days: dailyRewardDays({
                        tokens: 10,
                        streak_days: 7,
                        streak_bonus_tokens: 50,
                        streak: 0,
                        claimed_today: false,
                        next: { streak_day: 1 },
                    }),
                }),
            loading: () => rewardFixture({ loading: true, canClaim: false, days: [] }),
            failed: () => rewardFixture({ failed: true, canClaim: false, days: [] }),
            unavailable: () => rewardFixture({ available: false }),
        },
    },
});
