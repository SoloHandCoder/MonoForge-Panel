import { useState, type ReactNode } from 'react';
import type { PublicCategory, PublicPeriod, PublicPlan, PublicStorePlans } from '@/api/public/storePlans';
import { cpu, megabytes } from '@/components/store/storeFormat';

const integer = new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 });

/** "30 days" as "month", "90 days" as "3 months", "365 days" as "year"; other lengths in days. */
export function periodLabel(days: number): string {
    if (days === 30) {
        return 'month';
    }

    if (days === 365) {
        return 'year';
    }

    return days % 30 === 0 ? `${days / 30} months` : `${days} days`;
}

/** The plan's price for the period, if it is sold for that period. */
export const priceFor = (plan: PublicPlan, periodId: number | undefined) =>
    plan.prices.find((price) => price.periodId === periodId);

/** The lowest monthly price in a category, for the games. */
export function cheapestMonthly(category: PublicCategory): number | null {
    const monthly = category.plans
        .flatMap((plan) => plan.prices)
        .map((price) => Math.round((price.tokens * 30) / price.days));

    return monthly.length > 0 ? Math.min(...monthly) : null;
}

/** "2 GB memory, 10 GB storage, 1 CPU thread, 2 backups and 1 database." */
export function planIncludes(plan: PublicPlan): string {
    const parts = [
        `${megabytes(plan.memory)} memory`,
        `${megabytes(plan.disk)} storage`,
        cpu(plan.cpu),
        `${plan.backups} ${plan.backups === 1 ? 'backup' : 'backups'}`,
        `${plan.databases} ${plan.databases === 1 ? 'database' : 'databases'}`,
    ];

    return `${parts.slice(0, -1).join(', ')} and ${parts.at(-1)}.`;
}

/** One plan: its name, what it includes, its price for the period and the way to buy it. */
function PlanRow({
    plan,
    period,
    action,
}: {
    plan: PublicPlan;
    period: PublicPeriod;
    action: (plan: PublicPlan) => ReactNode;
}) {
    const price = priceFor(plan, period.id);

    return (
        <li className='home-plan'>
            <h3 className='home-heading'>{plan.name}</h3>
            <div className='home-body home-muted'>
                {plan.description && <p className='text-foreground'>{plan.description}</p>}
                <p>{planIncludes(plan)}</p>
                <p>Runs {plan.games.join(', ')}</p>
            </div>
            {price ? (
                <p className='home-plan-price'>
                    <span className='home-heading tabular-nums'>{integer.format(price.tokens)}</span>{' '}
                    <span className='home-body home-muted'>tokens / {periodLabel(price.days)}</span>
                    {price.days !== 30 && (
                        <span className='home-body home-muted block'>
                            About {integer.format((price.tokens * 30) / price.days)} a month
                        </span>
                    )}
                </p>
            ) : (
                <p className='home-body home-muted'>Not sold for this period</p>
            )}
            <div className='home-plan-action'>
                {plan.available ? action(plan) : <p className='home-body home-muted'>Sold out for now</p>}
            </div>
        </li>
    );
}

function Choice({
    label,
    options,
    value,
    onChange,
}: {
    label: string;
    options: { value: string; label: string }[];
    value: string;
    onChange: (value: string) => void;
}) {
    return (
        <div role='radiogroup' aria-label={label} className='flex flex-wrap gap-1'>
            {options.map((option) => (
                <button
                    key={option.value}
                    type='button'
                    role='radio'
                    aria-checked={option.value === value}
                    onClick={() => onChange(option.value)}
                    className='home-choice'
                >
                    {option.label}
                </button>
            ))}
        </div>
    );
}

/**
 * The live plans from the shop, one row each. A game switch when there are several games, a period
 * switch when there are several periods, and `action` draws the way to buy a plan.
 */
export default function HomePlans({
    data,
    loading,
    action,
    fallback,
}: {
    data: PublicStorePlans | undefined;
    loading: boolean;
    action: (plan: PublicPlan) => ReactNode;
    fallback: ReactNode;
}) {
    const [slug, setSlug] = useState<string | null>(null);
    const [periodId, setPeriodId] = useState<number | null>(null);

    if (loading) {
        return <p className='home-body home-muted'>Fetching today’s prices…</p>;
    }

    if (!data?.enabled || data.categories.length === 0 || data.periods.length === 0) {
        return fallback;
    }

    const category = data.categories.find((entry) => entry.slug === slug) ?? data.categories[0];
    const period = data.periods.find((entry) => entry.id === periodId) ?? data.periods[0];
    const plans = category.plans;

    return (
        <div className='flex flex-col gap-6'>
            <div className='flex flex-wrap items-end justify-between gap-x-10 gap-y-4'>
                {data.categories.length > 1 ? (
                    <Choice
                        label='Game'
                        options={data.categories.map((entry) => ({ value: entry.slug, label: entry.name }))}
                        value={category.slug}
                        onChange={setSlug}
                    />
                ) : (
                    <p className='home-body'>{category.name}</p>
                )}
                {data.periods.length > 1 && (
                    <Choice
                        label='Billing period'
                        options={data.periods.map((entry) => ({ value: String(entry.id), label: entry.name }))}
                        value={String(period.id)}
                        onChange={(value) => setPeriodId(Number(value))}
                    />
                )}
            </div>
            {plans.length === 0 ? (
                <p className='home-lead'>No plans in this game yet.</p>
            ) : (
                <ul className='home-plans'>
                    {plans.map((plan) => (
                        <PlanRow key={plan.id} plan={plan} period={period} action={action} />
                    ))}
                </ul>
            )}
        </div>
    );
}
