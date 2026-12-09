import { afterEach, describe, expect, it, vi } from 'vitest';
import { waitForWorldTransfer } from './queries';

const statuses = vi.hoisted(() => ({ list: [] as string[] }));

vi.mock('@/api/generated', async (importOriginal) => ({
    ...(await importOriginal<object>()),
    clientGetWorldTransfer: vi.fn(async () => ({
        data: {
            object: 'world_transfer',
            attributes: {
                id: 'transfer',
                type: 'upload',
                status: statuses.list.shift() ?? 'completed',
                step: 'swap',
                message: null,
                world: 'world',
                file_name: null,
                backup: 'created',
                download_url: null,
            },
        },
    })),
}));

afterEach(() => {
    statuses.list = [];
});

describe('waitForWorldTransfer', () => {
    it('polls until the transfer finishes, reporting each step', async () => {
        statuses.list = ['queued', 'running', 'completed'];
        const updates: string[] = [];
        const sleep = vi.fn(async () => {});

        const done = await waitForWorldTransfer('uuid', 'transfer', (update) => updates.push(update.status), sleep);

        expect(done.status).toBe('completed');
        expect(updates).toEqual(['queued', 'running', 'completed']);
        expect(sleep).toHaveBeenCalledTimes(2);
    });
});
