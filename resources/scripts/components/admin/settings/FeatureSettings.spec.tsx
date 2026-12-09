/** @vitest-environment jsdom */

import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type * as FeatureQueries from '@/api/admin/settings/features';
import { type PanelFeature, type PanelFeatureGroup, toPanelFeatureGroups } from '@/api/admin/settings/features';
import { dependentsOf, FeatureSettingsGroups } from './FeatureSettings';

const switchFeature = vi.hoisted(() => vi.fn(async () => {}));

vi.mock('@/api/admin/settings/features', async (importOriginal) => ({
    ...(await importOriginal<typeof FeatureQueries>()),
    useSwitchPanelFeature: () => ({ switchFeature, isPending: false }),
}));

const feature = (overrides: Partial<PanelFeature> & Pick<PanelFeature, 'key' | 'label'>): PanelFeature => ({
    description: `${overrides.label} does things.`,
    group: 'shop',
    enabled: true,
    active: true,
    requires: null,
    reusesSetting: false,
    locked: false,
    offWarning: null,
    ...overrides,
});

const groups: PanelFeatureGroup[] = [
    {
        key: 'players',
        label: 'Players',
        features: [feature({ key: 'friends', label: 'Friends', group: 'players' })],
    },
    {
        key: 'shop',
        label: 'Shop and tokens',
        features: [
            feature({ key: 'shop', label: 'Store', offWarning: 'Renewals continue.', reusesSetting: true }),
            feature({ key: 'free-trials', label: 'Free trials', requires: 'shop' }),
            feature({ key: 'referrals', label: 'Referrals', enabled: false, active: false }),
        ],
    },
    { key: 'hosting', label: 'Hosting', features: [] },
];

afterEach(cleanup);
beforeEach(() => vi.clearAllMocks());

describe('feature settings', () => {
    it('lists the features by group and leaves out empty groups', () => {
        render(<FeatureSettingsGroups groups={groups} />);

        expect(screen.getByRole('heading', { name: 'Players' })).toBeVisible();
        expect(screen.getByRole('heading', { name: 'Shop and tokens' })).toBeVisible();
        expect(screen.queryByRole('heading', { name: 'Hosting' })).toBeNull();
        expect(screen.getByRole('switch', { name: 'Friends' })).toBeChecked();
        expect(screen.getByRole('switch', { name: 'Referrals' })).not.toBeChecked();
    });

    it('switches a feature without live data at once', async () => {
        const user = userEvent.setup();

        render(<FeatureSettingsGroups groups={groups} />);

        await user.click(screen.getByRole('switch', { name: 'Friends' }));
        await user.click(screen.getByRole('switch', { name: 'Referrals' }));

        expect(switchFeature).toHaveBeenNthCalledWith(1, expect.objectContaining({ key: 'friends' }), false);
        expect(switchFeature).toHaveBeenNthCalledWith(2, expect.objectContaining({ key: 'referrals' }), true);
    });

    it('confirms switching off a feature with live data, naming what stops with it', async () => {
        const user = userEvent.setup();

        render(<FeatureSettingsGroups groups={groups} />);

        await user.click(screen.getByRole('switch', { name: 'Store' }));

        expect(switchFeature).not.toHaveBeenCalled();
        expect(await screen.findByText('Renewals continue.')).toBeVisible();
        expect(screen.getByText(/these stop too: Free trials/)).toBeVisible();

        await user.click(screen.getByRole('button', { name: 'Turn off' }));

        expect(switchFeature).toHaveBeenCalledWith(expect.objectContaining({ key: 'shop' }), false);
    });

    it('explains a feature that is off because the one it needs is, and a locked switch', () => {
        render(
            <FeatureSettingsGroups
                groups={[
                    {
                        key: 'shop',
                        label: 'Shop and tokens',
                        features: [
                            feature({ key: 'shop', label: 'Store', enabled: false, active: false }),
                            feature({ key: 'free-trials', label: 'Free trials', requires: 'shop', active: false }),
                            feature({ key: 'coupons', label: 'Coupons', locked: true }),
                        ],
                    },
                ]}
            />
        );

        expect(screen.getByText('Off while Store is off.')).toBeVisible();
        expect(screen.getByRole('switch', { name: 'Coupons' })).toHaveAttribute('aria-disabled', 'true');
    });
});

describe('feature helpers', () => {
    it('finds the features that stop with one, through the features between', () => {
        const features = [
            feature({ key: 'ai-assistant', label: 'AI' }),
            feature({ key: 'ai-server-assistant', label: 'Server', requires: 'ai-assistant' }),
            feature({ key: 'ai-crash-doctor', label: 'Crash doctor', requires: 'ai-server-assistant' }),
            feature({ key: 'ai-web-search', label: 'Web search', requires: 'ai-assistant', enabled: false }),
        ];

        expect(dependentsOf('ai-assistant', features).map((each) => each.key)).toEqual([
            'ai-server-assistant',
            'ai-crash-doctor',
        ]);
    });

    it('maps the API answer and leaves out keys this build does not know', () => {
        expect(
            toPanelFeatureGroups({
                groups: [{ key: 'players', label: 'Players' }],
                features: [
                    {
                        key: 'friends',
                        label: 'Friends',
                        description: 'Friends.',
                        group: 'players',
                        enabled: true,
                        active: true,
                        default: true,
                        requires: undefined,
                        reuses_setting: false,
                        locked: false,
                        off_warning: undefined,
                    },
                    { key: 'teleporter', label: 'Teleporter', group: 'players' },
                ],
            })
        ).toEqual([
            {
                key: 'players',
                label: 'Players',
                features: [
                    {
                        key: 'friends',
                        label: 'Friends',
                        description: 'Friends.',
                        group: 'players',
                        enabled: true,
                        active: true,
                        requires: null,
                        reusesSetting: false,
                        locked: false,
                        offWarning: null,
                    },
                ],
            },
        ]);
    });
});
