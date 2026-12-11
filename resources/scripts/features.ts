import { useCallback, useContext, useSyncExternalStore } from 'react';
import axios from 'axios';
import { QueryClientContext, type QueryClient } from '@tanstack/react-query';
import { siteSettingsQueryKey, siteSettingsQueryOptions } from '@/api/settings/queries';
import type { SiteSettings } from '@/api/settings/types';
import { getBootstrapSiteSettings } from '@/bootstrap';

/**
 * The panel features an administrator can switch off (Admin > Settings > General > Features),
 * in the order of app/Services/Features/FeatureRegistry.php, which describes them and how to add
 * one. A test fails when the two lists differ.
 */
export const FEATURE_KEYS = [
    'sign-up',
    'discord-login',
    'google-login',
    'friends',
    'permission-templates',
    'auto-sleep',
    'plugins',
    'modpacks',
    'minecraft-versions',
    'minecraft-players',
    'schedule-presets',
    'crash-alerts',
    'world-transfer',
    'usage-history',
    'shop',
    'free-trials',
    'coupons',
    'token-packs',
    'referrals',
    'token-gifts',
    'daily-rewards',
    'support-tickets',
    'help-center',
    'status-page',
    'maintenance-notices',
    'public-server-pages',
    'server-discovery',
    'server-of-the-week',
    'sitemap',
    'ai-assistant',
    'ai-server-assistant',
    'ai-admin-assistant',
    'ai-crash-doctor',
    'ai-web-search',
    'playit-tunnels',
    'game-gateway',
    'minecraft-entrance',
] as const;

export type FeatureKey = (typeof FEATURE_KEYS)[number];

/** The error code the API answers with (404) for a route of a feature that is off. */
export const FEATURE_DISABLED_CODE = 'FeatureDisabledException';

/**
 * Whether a feature is on in the page bootstrap. A key the page does not carry counts as on:
 * the server always sends every feature, and the API refuses one that is off either way.
 */
export const isFeatureOn = (settings: Pick<SiteSettings, 'features'> | undefined, key: FeatureKey): boolean =>
    settings?.features?.[key] !== false;

const unsubscribed = () => {};

/**
 * The feature states of the site settings, following `setSiteSettingsQueryData` (the Features
 * section updates them when it switches one). Unlike `useSiteSettings` it never throws: without a
 * query client or a bootstrap (a component rendered on its own) every feature counts as on.
 */
function useFeatureStates(): SiteSettings['features'] {
    const queryClient = useContext(QueryClientContext);
    const subscribe = useCallback(
        (onChange: () => void) => queryClient?.getQueryCache().subscribe(onChange) ?? unsubscribed,
        [queryClient]
    );

    return useSyncExternalStore(
        subscribe,
        () => (queryClient?.getQueryData<SiteSettings>(siteSettingsQueryKey) ?? getBootstrapSiteSettings())?.features
    );
}

/** Whether a panel feature is on; hide its links, buttons and cards while it is not. */
export function useFeature(key: FeatureKey): boolean {
    return isFeatureOn({ features: useFeatureStates() }, key);
}

/** A checker for several features at once, e.g. to filter a list of tabs. */
export function useFeatureCheck(): (key: FeatureKey | undefined) => boolean {
    const features = useFeatureStates();

    return useCallback(
        (key: FeatureKey | undefined) => key === undefined || isFeatureOn({ features }, key),
        [features]
    );
}

/** Thrown by `requireFeature`; the route error screen says the feature is turned off. */
export class RouteFeatureOff extends Error {
    constructor(readonly feature: FeatureKey) {
        super('This feature is turned off.');
        this.name = 'RouteFeatureOff';
    }
}

/** A route `beforeLoad` that shows the "turned off" screen while any of the features is off. */
export const requireFeature =
    (...keys: FeatureKey[]) =>
    async ({ context }: { context: { queryClient: QueryClient } }): Promise<void> => {
        const settings = await context.queryClient.ensureQueryData(siteSettingsQueryOptions());
        const off = keys.find((key) => !isFeatureOn(settings, key));

        if (off !== undefined) {
            throw new RouteFeatureOff(off);
        }
    };

/** Whether an error is the API's answer for a feature that is switched off. */
export function isFeatureDisabledError(error: Error): boolean {
    if (error instanceof RouteFeatureOff) {
        return true;
    }

    if (!axios.isAxiosError<{ errors?: { code?: string }[] }>(error) || error.response?.status !== 404) {
        return false;
    }

    return error.response.data?.errors?.[0]?.code === FEATURE_DISABLED_CODE;
}
