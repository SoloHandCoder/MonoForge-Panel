/** @vitest-environment jsdom */

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type * as WorldQueries from '@/api/server/worlds/queries';
import { newWorldNameError, transferStepText, worldZipError } from '@/api/server/worlds/queries';
import WorldsPage, { uploadSummary, worldFilesText } from './WorldsPage';

const state = vi.hoisted(() => ({
    permissions: new Set(['world.download', 'world.upload', 'file.create', 'file.update']),
    canBackUp: true,
    game: 'minecraft',
}));

const transfer = (change: Partial<WorldQueries.WorldTransfer> = {}): WorldQueries.WorldTransfer => ({
    id: 'transfer',
    type: 'download',
    status: 'queued',
    step: null,
    message: null,
    world: 'world',
    file_name: null,
    backup: null,
    download_url: null,
    ...change,
});

const api = vi.hoisted(() => ({
    startWorldDownload: vi.fn(),
    uploadWorldZip: vi.fn(),
    importWorld: vi.fn(),
    waitForWorldTransfer: vi.fn(),
}));

vi.mock('@/api/server/worlds/queries', async (importOriginal) => ({
    ...(await importOriginal<typeof WorldQueries>()),
    useServerWorlds: () => ({
        isPending: false,
        error: null,
        data: {
            game: state.game,
            directory: '',
            current: 'world',
            worlds: [
                {
                    name: 'world',
                    current: true,
                    files: ['world', 'world_nether', 'world_the_end'],
                    modified: null,
                    size: null,
                },
                { name: 'creative', current: false, files: ['creative'], modified: null, size: null },
            ],
            max_upload_size: 100 * 1024 * 1024,
            can_back_up: state.canBackUp,
            transfer: null,
        },
    }),
    startWorldDownload: api.startWorldDownload,
    uploadWorldZip: api.uploadWorldZip,
    importWorld: api.importWorld,
    waitForWorldTransfer: api.waitForWorldTransfer,
}));

vi.mock('@/api/server/queries', async (importOriginal) => ({
    ...(await importOriginal<object>()),
    useCurrentServerUuid: () => 'uuid',
    useCurrentServerName: () => 'Survival',
}));

vi.mock('@/sdk/core', async (importOriginal) => ({
    ...(await importOriginal<object>()),
    useServerPermission: (permission: string | string[]) =>
        [permission].flat().every((name) => state.permissions.has(name)),
}));

const renderPage = () =>
    render(
        <QueryClientProvider client={new QueryClient()}>
            <WorldsPage />
        </QueryClientProvider>
    );

beforeEach(() => {
    state.permissions = new Set(['world.download', 'world.upload', 'file.create', 'file.update']);
    state.canBackUp = true;
    state.game = 'minecraft';
    api.startWorldDownload.mockResolvedValue(transfer());
    api.uploadWorldZip.mockResolvedValue('u'.repeat(32));
    api.importWorld.mockResolvedValue(transfer({ type: 'upload' }));
    api.waitForWorldTransfer.mockImplementation(
        async (_uuid: string, _id: string, onUpdate: (update: WorldQueries.WorldTransfer) => void) => {
            const done = transfer({
                status: 'completed',
                step: 'done',
                file_name: 'world-2026-12-09-101500.zip',
                download_url: 'https://node.test/download/file?token=abc',
            });

            onUpdate(done);

            return done;
        }
    );
});

afterEach(() => {
    cleanup();
    vi.clearAllMocks();
});

describe('WorldsPage', () => {
    it('lists the worlds, the current one marked, and downloads one', async () => {
        renderPage();

        expect(screen.getByText('Current')).toBeTruthy();
        expect(screen.getByText('With its nether and end')).toBeTruthy();

        await userEvent.click(screen.getByRole('button', { name: 'Download world' }));

        expect(api.startWorldDownload).toHaveBeenCalledWith('uuid', 'world');

        const link = await screen.findByRole('link', { name: 'Download world-2026-12-09-101500.zip' });

        expect(link.getAttribute('href')).toBe('https://node.test/download/file?token=abc');
    });

    it('hides what the user may not do', () => {
        state.permissions = new Set(['world.upload', 'file.create', 'file.update']);
        renderPage();

        expect(screen.queryByRole('button', { name: 'Download world' })).toBeNull();
        expect(screen.getByRole('heading', { name: 'Upload a world' })).toBeTruthy();

        cleanup();
        state.permissions = new Set(['world.upload']);
        renderPage();

        expect(screen.queryByRole('heading', { name: 'Upload a world' })).toBeNull();
        expect(screen.getByText(/also needs the file create and update permissions/)).toBeTruthy();

        cleanup();
        state.permissions = new Set(['world.download']);
        renderPage();

        expect(screen.queryByRole('heading', { name: 'Upload a world' })).toBeNull();
    });

    it('keeps the old world by default without a backup, and asks before deleting it', async () => {
        state.canBackUp = false;
        renderPage();

        const zip = new File(['zip'], 'MyWorld.zip', { type: 'application/zip' });

        await userEvent.upload(screen.getByLabelText('World .zip'), zip);

        const keep = screen.getByRole('checkbox', { name: 'Keep the old world as a copy (it uses disk space)' });

        expect(keep.getAttribute('aria-checked')).toBe('true');

        await userEvent.click(keep);
        expect(screen.getByText(/deleted for good/)).toBeTruthy();

        await userEvent.click(screen.getByRole('button', { name: 'Upload' }));
        expect(screen.getByText(/The old world is deleted for good: no backup can be made\./)).toBeTruthy();

        await userEvent.click(screen.getByRole('button', { name: 'Replace world' }));

        await waitFor(() =>
            expect(api.importWorld).toHaveBeenCalledWith('uuid', {
                mode: 'replace',
                world: 'world',
                keep_old: false,
                confirm_without_backup: true,
                upload: 'u'.repeat(32),
            })
        );
        expect(api.uploadWorldZip).toHaveBeenCalledWith('uuid', zip, expect.any(Function));
    });

    it('adds a world under a new name', async () => {
        renderPage();

        await userEvent.upload(
            screen.getByLabelText('World .zip'),
            new File(['zip'], 'sky.zip', { type: 'application/zip' })
        );
        await userEvent.click(screen.getByLabelText('Add it as a new world'));
        await userEvent.type(screen.getByLabelText('New world name'), 'creative');

        expect(screen.getByText('A world with this name already exists.')).toBeTruthy();
        expect((screen.getByRole('button', { name: 'Upload' }) as HTMLButtonElement).disabled).toBe(true);

        await userEvent.clear(screen.getByLabelText('New world name'));
        await userEvent.type(screen.getByLabelText('New world name'), 'Skyblock');
        await userEvent.click(screen.getByRole('button', { name: 'Upload' }));
        await userEvent.click(screen.getByRole('button', { name: 'Add world' }));

        await waitFor(() =>
            expect(api.importWorld).toHaveBeenCalledWith('uuid', {
                mode: 'add',
                world: 'Skyblock',
                upload: 'u'.repeat(32),
            })
        );
    });

    it('refuses a file that is not a .zip', async () => {
        renderPage();

        await userEvent.upload(
            screen.getByLabelText('World .zip'),
            new File(['x'], 'world.rar', { type: 'application/zip' }),
            { applyAccept: false }
        );

        expect(screen.getByText('Choose a .zip file.')).toBeTruthy();
    });
});

describe('world helpers', () => {
    it('describes the files of a world', () => {
        expect(worldFilesText({ name: 'world', files: ['world', 'world_nether'] }, 'minecraft')).toBe(
            'With its nether'
        );
        expect(worldFilesText({ name: 'world', files: ['world'] }, 'minecraft')).toBeNull();
        expect(worldFilesText({ name: 'Forest', files: ['Forest.wld', 'Forest.twld'] }, 'terraria')).toBe(
            'With Forest.twld'
        );
    });

    it('says what an upload does', () => {
        expect(uploadSummary({ mode: 'replace', world: 'world', keep_old: true }, false)).toContain('kept as a copy');
        expect(uploadSummary({ mode: 'replace', world: 'world', keep_old: false }, true)).toContain(
            'deleted after the backup'
        );
        expect(uploadSummary({ mode: 'add', world: 'Sky' }, true)).toContain('added as a new world');
    });

    it('names the step of a transfer', () => {
        expect(transferStepText(transfer({ status: 'running', step: 'backup', type: 'upload' }))).toBe(
            'Backing the server up first…'
        );
        expect(transferStepText(transfer())).toBe('Waiting for its turn…');
    });

    it('checks the file and the new name like the panel does', () => {
        expect(worldZipError({ name: 'w.ZIP', size: 10 }, 100)).toBeNull();
        expect(worldZipError({ name: 'w.zip', size: 101 }, 100)).toBe('The file is larger than this server takes.');
        expect(newWorldNameError('../up', [])).not.toBeNull();
        expect(newWorldNameError('world_nether', [])).not.toBeNull();
        expect(newWorldNameError('My World', [])).toBeNull();
    });
});
