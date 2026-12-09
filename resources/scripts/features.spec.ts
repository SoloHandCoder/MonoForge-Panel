import { QueryClient } from '@tanstack/react-query';
import { AxiosError, type AxiosResponse } from 'axios';
import { describe, expect, it } from 'vitest';
import { siteSettingsQueryKey } from '@/api/settings/queries';
import type { SiteSettings } from '@/api/settings/types';
import { isFeatureDisabledError, isFeatureOn, requireFeature, RouteFeatureOff } from '@/features';

const settings = (features: SiteSettings['features']): SiteSettings => ({
    name: 'Panel',
    locale: 'en',
    recaptcha: { enabled: false, siteKey: '' },
    features,
});

const apiError = (status: number, code: string) =>
    new AxiosError('Request failed', undefined, undefined, undefined, {
        status,
        data: { errors: [{ code, detail: 'x' }] },
    } as AxiosResponse);

describe('panel features', () => {
    it('reads the bootstrap, counting a feature the page does not carry as on', () => {
        expect(isFeatureOn(settings({ shop: false }), 'shop')).toBe(false);
        expect(isFeatureOn(settings({ shop: true }), 'shop')).toBe(true);
        expect(isFeatureOn(settings({}), 'shop')).toBe(true);
        expect(isFeatureOn(undefined, 'shop')).toBe(true);
    });

    it('stops a route of a feature that is off', async () => {
        const queryClient = new QueryClient();

        queryClient.setQueryData(siteSettingsQueryKey, settings({ shop: false, friends: true }));

        await expect(requireFeature('friends')({ context: { queryClient } })).resolves.toBeUndefined();
        await expect(requireFeature('friends', 'shop')({ context: { queryClient } })).rejects.toBeInstanceOf(
            RouteFeatureOff
        );
    });

    it('recognises the API answer for a feature that is off, and only that one', () => {
        expect(isFeatureDisabledError(apiError(404, 'FeatureDisabledException'))).toBe(true);
        expect(isFeatureDisabledError(apiError(404, 'NotFoundHttpException'))).toBe(false);
        expect(isFeatureDisabledError(apiError(403, 'FeatureDisabledException'))).toBe(false);
        expect(isFeatureDisabledError(new RouteFeatureOff('shop'))).toBe(true);
        expect(isFeatureDisabledError(new Error('boom'))).toBe(false);
    });
});
