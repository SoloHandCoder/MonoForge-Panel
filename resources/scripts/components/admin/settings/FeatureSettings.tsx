import { useState } from 'react';
import {
    type PanelFeature,
    type PanelFeatureGroup,
    useAdminPanelFeatures,
    useSwitchPanelFeature,
} from '@/api/admin/settings/features';
import { httpErrorToHuman } from '@/api/http';
import { Dialog } from '@/components/elements/dialog';
import { ServerError } from '@/components/elements/ScreenBlock';
import Spinner from '@/components/elements/Spinner';
import TitledGreyBox from '@/components/elements/TitledGreyBox';
import Switch from '@/components/ui/Switch';

/** The features that stop working with this one: those that require it, directly or through another, and are on. */
export function dependentsOf(key: PanelFeature['key'], features: readonly PanelFeature[]): PanelFeature[] {
    const found: PanelFeature[] = [];

    for (const feature of features) {
        if (feature.requires === key && feature.enabled) {
            found.push(feature, ...dependentsOf(feature.key, features));
        }
    }

    return found;
}

/** Why a feature whose switch is on is still not in effect, or how its switch is shared. */
function featureNote(feature: PanelFeature, features: readonly PanelFeature[]): string | null {
    if (feature.locked) {
        return 'Set in the environment file; it cannot be changed here.';
    }

    if (feature.enabled && !feature.active && feature.requires) {
        const needed = features.find((each) => each.key === feature.requires);

        return `Off while ${needed?.label ?? feature.requires} is off.`;
    }

    return null;
}

interface FeatureRowProps {
    feature: PanelFeature;
    features: readonly PanelFeature[];
    pending: boolean;
    onSwitch: (feature: PanelFeature, enabled: boolean) => void;
}

function FeatureRow({ feature, features, pending, onSwitch }: FeatureRowProps) {
    const note = featureNote(feature, features);

    return (
        <li className='py-3 first:pt-0 last:pb-0'>
            <Switch
                label={feature.label}
                description={feature.description}
                checked={feature.enabled}
                disabled={pending || feature.locked}
                onChange={(enabled) => onSwitch(feature, enabled)}
            />
            {note && <p className='mt-1 text-xs text-muted-foreground'>{note}</p>}
        </li>
    );
}

export function FeatureSettingsGroups({ groups }: { groups: readonly PanelFeatureGroup[] }) {
    const { switchFeature, isPending } = useSwitchPanelFeature();
    const [confirming, setConfirming] = useState<PanelFeature | null>(null);
    const features = groups.flatMap((group) => group.features);
    const dependents = confirming ? dependentsOf(confirming.key, features) : [];

    const onSwitch = (feature: PanelFeature, enabled: boolean) => {
        // Switching off something with live data, or that others need, is confirmed first.
        if (!enabled && (feature.offWarning !== null || dependentsOf(feature.key, features).length > 0)) {
            setConfirming(feature);

            return;
        }

        void switchFeature(feature, enabled);
    };

    return (
        <>
            <TitledGreyBox title='Features' className='mt-6'>
                <p className='mb-4 text-sm text-muted-foreground'>
                    A feature that is off disappears from every player menu and page, and its API answers that it is
                    turned off, even to API keys. Its admin pages stay, so you can set it up before turning it on.
                    Nothing is deleted: turning it back on restores everything.
                </p>
                <div className='grid gap-6'>
                    {groups
                        .filter((group) => group.features.length > 0)
                        .map((group) => (
                            <section key={group.key} aria-labelledby={`feature-group-${group.key}`}>
                                <h3
                                    id={`feature-group-${group.key}`}
                                    className='mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground'
                                >
                                    {group.label}
                                </h3>
                                <ul className='divide-y divide-border'>
                                    {group.features.map((feature) => (
                                        <FeatureRow
                                            key={feature.key}
                                            feature={feature}
                                            features={features}
                                            pending={isPending}
                                            onSwitch={onSwitch}
                                        />
                                    ))}
                                </ul>
                            </section>
                        ))}
                </div>
            </TitledGreyBox>
            <Dialog.Confirm
                open={confirming !== null}
                onClose={() => setConfirming(null)}
                title={confirming ? `Turn off ${confirming.label}?` : ''}
                confirm='Turn off'
                pending={isPending}
                onConfirmed={() => {
                    if (confirming) {
                        void switchFeature(confirming, false).then(() => setConfirming(null));
                    }
                }}
            >
                {confirming?.offWarning && <p>{confirming.offWarning}</p>}
                {dependents.length > 0 && (
                    <p className='mt-2'>
                        While it is off, these stop too: {dependents.map((feature) => feature.label).join(', ')}.
                    </p>
                )}
            </Dialog.Confirm>
        </>
    );
}

/** Admin > Settings > General > Features: every switchable panel feature, by group. */
export default function FeatureSettings() {
    const { data, error, refetch } = useAdminPanelFeatures();

    if (error && !data) {
        return <ServerError message={httpErrorToHuman(error)} onRetry={() => refetch()} />;
    }

    return data ? <FeatureSettingsGroups groups={data} /> : <Spinner size='large' centered />;
}
