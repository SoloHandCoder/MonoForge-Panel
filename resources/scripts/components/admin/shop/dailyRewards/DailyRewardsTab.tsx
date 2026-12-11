import { httpErrorToHuman } from '@/api/http';
import {
    DAILY_REWARD_MAX_STREAK,
    DAILY_REWARD_MAX_TOKENS,
    DAILY_REWARD_MIN_STREAK,
    useAdminDailyRewards,
    useUpdateDailyRewards,
    type AdminDailyRewards,
    type DailyRewardClaimRow,
} from '@/api/admin/shop/dailyRewards';
import Card from '@/components/elements/Card';
import { ServerError } from '@/components/elements/ScreenBlock';
import Spinner from '@/components/elements/Spinner';
import { Form, useAppForm } from '@/components/form';
import { formatDate } from '@/lib/dates';

interface DailyRewardsFormValues {
    tokens: number | null;
    streak_days: number | null;
    streak_bonus_tokens: number | null;
    require_linked_account: boolean;
    require_customer: boolean;
}

const number = (value: number) => value.toLocaleString('en-US');

const between = (min: number, max: number) => ({
    onChange: ({ value }: { value: number | null }) =>
        value === null || !Number.isInteger(value) || value < min || value > max
            ? `Use a whole number between ${number(min)} and ${number(max)}.`
            : undefined,
});

function DailyRewardsForm({ data }: { data: AdminDailyRewards }) {
    const update = useUpdateDailyRewards();
    const defaultValues: DailyRewardsFormValues = { ...data.settings };
    const form = useAppForm({
        defaultValues,
        onSubmit: async ({ value }) => {
            try {
                await update.mutateAsync({
                    body: {
                        tokens: value.tokens ?? 1,
                        streak_days: value.streak_days ?? DAILY_REWARD_MIN_STREAK,
                        streak_bonus_tokens: value.streak_bonus_tokens ?? 0,
                        require_linked_account: value.require_linked_account,
                        require_customer: value.require_customer,
                    },
                });
            } catch {
                // Error toast is handled by the mutation.
            }
        },
    });

    return (
        <Form form={form}>
            <Card title='Daily rewards'>
                <div className='grid gap-5'>
                    <p className='text-sm text-muted-foreground'>
                        Players claim free tokens once a day (a calendar day in the panel&apos;s timezone) on their
                        dashboard and wallet page. Set the amounts here, then turn daily rewards on under Settings &gt;
                        Features.
                    </p>
                    <div className='grid gap-5 sm:grid-cols-3'>
                        <form.AppField name='tokens' validators={between(1, DAILY_REWARD_MAX_TOKENS)}>
                            {(field) => (
                                <field.NumberField
                                    label='Tokens a day'
                                    description='What every claim gives.'
                                    min={1}
                                    max={DAILY_REWARD_MAX_TOKENS}
                                />
                            )}
                        </form.AppField>
                        <form.AppField
                            name='streak_days'
                            validators={between(DAILY_REWARD_MIN_STREAK, DAILY_REWARD_MAX_STREAK)}
                        >
                            {(field) => (
                                <field.NumberField
                                    label='Streak length'
                                    description='Days in a row for the bonus; then the streak starts its next round.'
                                    min={DAILY_REWARD_MIN_STREAK}
                                    max={DAILY_REWARD_MAX_STREAK}
                                />
                            )}
                        </form.AppField>
                        <form.AppField name='streak_bonus_tokens' validators={between(0, DAILY_REWARD_MAX_TOKENS)}>
                            {(field) => (
                                <field.NumberField
                                    label='Streak bonus'
                                    description='Extra tokens on the last day of a streak; 0 is none.'
                                    min={0}
                                    max={DAILY_REWARD_MAX_TOKENS}
                                />
                            )}
                        </form.AppField>
                    </div>
                    <form.AppField name='require_linked_account'>
                        {(field) => (
                            <field.SwitchField
                                label='Require a linked Discord or Google account'
                                description='Keep this on: it is the main protection against farming tokens with new accounts. The panel does not verify email addresses.'
                            />
                        )}
                    </form.AppField>
                    <form.AppField name='require_customer'>
                        {(field) => (
                            <field.SwitchField
                                label='Only players with a server or a purchase'
                                description='Players must own a server or have bought something (tokens, a server or an add-on) to claim.'
                            />
                        )}
                    </form.AppField>
                    <p className='text-sm text-muted-foreground'>
                        Each account claims once a day, and so does each network (/24 or /48, the one claimed from and
                        the one the account signed up from) and each linked Discord or Google account, whichever account
                        it is on.
                    </p>
                    <div className='flex justify-end'>
                        <form.AppForm>
                            <form.SubmitButton>Save changes</form.SubmitButton>
                        </form.AppForm>
                    </div>
                </div>
            </Card>
        </Form>
    );
}

function StatsCard({ stats }: { stats: AdminDailyRewards['stats'] }) {
    const rows: [string, AdminDailyRewards['stats']['today']][] = [
        ['Today', stats.today],
        ['Last 7 days', stats.last_7_days],
        ['Last 30 days', stats.last_30_days],
    ];

    return (
        <Card title='Given away'>
            <dl className='grid gap-2 text-sm'>
                {rows.map(([label, totals]) => (
                    <div key={label} className='flex items-baseline justify-between gap-3'>
                        <dt className='text-muted-foreground'>{label}</dt>
                        <dd className='text-right font-medium text-foreground tabular-nums'>
                            {number(totals.tokens)} tokens
                            <span className='block text-xs font-normal text-muted-foreground'>
                                {number(totals.claims)} {totals.claims === 1 ? 'claim' : 'claims'}
                            </span>
                        </dd>
                    </div>
                ))}
            </dl>
        </Card>
    );
}

function ClaimItem({ claim }: { claim: DailyRewardClaimRow }) {
    return (
        <li className='flex flex-col gap-1 border-b border-border py-3 last:border-b-0 sm:flex-row sm:items-center sm:gap-4'>
            <div className='min-w-0 flex-1'>
                <p className='truncate font-medium text-foreground'>{claim.user?.username ?? 'Deleted account'}</p>
                <p className='truncate text-sm text-muted-foreground'>
                    {formatDate(claim.created_at, 'MMM D, YYYY HH:mm')} · day {claim.streak} of the streak
                </p>
            </div>
            <p className='text-sm text-foreground tabular-nums'>
                {number(claim.tokens + claim.bonus_tokens)} tokens
                {claim.bonus_tokens > 0 && (
                    <span className='text-muted-foreground'> (bonus {number(claim.bonus_tokens)})</span>
                )}
            </p>
        </li>
    );
}

/** Daily rewards: the amounts and rules, what they gave away and the latest claims. */
export default function DailyRewardsTab() {
    const { data, error, refetch } = useAdminDailyRewards();

    if (error && !data) {
        return <ServerError message={httpErrorToHuman(error)} onRetry={() => void refetch()} />;
    }

    if (!data) {
        return <Spinner size='large' centered />;
    }

    return (
        <div className='grid gap-6'>
            <div className='grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]'>
                <DailyRewardsForm data={data} />
                <div className='lg:self-start'>
                    <StatsCard stats={data.stats} />
                </div>
            </div>
            <Card title='Latest claims'>
                {data.claims.length === 0 ? (
                    <p className='text-sm text-muted-foreground'>No claims yet.</p>
                ) : (
                    <ul aria-label='Latest claims'>
                        {data.claims.map((claim) => (
                            <ClaimItem key={claim.id} claim={claim} />
                        ))}
                    </ul>
                )}
            </Card>
        </div>
    );
}
