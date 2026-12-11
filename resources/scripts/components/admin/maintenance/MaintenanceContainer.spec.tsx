/** @vitest-environment jsdom */
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import type { PropsWithChildren } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { AdminMaintenanceWindow } from '@/api/admin/maintenance/queries';
import MaintenanceContainer from './MaintenanceContainer';
import { formValues, toRequestValues, validateEnd } from './maintenanceForm';

const { windows, mutation } = vi.hoisted(() => ({
    windows: { data: [] as AdminMaintenanceWindow[] },
    mutation: () => ({ mutateAsync: vi.fn(), isPending: false }),
}));

vi.mock('@/api/admin/maintenance/queries', async (importOriginal) => ({
    ...(await importOriginal<object>()),
    useAdminMaintenanceWindows: () => ({
        data: { object: 'list', data: windows.data, meta: { pagination: {} } },
        error: null,
        isFetching: false,
        refetch: vi.fn(),
    }),
    useDeleteAdminMaintenanceWindow: mutation,
    useEndAdminMaintenanceWindow: mutation,
    useCreateAdminMaintenanceWindow: mutation,
    useUpdateAdminMaintenanceWindow: mutation,
}));

afterEach(cleanup);

const maintenance = (
    id: number,
    overrides: Partial<AdminMaintenanceWindow['attributes']> = {}
): AdminMaintenanceWindow => ({
    object: 'maintenance_window',
    attributes: {
        id,
        title: `Window ${id}`,
        message: 'Down for an hour.',
        scope: 'panel',
        starts_at: '2026-11-16T02:00:00+00:00',
        ends_at: '2026-11-16T03:00:00+00:00',
        in_game_warnings: true,
        warned_minutes: null,
        status: 'planned',
        nodes: [],
        created_at: '2026-11-15T12:00:00+00:00',
        updated_at: '2026-11-15T12:00:00+00:00',
        ...overrides,
    },
});

const wrapper = ({ children }: PropsWithChildren) => (
    <QueryClientProvider client={new QueryClient()}>{children}</QueryClientProvider>
);

describe('MaintenanceContainer', () => {
    it('lists the windows with what they affect and their status, and offers to end the running ones', () => {
        windows.data = [
            maintenance(1, {
                title: 'Disk swap',
                scope: 'nodes',
                status: 'in_progress',
                nodes: [{ id: 3, name: 'Alpha' }],
            }),
            maintenance(2, { title: 'Old upgrade', status: 'ended' }),
        ];

        render(<MaintenanceContainer />, { wrapper });

        const running = screen.getByText('Disk swap').closest('tr') as HTMLElement;

        expect(within(running).getByText('Alpha')).toBeVisible();
        expect(within(running).getByText('In progress')).toBeVisible();
        expect(within(running).getByRole('button', { name: 'End Disk swap now' })).toBeVisible();

        const ended = screen.getByText('Old upgrade').closest('tr') as HTMLElement;

        expect(within(ended).getByText('Ended')).toBeVisible();
        expect(within(ended).queryByRole('button', { name: /Edit/ })).toBeNull();
        expect(within(ended).getByRole('button', { name: 'Delete Old upgrade' })).toBeVisible();
    });

    it('invites planning the first window', () => {
        windows.data = [];

        render(<MaintenanceContainer />, { wrapper });

        expect(screen.getAllByRole('button', { name: 'Plan maintenance' }).length).toBeGreaterThan(0);
    });
});

describe('maintenance form helpers', () => {
    const now = Date.parse('2026-11-15T12:00:00Z');

    it('checks the end against the start, now and the longest window', () => {
        expect(validateEnd('2026-11-16T02:00', '')).toBe('The end is required.');
        expect(validateEnd('2026-11-16T02:00', '2026-11-16T01:00', now)).toBe('Must be after the start.');
        expect(validateEnd('2026-11-14T02:00', '2026-11-14T03:00', now)).toBe('Must be in the future.');
        expect(validateEnd('2026-11-16T02:00', '2026-12-16T02:00', now)).toBe('A window lasts at most 14 days.');
        expect(validateEnd('2026-11-16T02:00', '2026-11-16T03:00', now)).toBeUndefined();
    });

    it('sends nodes only for a node window', () => {
        const values = formValues(maintenance(1, { scope: 'nodes', nodes: [{ id: 3, name: 'Alpha' }] }));

        expect(toRequestValues(values)).toMatchObject({ scope: 'nodes', nodes: [3], in_game_warnings: true });
        expect(toRequestValues({ ...values, scope: 'panel' }).nodes).toEqual([]);
    });
});
