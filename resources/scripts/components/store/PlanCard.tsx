import type { CSSProperties } from 'react';
import { Link } from '@tanstack/react-router';
import {
    Archive,
    ArrowRight,
    Cpu,
    Database,
    Gift,
    HardDrive,
    MemoryStick,
    Network,
    type LucideIcon,
} from 'lucide-react';
import type { StoreLocation, StorePlan } from '@/api/store/types';
import Badge from '@/components/elements/Badge';
import Icon from '@/components/elements/Icon';
import { cpu, fromPerMonth, megabytes } from '@/components/store/storeFormat';
import { tryFreeLabel, type PlanTrial } from '@/components/store/useTrial';

/** The dashboard's server card language: a flat panel whose border answers hover and focus. */
export const storeCardClass =
    'group relative flex min-w-0 animate-rise flex-col rounded-lg border border-border bg-card p-6 transition-colors duration-150 hover:border-input-border focus-within:border-input-border';

function Spec({ icon, children }: { icon: LucideIcon; children: string }) {
    return (
        <li className='flex items-center gap-2.5 text-sm text-foreground'>
            <Icon icon={icon} className='size-4 shrink-0 text-muted-foreground' aria-hidden />
            {children}
        </li>
    );
}

export function EggAvatars({ plan }: { plan: StorePlan }) {
    const shown = plan.eggs.slice(0, 4);
    const more = plan.eggs.length - shown.length;

    if (shown.length === 0) {
        return null;
    }

    return (
        <div
            className='flex min-w-0 items-center gap-2'
            aria-label={`Games: ${plan.eggs.map((egg) => egg.name).join(', ')}`}
        >
            <div className='flex -space-x-2'>
                {shown.map((egg) => (
                    <span
                        key={egg.id}
                        title={egg.name}
                        className='grid size-7 place-items-center overflow-hidden rounded-full border-2 border-card bg-secondary text-xs font-medium text-foreground'
                    >
                        {egg.image ? (
                            <img src={egg.image} alt='' className='size-full object-cover' loading='lazy' />
                        ) : (
                            egg.name.slice(0, 2).toUpperCase()
                        )}
                    </span>
                ))}
            </div>
            <span className='truncate text-xs text-muted-foreground'>
                {shown.length === 1 ? shown[0].name : `${shown.length + more} games`}
            </span>
        </div>
    );
}

/** A plan in the store grid: its lowest monthly price, its resources and its games. */
export default function PlanCard({
    plan,
    locations,
    index,
    cheapest,
    discount,
    trial = null,
}: {
    plan: StorePlan;
    locations: StoreLocation[];
    index: number;
    cheapest: boolean;
    discount: number;
    /** The plan's free trial, shown as "Try free" when this player may start it. */
    trial?: PlanTrial | null;
}) {
    const price = fromPerMonth(plan, locations);

    return (
        <article
            className={storeCardClass}
            style={{ '--rise-delay': `${Math.min(index * 0.08, 0.6)}s` } as CSSProperties}
            aria-labelledby={`plan-${plan.id}-name`}
        >
            <div className='flex items-start justify-between gap-3'>
                <h3 id={`plan-${plan.id}-name`} className='font-header text-lg font-medium text-foreground'>
                    {plan.name}
                </h3>
                {cheapest && (
                    <Badge tone='neutral' variant='soft' size='sm'>
                        Lowest price
                    </Badge>
                )}
            </div>
            {plan.description && <p className='mt-1 line-clamp-2 text-sm text-muted-foreground'>{plan.description}</p>}
            <p className='mt-4 flex flex-wrap items-baseline gap-x-1.5'>
                <span className='text-xs text-muted-foreground'>From</span>
                <span className='font-header text-3xl font-medium text-foreground tabular-nums'>
                    {price.toLocaleString('en-US')}
                </span>
                <span className='text-sm text-muted-foreground'>tokens / month</span>
            </p>
            {discount > 0 && (
                <p className='mt-1 text-xs text-muted-foreground'>Save up to {discount}% with a longer period</p>
            )}
            <ul className='mt-5 grid gap-2.5'>
                <Spec icon={MemoryStick}>{`${megabytes(plan.memory)} RAM`}</Spec>
                <Spec icon={HardDrive}>{`${megabytes(plan.disk)} storage`}</Spec>
                <Spec icon={Cpu}>{cpu(plan.cpu)}</Spec>
                <Spec icon={Archive}>{`${plan.backups} ${plan.backups === 1 ? 'backup' : 'backups'}`}</Spec>
                <Spec icon={Database}>{`${plan.databases} ${plan.databases === 1 ? 'database' : 'databases'}`}</Spec>
                {plan.allocations > 0 && (
                    <Spec
                        icon={Network}
                    >{`${plan.allocations} extra ${plan.allocations === 1 ? 'port' : 'ports'}`}</Spec>
                )}
            </ul>
            {trial?.eligible && (
                <Link
                    to='/store/$planId'
                    params={{ planId: String(plan.id) }}
                    hash='trial'
                    className='relative z-10 mt-5 inline-flex items-center justify-center gap-1.5 rounded-lg border border-input-border px-3.5 py-2 text-sm font-medium text-foreground no-underline transition-colors duration-150 hover:bg-secondary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring'
                >
                    <Icon icon={Gift} className='size-4 text-muted-foreground' aria-hidden />
                    {tryFreeLabel(trial.hours)}
                    <span className='sr-only'> ({plan.name})</span>
                </Link>
            )}
            <div className='mt-auto flex items-center justify-between gap-3 pt-6'>
                <EggAvatars plan={plan} />
                <Link
                    to='/store/$planId'
                    params={{ planId: String(plan.id) }}
                    className='inline-flex shrink-0 items-center gap-1.5 rounded-sm bg-primary px-3.5 py-1.5 text-sm font-medium text-primary-foreground no-underline transition-colors duration-150 after:absolute after:inset-0 after:rounded-lg hover:bg-primary/90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring'
                >
                    Choose
                    <Icon
                        icon={ArrowRight}
                        className='size-4 transition-transform duration-200 group-hover:translate-x-0.5'
                        aria-hidden
                    />
                    <span className='sr-only'> {plan.name}</span>
                </Link>
            </div>
        </article>
    );
}
