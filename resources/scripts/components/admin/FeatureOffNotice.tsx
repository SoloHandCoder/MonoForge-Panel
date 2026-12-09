import { Link } from '@tanstack/react-router';
import { Alert } from '@/components/elements/alert';
import { type FeatureKey, useFeature } from '@/features';
import { cn } from '@/lib/cn';

/**
 * Shown on an admin page whose panel feature is switched off: the administrator can still set it
 * up, but players cannot use it until it is turned on. Renders nothing while the feature is on.
 */
export default function FeatureOffNotice({ feature, className }: { feature: FeatureKey; className?: string }) {
    if (useFeature(feature)) {
        return null;
    }

    return (
        <Alert type='warning' className={cn('mb-6 text-sm', className)}>
            Off — players can&apos;t use this.{' '}
            <Link to='/panel/settings' className='font-medium underline underline-offset-2'>
                Turn it on in Settings &gt; General &gt; Features
            </Link>
            .
        </Alert>
    );
}
