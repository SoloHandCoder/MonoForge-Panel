import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    adminGetPanelFeaturesOptions,
    adminGetPanelFeaturesQueryKey,
    adminUpdatePanelFeaturesMutation,
} from '@/api/generated/@tanstack/react-query.gen';
import type { AdminGetPanelFeaturesResponse } from '@/api/generated';
import { setSiteSettingsQueryData } from '@/api/settings/queries';
import { FEATURE_KEYS, type FeatureKey } from '@/features';
import { notifyHttpError } from '@/plugins/notifications';

/** A panel feature switch as Admin > Settings > General > Features shows it. */
export interface PanelFeature {
    key: FeatureKey;
    label: string;
    description: string;
    group: string;
    /** Its own switch. */
    enabled: boolean;
    /** In effect: its switch and those of the features it requires are on. */
    active: boolean;
    requires: FeatureKey | null;
    /** The switch is a setting the feature already had, edited on its own page too. */
    reusesSetting: boolean;
    /** Set in .env on a panel that reads its settings from the environment only. */
    locked: boolean;
    /** What switching it off does to live data; confirmed first. */
    offWarning: string | null;
}

export interface PanelFeatureGroup {
    key: string;
    label: string;
    features: PanelFeature[];
}

const isFeatureKey = (key: string | null | undefined): key is FeatureKey =>
    (FEATURE_KEYS as readonly string[]).includes(key ?? '');

/** The features by group, in the order the server lists them; keys this build does not know are left out. */
export const toPanelFeatureGroups = (response: AdminGetPanelFeaturesResponse): PanelFeatureGroup[] => {
    const features = (response.features ?? []).flatMap((feature): PanelFeature[] =>
        isFeatureKey(feature.key)
            ? [
                  {
                      key: feature.key,
                      label: feature.label ?? feature.key,
                      description: feature.description ?? '',
                      group: feature.group ?? '',
                      enabled: feature.enabled ?? false,
                      active: feature.active ?? false,
                      requires: isFeatureKey(feature.requires) ? feature.requires : null,
                      reusesSetting: feature.reuses_setting ?? false,
                      locked: feature.locked ?? false,
                      offWarning: feature.off_warning ?? null,
                  },
              ]
            : []
    );

    return (response.groups ?? []).map((group) => ({
        key: group.key ?? '',
        label: group.label ?? '',
        features: features.filter((feature) => feature.group === group.key),
    }));
};

/** Whether each feature is in effect, as the page bootstrap carries it. */
const activeStates = (response: AdminGetPanelFeaturesResponse): Partial<Record<FeatureKey, boolean>> =>
    Object.fromEntries(
        (response.features ?? []).flatMap((feature) =>
            isFeatureKey(feature.key) ? [[feature.key, feature.active ?? false]] : []
        )
    );

export const adminPanelFeaturesQueryOptions = () => adminGetPanelFeaturesOptions();

export const useAdminPanelFeatures = () =>
    useQuery({ ...adminPanelFeaturesQueryOptions(), select: toPanelFeatureGroups });

/** Switches one feature; the navigation follows at once, the rest of the panel on the next page load. */
export const useSwitchPanelFeature = () => {
    const queryClient = useQueryClient();
    const mutation = useMutation({
        ...adminUpdatePanelFeaturesMutation(),
        onSuccess: (response) => {
            queryClient.setQueryData(adminGetPanelFeaturesQueryKey(), response);
            setSiteSettingsQueryData(queryClient, (settings) => ({
                ...settings,
                features: { ...settings.features, ...activeStates(response) },
            }));
        },
        onError: (error) => notifyHttpError(error, 'Unable to switch the feature'),
    });

    return {
        ...mutation,
        switchFeature: async (feature: Pick<PanelFeature, 'key' | 'label'>, enabled: boolean) => {
            try {
                await mutation.mutateAsync({ body: { switches: [{ key: feature.key, enabled }] } });
                toast.success(`${feature.label} turned ${enabled ? 'on' : 'off'}`);
            } catch {
                // The error toast is handled by the mutation.
            }
        },
    };
};
