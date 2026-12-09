/** @vitest-environment jsdom */

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type * as PlayerQueries from '@/api/server/minecraft/players';
import PlayersPage, { banDate, changeDescription, stateText } from './PlayersPage';

const players = (change: Partial<PlayerQueries.MinecraftPlayers> = {}): PlayerQueries.MinecraftPlayers => ({
    state: 'running',
    running: true,
    online_mode: true,
    whitelist_enabled: true,
    online: { available: true, count: 3, max: 20, players: ['alex', 'Notch'] },
    whitelist: [{ uuid: null, name: 'Notch' }],
    ops: [{ uuid: null, name: 'jeb_', level: 4, bypasses_player_limit: false }],
    bans: [
        {
            uuid: null,
            name: 'Griefer',
            created: '2026-12-01 10:00:00 +0000',
            source: 'Server',
            expires: 'forever',
            reason: 'Griefing',
        },
    ],
    ip_bans: [{ ip: '203.0.113.7', created: null, source: null, expires: null, reason: null }],
    problems: [],
    ...change,
});

const state = vi.hoisted(() => ({
    permissions: new Set(['players.read', 'players.manage']),
    data: undefined as PlayerQueries.MinecraftPlayers | undefined,
}));
const actions = vi.hoisted(() => ({
    add: vi.fn(),
    remove: vi.fn(),
    kick: vi.fn(),
}));

vi.mock('@/api/server/minecraft/players', async (importOriginal) => ({
    ...(await importOriginal<typeof PlayerQueries>()),
    useMinecraftPlayers: () => ({ isPending: false, error: null, data: state.data }),
    useMinecraftPlayerActions: () => ({ pending: false, ...actions }),
}));

vi.mock('@/api/server/queries', async (importOriginal) => ({
    ...(await importOriginal<object>()),
    useCurrentServerUuid: () => 'uuid',
    useCurrentServerName: () => 'Survival',
    useCurrentServer: vi.fn(),
}));

vi.mock('@/sdk/core', async (importOriginal) => ({
    ...(await importOriginal<object>()),
    useServerPermission: (permission: string) => state.permissions.has(permission),
}));

const renderPage = () =>
    render(
        <QueryClientProvider client={new QueryClient()}>
            <PlayersPage />
        </QueryClientProvider>
    );

const change = (method: 'command' | 'file', list: string, name: string | null) => ({
    object: 'minecraft_player_change',
    attributes: { list, method, name, uuid: null },
});

beforeEach(() => {
    state.permissions = new Set(['players.read', 'players.manage']);
    state.data = players();
    actions.add.mockReset();
    actions.remove.mockReset();
    actions.kick.mockReset();
});

afterEach(() => {
    cleanup();
});

describe('PlayersPage', () => {
    it('lists who is online and every list, with the IP bans for managers', () => {
        renderPage();

        expect(within(screen.getByRole('list', { name: 'Players online' })).getAllByRole('listitem')).toHaveLength(2);
        expect(screen.getByText('3 of 20 players online. The server only shares some of their names.')).toBeTruthy();
        expect(within(screen.getByRole('list', { name: 'Whitelisted players' })).getByText('Notch')).toBeTruthy();
        expect(within(screen.getByRole('list', { name: 'Operators' })).getByText('Level 4')).toBeTruthy();
        expect(
            within(screen.getByRole('list', { name: 'Banned players' })).getByText('Griefing · 2026-12-01')
        ).toBeTruthy();
        expect(within(screen.getByRole('list', { name: 'Banned IP addresses' })).getByText('203.0.113.7')).toBeTruthy();
    });

    it('adds a player to the whitelist and clears the field', async () => {
        actions.add.mockResolvedValue(change('command', 'whitelist', 'Steve'));
        renderPage();

        const field = screen.getAllByLabelText('Minecraft name')[0] as HTMLInputElement;

        await userEvent.type(field, 'steve');
        await userEvent.click(screen.getByRole('button', { name: 'Add' }));

        await waitFor(() => expect(actions.add).toHaveBeenCalledWith('whitelist', { name: 'steve' }));
        await waitFor(() => expect(field.value).toBe(''));
    });

    it('refuses a name Minecraft does not allow without asking the panel', async () => {
        renderPage();

        await userEvent.type(screen.getAllByLabelText('Minecraft name')[0]!, 'not a name');
        await userEvent.click(screen.getByRole('button', { name: 'Add' }));

        expect(await screen.findByRole('alert')).toHaveProperty(
            'textContent',
            'A Minecraft name has 1 to 16 letters, digits and underscores.'
        );
        expect(actions.add).not.toHaveBeenCalled();
    });

    it('asks before making someone an operator', async () => {
        actions.add.mockResolvedValue(change('file', 'ops', 'Steve'));
        renderPage();

        await userEvent.type(screen.getAllByLabelText('Minecraft name')[1]!, 'Steve');
        await userEvent.click(screen.getByRole('button', { name: 'Make operator' }));

        expect(await screen.findByText('Make Steve an operator?')).toBeTruthy();
        expect(actions.add).not.toHaveBeenCalled();

        const dialog = screen.getByRole('dialog');

        await userEvent.click(within(dialog).getByRole('button', { name: 'Make operator' }));

        await waitFor(() => expect(actions.add).toHaveBeenCalledWith('ops', { name: 'Steve' }));
    });

    it('bans with a reason, unbans and kicks', async () => {
        actions.add.mockResolvedValue(change('command', 'bans', 'Steve'));
        actions.remove.mockResolvedValue(change('command', 'bans', 'Griefer'));
        actions.kick.mockResolvedValue(undefined);
        renderPage();

        await userEvent.type(screen.getAllByLabelText('Minecraft name')[2]!, 'Steve');
        await userEvent.type(screen.getAllByLabelText(/Reason/)[0]!, 'Spam');
        await userEvent.click(screen.getByRole('button', { name: 'Ban' }));
        await userEvent.click(screen.getByRole('button', { name: 'Unban Griefer' }));
        await userEvent.click(screen.getByRole('button', { name: 'Kick alex' }));

        await waitFor(() => {
            expect(actions.add).toHaveBeenCalledWith('bans', { name: 'Steve', reason: 'Spam' });
            expect(actions.remove).toHaveBeenCalledWith('bans', 'Griefer');
            expect(actions.kick).toHaveBeenCalledWith('alex');
        });
    });

    it('only shows the lists to a player without players.manage', () => {
        state.permissions = new Set(['players.read']);
        state.data = players({ ip_bans: null });
        renderPage();

        expect(screen.queryByLabelText('Minecraft name')).toBeNull();
        expect(screen.queryByRole('button', { name: /Remove|Unban|Kick/ })).toBeNull();
        expect(screen.queryByText('Banned IP addresses')).toBeNull();
        expect(screen.getByText(/needs the Manage players permission/)).toBeTruthy();
    });

    it('explains a stopped server, offline mode, an open whitelist and unreadable files', () => {
        state.data = players({
            state: 'offline',
            running: false,
            online_mode: false,
            whitelist_enabled: false,
            problems: ['ops.json is not a valid list. Fix or delete it in Files first.'],
        });
        renderPage();

        expect(screen.getByText(/The server is stopped/)).toBeTruthy();
        expect(screen.getByText(/offline mode/)).toBeTruthy();
        expect(screen.getByText(/The whitelist is off/)).toBeTruthy();
        expect(screen.getByText('ops.json is not a valid list. Fix or delete it in Files first.')).toBeTruthy();
        expect(screen.getByText('The server is not running.')).toBeTruthy();
    });
});

describe('players page helpers', () => {
    it('says how a change reaches the server', () => {
        expect(changeDescription('command')).toContain('applies at once');
        expect(changeDescription('file')).toContain('when the server starts');
        expect(stateText({ state: 'starting', running: false })).toContain('starting or stopping');
        expect(stateText({ state: 'running', running: true })).toContain('console');
    });

    it('keeps the date of a ban', () => {
        expect(banDate('2026-12-01 10:00:00 +0000')).toBe('2026-12-01');
        expect(banDate(null)).toBeNull();
        expect(banDate('soon')).toBeNull();
    });
});
