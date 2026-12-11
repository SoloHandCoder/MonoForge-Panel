import { Check, Gift } from 'lucide-react';
import { Button, Card, cn, Icon, Spinner } from '@/sdk';
import type { DailyRewardDay, ViewProps } from '@/sdk/theme';

const tokens = (count: number) => `${new Intl.NumberFormat('en-US').format(count)} ${count === 1 ? 'token' : 'tokens'}`;

/** Cycles longer than this show a bar instead of one mark per day. */
const MAX_MARKS = 10;

/** A tick once claimed, a gift on the bonus day, else the day's number. */
function DayContent({ day }: { day: DailyRewardDay }) {
    if (day.claimed) {
        return <Icon icon={Check} className='size-4' aria-hidden />;
    }

    if (day.bonus) {
        return <Icon icon={Gift} className='size-4' aria-hidden />;
    }

    return day.day;
}

function DayMark({ day }: { day: DailyRewardDay }) {
    return (
        <li
            className={cn(
                'flex size-9 shrink-0 items-center justify-center rounded-full border text-xs font-medium tabular-nums',
                day.claimed
                    ? 'border-primary bg-primary text-primary-foreground'
                    : 'border-border bg-muted/40 text-muted-foreground',
                day.today && !day.claimed && 'border-primary text-foreground',
                day.bonus && !day.claimed && 'border-dashed'
            )}
            aria-label={`Day ${day.day}: ${tokens(day.tokens)}${day.bonus ? ' with the streak bonus' : ''}${day.claimed ? ', claimed' : ''}${day.today ? ', today' : ''}`}
        >
            <DayContent day={day} />
        </li>
    );
}

function StreakTrack({ days }: { days: readonly DailyRewardDay[] }) {
    if (days.length === 0) {
        return null;
    }

    if (days.length > MAX_MARKS) {
        const done = days.filter((day) => day.claimed).length;

        return (
            <div
                role='progressbar'
                aria-label='Streak'
                aria-valuemin={0}
                aria-valuemax={days.length}
                aria-valuenow={done}
                className='mt-4 h-2 overflow-hidden rounded-full bg-muted'
            >
                <div
                    className='h-full rounded-full bg-primary motion-safe:transition-[width] motion-safe:duration-300'
                    style={{ width: `${(done / days.length) * 100}%` }}
                />
            </div>
        );
    }

    return (
        <ol aria-label='Streak' className='mt-4 flex flex-wrap gap-2'>
            {days.map((day) => (
                <DayMark key={day.day} day={day} />
            ))}
        </ol>
    );
}

/** What the card says under its title. */
function summary(model: ViewProps<'dashboard.dailyReward'>['model']): string {
    if (model.claimedToday) {
        return `Claimed today. Come back tomorrow for ${tokens(model.nextTokens)}${model.nextIsBonus ? ' with the streak bonus' : ''}.`;
    }

    if (model.reason) {
        return model.reason;
    }

    const bonus =
        model.streakBonus > 0
            ? ` Claim ${model.streakDays} days in a row for a bonus of ${tokens(model.streakBonus)}.`
            : '';

    return `Claim ${tokens(model.tokens)} every day.${bonus}`;
}

/** The summary, the streak and the claim button, or what stands in for them while loading. */
function RewardBody({ model }: Pick<ViewProps<'dashboard.dailyReward'>, 'model'>) {
    if (model.loading) {
        return <Spinner size='small' />;
    }

    if (model.failed) {
        return <p className='text-sm text-muted-foreground'>The daily reward could not be loaded.</p>;
    }

    return (
        <>
            <p className='text-sm text-muted-foreground' aria-live='polite'>
                {summary(model)}
            </p>
            <StreakTrack days={model.days} />
            {!model.claimedToday && (
                <Button
                    className='mt-4 w-full sm:w-auto'
                    disabled={!model.canClaim}
                    isLoading={model.claiming}
                    onClick={model.claim}
                >
                    {`Claim ${tokens(model.nextTokens)}`}
                </Button>
            )}
        </>
    );
}

/** The daily reward: the streak of this cycle and the claim button. Nothing while the feature is off. */
export default function DailyReward({ model, className }: ViewProps<'dashboard.dailyReward'>) {
    if (!model.available) {
        return null;
    }

    return (
        <Card
            title='Daily reward'
            icon={Gift}
            className={cn('animate-rise', className)}
            actions={
                model.streak > 0 && (
                    <span className='text-sm text-muted-foreground tabular-nums'>
                        {model.streak} {model.streak === 1 ? 'day' : 'days'} in a row
                    </span>
                )
            }
        >
            <RewardBody model={model} />
        </Card>
    );
}
