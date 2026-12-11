import { describe, expect, it } from 'vitest';
import type { NoticeFeed } from '@/api/notices/queries';
import { panelNotices, safeActionUrl } from './notices';
import { timeUntil } from './maintenance';

const feed: NoticeFeed = {
    announcements: [
        {
            id: 1,
            title: 'Maintenance',
            body: 'Down at six.',
            level: 'warning',
            dismissible: true,
            starts_at: '2026-11-15T11:00:00+00:00',
            ends_at: '2026-11-15T19:00:00+00:00',
            updated_at: '2026-11-15T12:00:00+00:00',
        },
        {
            id: 2,
            title: 'Outage',
            body: 'Node one is down.',
            level: 'danger',
            dismissible: false,
            starts_at: '2026-11-15T11:00:00+00:00',
            ends_at: '2026-11-15T19:00:00+00:00',
            updated_at: '2026-11-15T12:00:00+00:00',
        },
    ],
    notices: [
        {
            id: 7,
            level: 'loud',
            title: 'Low balance',
            body: 'Two days left.',
            action_label: 'Top up',
            action_url: 'javascript:alert(1)',
            kind: 'billing.low_balance',
            created_at: '2026-11-15T12:00:00+00:00',
        },
    ],
    maintenance: [],
};

const NOW = Date.parse('2026-11-15T12:00:00+00:00');

const withMaintenance: NoticeFeed = {
    ...feed,
    maintenance: [
        {
            id: 4,
            title: 'Disk swap',
            message: 'Servers are offline for an hour.',
            scope: 'nodes',
            status: 'planned',
            starts_at: '2026-11-15T14:30:00+00:00',
            ends_at: '2026-11-15T15:30:00+00:00',
            servers: ['Survival', 'Creative'],
            updated_at: '2026-11-15T10:00:00+00:00',
        },
    ],
};

describe('panelNotices', () => {
    it('lists announcements before the user notices', () => {
        expect(panelNotices(feed, []).map((notice) => notice.id)).toEqual([
            'announcement:1',
            'announcement:2',
            'notice:7',
        ]);
    });

    it('hides dismissed announcements until they are edited, but never undismissible ones', () => {
        const dismissed = ['1:2026-11-15T12:00:00+00:00', '2:2026-11-15T12:00:00+00:00'];

        expect(panelNotices(feed, dismissed).map((notice) => notice.id)).toEqual(['announcement:2', 'notice:7']);
        expect(panelNotices(feed, ['1:2026-11-14T12:00:00+00:00']).map((notice) => notice.id)).toContain(
            'announcement:1'
        );
    });

    it('falls back to info for an unknown level and drops unsafe action links', () => {
        const notice = panelNotices(feed, []).at(-1);

        expect(notice?.level).toBe('info');
        expect(notice?.action).toBeNull();
        expect(notice?.dismissible).toBe(true);
    });
});

describe('maintenance banners', () => {
    it('come first, count down to the start and name the affected servers', () => {
        const [banner] = panelNotices(withMaintenance, [], NOW);

        expect(banner?.id).toBe('maintenance:4');
        expect(banner?.level).toBe('info');
        expect(banner?.dismissible).toBe(true);
        expect(banner?.body).toContain('Servers are offline for an hour.');
        expect(banner?.body).toContain('Starts in 2 h 30 min');
        expect(banner?.body).toContain('Affects your servers Survival, Creative.');
    });

    it('turn into a warning counting down to the end once under way, and leave when it ends', () => {
        const during = Date.parse('2026-11-15T15:00:00+00:00');
        const [banner] = panelNotices(withMaintenance, [], during);

        expect(banner?.level).toBe('warning');
        expect(banner?.body).toContain('Under way, ends in 30 min');
        expect(panelNotices(withMaintenance, [], Date.parse('2026-11-15T15:30:00+00:00'))[0]?.id).toBe(
            'announcement:1'
        );
    });

    it('stay dismissed while planned, and show again once under way or edited', () => {
        const dismissed = ['maintenance:4:2026-11-15T10:00:00+00:00:planned'];

        expect(panelNotices(withMaintenance, dismissed, NOW)[0]?.id).toBe('announcement:1');
        expect(panelNotices(withMaintenance, dismissed, Date.parse('2026-11-15T15:00:00+00:00'))[0]?.id).toBe(
            'maintenance:4'
        );
        expect(
            panelNotices(
                {
                    ...withMaintenance,
                    maintenance: [{ ...withMaintenance.maintenance[0]!, updated_at: '2026-11-15T11:00:00+00:00' }],
                },
                dismissed,
                NOW
            )[0]?.id
        ).toBe('maintenance:4');
    });
});

describe('timeUntil', () => {
    it('rounds up to the minute and names larger spans', () => {
        expect(timeUntil('2026-11-15T12:00:30+00:00', NOW)).toBe('under a minute');
        expect(timeUntil('2026-11-15T12:00:00+00:00', NOW)).toBe('now');
        expect(timeUntil('2026-11-15T12:09:10+00:00', NOW)).toBe('10 min');
        expect(timeUntil('2026-11-15T14:00:00+00:00', NOW)).toBe('2 h');
        expect(timeUntil('2026-11-18T12:00:00+00:00', NOW)).toBe('3 days');
    });
});

describe('safeActionUrl', () => {
    const origin = 'https://panel.monoforge.net';

    it('keeps panel paths and http links only', () => {
        expect(safeActionUrl('/account', origin)).toBe('/account');
        expect(safeActionUrl('/account?tab=billing#top', origin)).toBe('/account?tab=billing#top');
        expect(safeActionUrl('https://monoforge.net/billing', origin)).toBe('https://monoforge.net/billing');
        expect(safeActionUrl('http://monoforge.net', origin)).toBe('http://monoforge.net');
        expect(safeActionUrl('javascript:alert(1)', origin)).toBeNull();
        expect(safeActionUrl('data:text/html,hi', origin)).toBeNull();
        expect(safeActionUrl('account', origin)).toBeNull();
        expect(safeActionUrl(null, origin)).toBeNull();
    });

    it('rejects relative links that a browser would send off-site', () => {
        for (const url of [
            '//evil.example',
            '/\\evil.example',
            '/\t/evil.example',
            '/ /evil.example',
            '/\n/evil.example',
        ]) {
            expect(safeActionUrl(url, origin), url).toBeNull();
        }
    });
});
