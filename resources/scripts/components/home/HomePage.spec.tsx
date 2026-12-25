/** @vitest-environment jsdom */

import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { WeeklyPick } from '@/api/public/serverOfTheWeek';
import type { PublicStorePlans } from '@/api/public/storePlans';
import { DISCORD_INVITE_URL } from '@/themes/classic/views/brand/links';
import HomePage, { HOME_TITLE } from './HomePage';
import { cheapestMonthly, periodLabel, planIncludes } from './HomePlans';

const state = vi.hoisted(() => ({
    plans: { data: undefined as PublicStorePlans | undefined, isPending: false },
    registration: true,
    pick: null as WeeklyPick | null,
}));

vi.mock('@tanstack/react-router', () => ({
    Link: ({
        to,
        search,
        className,
        children,
    }: {
        to: string;
        search?: { redirect?: string };
        className?: string;
        children: ReactNode;
    }) => (
        <a href={search?.redirect ? `${to}?redirect=${search.redirect}` : to} className={className}>
            {children}
        </a>
    ),
}));
vi.mock('@/api/public/storePlans', () => ({ usePublicStorePlans: () => state.plans }));
vi.mock('@/api/public/serverOfTheWeek', () => ({ useServerOfTheWeek: () => state.pick }));
vi.mock('@/api/settings/queries', () => ({
    useSiteSettings: () => ({ registration: { enabled: state.registration } }),
}));

const catalog = (overrides: Partial<PublicStorePlans> = {}): PublicStorePlans => ({
    enabled: true,
    assistantEnabled: false,
    periods: [
        { id: 1, name: 'Monthly', days: 30 },
        { id: 2, name: 'Quarterly', days: 90 },
    ],
    categories: [
        {
            name: 'Minecraft',
            slug: 'minecraft',
            description: 'Java edition servers.',
            plans: [
                {
                    id: 3,
                    name: 'Stone',
                    description: 'A small survival server.',
                    memory: 2048,
                    disk: 10240,
                    cpu: 100,
                    databases: 1,
                    backups: 2,
                    games: ['Paper', 'Vanilla'],
                    available: true,
                    prices: [
                        { periodId: 1, days: 30, tokens: 400 },
                        { periodId: 2, days: 90, tokens: 1080 },
                    ],
                },
                {
                    id: 4,
                    name: 'Diamond',
                    description: null,
                    memory: 8192,
                    disk: 40960,
                    cpu: 300,
                    databases: 2,
                    backups: 5,
                    games: ['Paper'],
                    available: false,
                    prices: [{ periodId: 1, days: 30, tokens: 1600 }],
                },
            ],
        },
        {
            name: 'Terraria',
            slug: 'terraria',
            description: null,
            plans: [
                {
                    id: 7,
                    name: 'Guide',
                    description: null,
                    memory: 1024,
                    disk: 5120,
                    cpu: 100,
                    databases: 0,
                    backups: 1,
                    games: ['tModLoader'],
                    available: true,
                    prices: [{ periodId: 1, days: 30, tokens: 250 }],
                },
            ],
        },
    ],
    ...overrides,
});

const plansSection = () => within(screen.getByRole('region', { name: 'Plans and prices' }));
const hero = () => within(screen.getByRole('region', { name: 'Your own game server' }));

afterEach(cleanup);
beforeEach(() => {
    state.plans = { data: catalog(), isPending: false };
    state.registration = true;
    state.pick = null;
});

describe('public homepage', () => {
    it('says what MonoForge is on the first screen and leads to sign-up', () => {
        render(<HomePage />);

        expect(document.title).toBe(HOME_TITLE);
        expect(screen.getByRole('heading', { level: 1, name: 'Your own game server' })).toBeVisible();
        expect(screen.getByText(/Minecraft Java and Terraria on our own machines in Switzerland/)).toBeVisible();
        expect(screen.getAllByRole('img', { name: 'MonoForge' })).not.toHaveLength(0);
        // The lowest monthly price over every game: 250 tokens for Terraria.
        expect(hero().getByRole('link', { name: 'From 250 tokens a month' })).toHaveAttribute('href', '#plans');
        for (const link of screen.getAllByRole('link', { name: /^Get started/ })) {
            expect(link).toHaveAttribute('href', '/auth/register');
        }

        expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/auth/login');
    });

    it('sends "Get started" to sign in, back to the chosen plan, when sign-up is off', () => {
        state.registration = false;
        render(<HomePage />);

        expect(screen.getAllByRole('link', { name: 'Get started' })[0]).toHaveAttribute('href', '/auth/login');
        expect(plansSection().getByRole('link', { name: 'Choose Stone' })).toHaveAttribute(
            'href',
            '/auth/login?redirect=/store/3'
        );
    });

    it('turns the name the visitor types into the join address, with the console under that name', () => {
        render(<HomePage />);
        const input = hero().getByLabelText('Name it');
        const console = (slug: string) => hero().queryByRole('img', { name: new RegExp(`for the server ${slug}:`) });

        // Before anything is typed, the worked example.
        expect(hero().getByText(/Its page is \/s\/friday-survival\./)).toBeVisible();
        expect(console('friday-survival')).toBeInTheDocument();

        fireEvent.change(input, { target: { value: "Mira's Build Club!" } });
        expect(input).toHaveValue('miras-build-club');
        expect(hero().getByText('.play.monoforge.net')).toBeVisible();
        expect(hero().getByText(/Its page is \/s\/miras-build-club\./)).toBeVisible();
        expect(console('miras-build-club')).toBeInTheDocument();

        // A space becomes a hyphen as it is typed, so the next word can follow it.
        fireEvent.change(input, { target: { value: 'boss ' } });
        expect(input).toHaveValue('boss-');

        fireEvent.change(input, { target: { value: 'Staff Hangout' } });
        expect(hero().getByText('That name is kept for the panel itself. Try another one.')).toBeVisible();

        fireEvent.change(input, { target: { value: 'ab' } });
        expect(hero().getByText('Use at least 3 letters or digits.')).toBeVisible();
    });

    it('lists every live plan with its price for the chosen game and period', () => {
        render(<HomePage />);
        const plans = plansSection();
        const row = (name: string) => within(plans.getByRole('heading', { name }).closest('li') as HTMLElement);

        expect(row('Stone').getByText('400')).toBeVisible();
        expect(row('Stone').getByText('tokens / month')).toBeVisible();
        expect(row('Stone').getByText(/^2 GB memory, 10 GB storage/)).toBeVisible();
        expect(row('Stone').getByText('Runs Paper, Vanilla')).toBeVisible();

        // A plan the store cannot place right now is shown but cannot be picked.
        expect(row('Diamond').getByText('Sold out for now')).toBeVisible();
        expect(plans.queryByRole('link', { name: 'Choose Diamond' })).toBeNull();

        fireEvent.click(plans.getByRole('radio', { name: 'Quarterly' }));
        expect(plans.getByRole('radio', { name: 'Quarterly' })).toHaveAttribute('aria-checked', 'true');
        expect(row('Diamond').getByText('Not sold for this period')).toBeVisible();
        expect(row('Stone').getByText('1,080')).toBeVisible();
        expect(row('Stone').getByText('tokens / 3 months')).toBeVisible();
        expect(row('Stone').getByText('About 360 a month')).toBeVisible();

        fireEvent.click(plans.getByRole('radio', { name: 'Terraria' }));
        expect(plans.getByRole('heading', { name: 'Guide' })).toBeVisible();
        expect(plans.queryByRole('heading', { name: 'Stone' })).toBeNull();
    });

    it('says prices are on their way while loading and invites to Discord when the store is closed', () => {
        state.plans = { data: undefined, isPending: true };
        const { rerender } = render(<HomePage />);

        expect(plansSection().getByText('Fetching today’s prices…')).toBeVisible();
        expect(plansSection().queryByRole('heading', { level: 3 })).toBeNull();

        state.plans = { data: catalog({ enabled: false, periods: [], categories: [] }), isPending: false };
        rerender(<HomePage />);
        expect(plansSection().getByText('New plans are being forged')).toBeVisible();
        expect(plansSection().getByRole('link', { name: 'Join the Discord' })).toHaveAttribute(
            'href',
            DISCORD_INVITE_URL
        );
        expect(hero().getByRole('link', { name: 'See the plans' })).toBeVisible();
    });

    it('opens one of six parts of the panel at a time, the AI assistant only when it is enabled', () => {
        const { rerender } = render(<HomePage />);
        const panel = () => within(screen.getByRole('region', { name: 'Run it from your browser' }));
        const part = (name: string) => panel().getByRole('button', { name });

        expect(panel().getAllByRole('listitem')).toHaveLength(6);
        expect(panel().queryByRole('button', { name: 'An assistant for crashes' })).toBeNull();
        expect(part('Every Minecraft version')).toHaveAttribute('aria-expanded', 'true');
        expect(panel().getByRole('img', { name: /The Versions page/ })).toBeVisible();

        // Only the open part's screen is shown.
        fireEvent.click(part('Backups you can lock'));
        expect(part('Every Minecraft version')).toHaveAttribute('aria-expanded', 'false');
        expect(panel().getAllByRole('img')).toHaveLength(1);
        expect(panel().getByRole('img', { name: /The backups list/ })).toBeVisible();

        state.plans = { data: catalog({ assistantEnabled: true }), isPending: false };
        rerender(<HomePage />);
        expect(part('An assistant for crashes')).toBeVisible();
        expect(panel().queryByRole('button', { name: 'Schedules without cron' })).toBeNull();
        expect(panel().getAllByRole('listitem')).toHaveLength(6);
    });

    it('explains paying with tokens in order', () => {
        render(<HomePage />);
        const paying = within(screen.getByRole('region', { name: 'How paying works' }));

        expect(paying.getAllByRole('listitem').map((part) => part.firstChild?.textContent)).toEqual([
            'Buy tokens.',
            'Pick a plan.',
            'Sleep for less.',
            'Keep playing.',
        ]);
    });

    it('answers the common questions and links the legal pages and Discord in the footer', () => {
        render(<HomePage />);

        const faq = within(screen.getByRole('region', { name: 'Questions people ask' }));

        expect(faq.getByText('How do my friends join?')).toBeVisible();
        expect(faq.getByText(/address of their own on play\.monoforge\.net/)).toBeInTheDocument();
        expect(faq.getByText('Where do the servers run?')).toBeVisible();
        expect(screen.getByRole('link', { name: 'refund policy' })).toHaveAttribute('href', '/legal/refunds');
        expect(screen.getByRole('link', { name: 'help center' })).toHaveAttribute('href', '/help');

        const footer = within(screen.getByRole('contentinfo'));

        expect(footer.getByRole('link', { name: 'Terms' })).toHaveAttribute('href', '/legal/terms');
        expect(footer.getByRole('link', { name: 'Privacy' })).toHaveAttribute('href', '/legal/privacy');
        expect(footer.getByRole('link', { name: 'Refunds' })).toHaveAttribute('href', '/legal/refunds');
        expect(footer.getByRole('link', { name: 'Discord' })).toHaveAttribute('href', DISCORD_INVITE_URL);
        expect(footer.getByRole('link', { name: 'Help center' })).toHaveAttribute('href', '/help');
        expect(footer.getByRole('link', { name: 'Status' })).toHaveAttribute('href', '/status');
        expect(footer.getByRole('link', { name: 'Discover servers' })).toHaveAttribute('href', '/servers');
    });
});

describe('server of the week on the homepage', () => {
    const pick = (
        overrides: Partial<WeeklyPick['server']> = {},
        source: WeeklyPick['source'] = 'auto'
    ): WeeklyPick => ({
        source,
        server: {
            slug: 'castle',
            url: '/s/castle',
            name: 'Castle Wars',
            tagline: 'Sieges every Friday',
            description: '',
            game: { slug: 'minecraft', name: 'Minecraft', color: '#62B47A' },
            status: 'online',
            players: { online: 7, max: 20 },
            votes: 31,
            address: null,
            theme: {
                accent: '#8b5cf6',
                accent_text: '#ffffff',
                background: { style: 'solid', from: '#241a44', to: null, image_url: null },
                text: '#ffffff',
                button_style: 'rounded',
            },
            sections: { players: true, votes: true, address: true, description: true },
            created_at: null,
            ...overrides,
        },
    });

    it('shows nothing without a pick', () => {
        render(<HomePage />);

        expect(screen.queryByRole('region', { name: 'Server of the week' })).not.toBeInTheDocument();
    });

    it('features the server under the first screen with its facts and a link to its page', () => {
        state.pick = pick();
        render(<HomePage />);

        const section = within(screen.getByRole('region', { name: 'Server of the week' }));

        expect(section.getByText('Castle Wars', { selector: 'p' })).toBeInTheDocument();
        expect(section.getByText('Sieges every Friday')).toBeInTheDocument();
        expect(section.getByText('Minecraft')).toBeInTheDocument();
        expect(section.getByText('7 of 20 players online')).toBeInTheDocument();
        expect(section.getByText('31 votes')).toBeInTheDocument();
        expect(section.getByText('The most voted server of last week on MonoForge.')).toBeInTheDocument();
        expect(section.getByRole('link', { name: 'Visit the server Castle Wars' })).toHaveAttribute(
            'href',
            '/s/castle'
        );
        expect(section.getByRole('link', { name: 'Browse all servers' })).toHaveAttribute('href', '/servers');
    });

    it('leaves out what the owner hides and says when the team picked it', () => {
        state.pick = pick(
            {
                tagline: '',
                players: null,
                sections: { players: false, votes: false, address: false, description: false },
            },
            'admin'
        );
        render(<HomePage />);

        const section = within(screen.getByRole('region', { name: 'Server of the week' }));

        expect(section.queryByText(/players online/)).not.toBeInTheDocument();
        expect(section.queryByText(/votes?$/)).not.toBeInTheDocument();
        expect(section.getByText('Picked by our team this week.')).toBeInTheDocument();
    });
});

describe('homepage formatting', () => {
    it('names billing periods', () => {
        expect(periodLabel(30)).toBe('month');
        expect(periodLabel(90)).toBe('3 months');
        expect(periodLabel(365)).toBe('year');
        expect(periodLabel(7)).toBe('7 days');
    });

    it('finds the lowest monthly price in a category', () => {
        const [minecraft] = catalog().categories;

        // 1080 tokens for 90 days is 360 a month, below the 400 monthly price.
        expect(cheapestMonthly(minecraft)).toBe(360);
        expect(cheapestMonthly({ ...minecraft, plans: [] })).toBeNull();
    });

    it('says what a plan includes in one sentence', () => {
        const [stone, diamond] = catalog().categories[0].plans;

        expect(planIncludes(stone)).toBe('2 GB memory, 10 GB storage, 1 CPU thread, 2 backups and 1 database.');
        expect(planIncludes(diamond)).toMatch(/5 backups and 2 databases\.$/);
    });
});
