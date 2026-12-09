/** @vitest-environment jsdom */
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import type { AxiosAdapter } from 'axios';
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { FeatureKey } from '@/features';
import type { UsageHistory } from '@/api/server/usageHistory/queries';
import http from '@/api/http';
import { createExtensionTestHost, createTestServer, renderView, type ExtensionTestHost } from '@/sdk/testing';
import { View } from '@/views/View';
import { usageHistoryPoints } from './usageHistory';

let host: ExtensionTestHost | undefined;
let requests: string[];
const adapter = http.defaults.adapter;

const history = (range: '24h' | '7d' | '30d' = '24h'): UsageHistory => ({
    range,
    bucket_seconds: 300,
    from: '2026-12-09T11:40:00+00:00',
    to: '2026-12-09T12:02:31+00:00',
    points: [
        {
            at: '2026-12-09T11:45:00+00:00',
            cpu: 41.2,
            memory_bytes: 1_073_741_824,
            disk_bytes: 2_147_483_648,
            network_rx_bytes_per_second: 2048,
            network_tx_bytes_per_second: 1024,
            players: null,
        },
        {
            at: '2026-12-09T12:00:00+00:00',
            cpu: 12.5,
            memory_bytes: 536_870_912,
            disk_bytes: 2_147_483_648,
            network_rx_bytes_per_second: 0,
            network_tx_bytes_per_second: 0,
            players: 3,
        },
    ],
});

beforeAll(() => {
    // The charts measure themselves; give them a width.
    class SizedObserver {
        constructor(private readonly callback: (entries: { contentRect: { width: number } }[]) => void) {}

        observe() {
            this.callback([{ contentRect: { width: 480 } }]);
        }

        disconnect() {}
    }

    vi.stubGlobal('ResizeObserver', SizedObserver);
});

afterAll(() => {
    vi.unstubAllGlobals();
});

beforeEach(() => {
    requests = [];
    http.defaults.adapter = (async (config) => {
        const url = config.url ?? '';
        const asked = new URL(url, 'http://panel.test').searchParams.get('range');
        const range = asked === '7d' || asked === '30d' ? asked : '24h';

        requests.push(url);

        return {
            data: {
                object: 'server_usage_history',
                attributes: history(range),
            },
            status: 200,
            statusText: 'OK',
            headers: {},
            config,
        };
    }) satisfies AxiosAdapter;
});

afterEach(() => {
    cleanup();
    host?.dispose();
    host = undefined;
    http.defaults.adapter = adapter;
});

async function renderInServer(
    children: ReactNode,
    permissions?: string[],
    features: Partial<Record<FeatureKey, boolean>> = {}
) {
    const server = createTestServer({ identifier: 'a1b2c3d4', owner: !permissions, permissions });

    host = createExtensionTestHost({
        server,
        siteSettings: { name: 'Test panel', locale: 'en', recaptcha: { enabled: false, siteKey: '' }, features },
    });
    await act(async () => {
        render(children, { wrapper: host!.Wrapper });
    });
}

describe('usageHistoryPoints', () => {
    it('fills every stretch of the range, with nulls where the server was stopped', () => {
        const points = usageHistoryPoints(history());

        expect(points.map((point) => new Date(point.t).toISOString())).toEqual([
            '2026-12-09T11:40:00.000Z',
            '2026-12-09T11:45:00.000Z',
            '2026-12-09T11:50:00.000Z',
            '2026-12-09T11:55:00.000Z',
            '2026-12-09T12:00:00.000Z',
        ]);
        expect(points[0]).toMatchObject({ cpu: null, memory: null, players: null });
        expect(points[1]).toMatchObject({ cpu: 41.2, memory: 1_073_741_824, rx: 2048, tx: 1024, players: null });
        expect(points[4]).toMatchObject({ cpu: 12.5, players: 3 });
    });
});

describe('server.usageHistory', () => {
    it('reads the history of the chosen range and draws a graph for each resource', async () => {
        await renderInServer(<View name='server.usageHistory' />);

        const section = await screen.findByRole('region', { name: 'Usage history' });

        await waitFor(() => expect(within(section).getByRole('group', { name: /^CPU Load: peak 41%/ })).toBeVisible());
        expect(requests).toEqual(['/api/client/servers/a1b2c3d4/usage-history?range=24h']);
        for (const title of ['Memory', 'Disk', 'Network', 'Players']) {
            expect(within(section).getByText(title)).toBeVisible();
        }

        expect(within(section).getByRole('button', { name: '24 hours' })).toHaveAttribute('aria-pressed', 'true');

        fireEvent.click(within(section).getByRole('button', { name: '7 days' }));
        await waitFor(() => expect(requests.at(-1)).toBe('/api/client/servers/a1b2c3d4/usage-history?range=7d'));
        expect(within(section).getByRole('button', { name: '7 days' })).toHaveAttribute('aria-pressed', 'true');
    });

    it('reads a point with the arrow keys and says when the server was stopped', async () => {
        await renderInServer(<View name='server.usageHistory' />);

        const chart = await screen.findByRole('group', { name: /^CPU Load/ });

        fireEvent.keyDown(chart, { key: 'Home' });
        expect(within(chart).getByText(/: stopped$/)).toBeInTheDocument();
        fireEvent.keyDown(chart, { key: 'ArrowRight' });
        expect(within(chart).getByText(/: 41%$/)).toBeInTheDocument();
        fireEvent.keyDown(chart, { key: 'Escape' });
        expect(within(chart).queryByText(/: 41%$/)).not.toBeInTheDocument();
    });

    it('asks for nothing while the console is hidden', async () => {
        await renderInServer(<View name='server.usageHistory' active={false} />);

        expect(requests).toEqual([]);
    });

    it('renders nothing and asks for nothing without the console permission or while the feature is off', async () => {
        await renderInServer(<View name='server.usageHistory' />, ['control.start']);
        expect(screen.queryByRole('region', { name: 'Usage history' })).not.toBeInTheDocument();
        cleanup();
        host?.dispose();

        await renderInServer(<View name='server.usageHistory' />, undefined, { 'usage-history': false });
        expect(screen.queryByRole('region', { name: 'Usage history' })).not.toBeInTheDocument();
        expect(requests).toEqual([]);
    });
});

describe('classic server.usageHistory', () => {
    it('leaves out the players graph when the game does not report players', () => {
        renderView('server.usageHistory', { fixture: 'noPlayers' });

        expect(screen.getByText('Network')).toBeVisible();
        expect(screen.queryByText('Players')).not.toBeInTheDocument();
    });

    it('says when nothing was recorded, while loading and when loading failed', () => {
        renderView('server.usageHistory', { fixture: 'empty' });
        expect(screen.getByText(/Nothing recorded in this range yet/)).toBeVisible();

        renderView('server.usageHistory', { fixture: 'loading' });
        expect(screen.getByText(/Loading the usage history/)).toBeVisible();

        renderView('server.usageHistory', { fixture: 'failed' });
        expect(screen.getByText('The usage history could not be loaded.')).toBeVisible();

        renderView('server.usageHistory', { fixture: 'unavailable' });
        expect(screen.queryByText('Usage history')).not.toBeInTheDocument();
    });
});
