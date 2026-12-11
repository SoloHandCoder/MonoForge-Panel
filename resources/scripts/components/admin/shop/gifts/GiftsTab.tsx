import { useState } from 'react';
import {
    useAdminGifts,
    useGiftSettings,
    useSaveGiftSettings,
    type AdminGift,
    type GiftSettings,
} from '@/api/admin/shop/gifts';
import { httpErrorToHuman } from '@/api/http';
import Button from '@/components/elements/Button';
import Card from '@/components/elements/Card';
import { ServerError } from '@/components/elements/ScreenBlock';
import Spinner from '@/components/elements/Spinner';
import { Form, useAppForm } from '@/components/form';
import { formatDate } from '@/lib/dates';

const MAX_TOKENS = 1_000_000;

/** A number field's check: a whole number between min and max. */
export const giftLimitProblem = (value: number | null, min: number, max: number): string | undefined =>
    value === null || !Number.isInteger(value) || value < min || value > max
        ? `Between ${min.toLocaleString('en-US')} and ${max.toLocaleString('en-US')}.`
        : undefined;

function SettingsForm({ settings }: { settings: GiftSettings }) {
    const save = useSaveGiftSettings();
    const form = useAppForm({
        defaultValues: {
            min: settings.min_tokens as number | null,
            max: settings.max_tokens as number | null,
            daily: settings.daily_tokens as number | null,
            gifts: settings.daily_gifts as number | null,
            received: settings.daily_received_tokens as number | null,
            age: settings.min_account_age_days as number | null,
            friendsOnly: settings.friends_only,
            sameNetwork: settings.block_same_network,
        },
        onSubmit: async ({ value }) => {
            try {
                await save.mutateAsync({
                    body: {
                        min_tokens: value.min ?? 1,
                        max_tokens: value.max ?? 1,
                        daily_tokens: value.daily ?? 0,
                        daily_gifts: value.gifts ?? 0,
                        daily_received_tokens: value.received ?? 0,
                        min_account_age_days: value.age ?? 0,
                        friends_only: value.friendsOnly,
                        block_same_network: value.sameNetwork,
                    },
                });
            } catch {
                // Error toast is handled by the mutation.
            }
        },
    });

    return (
        <Card title='Gift limits'>
            <Form form={form} className='m-0'>
                <div className='grid gap-5'>
                    <div className='grid gap-5 sm:grid-cols-2'>
                        <form.AppField
                            name='min'
                            validators={{
                                onChangeListenTo: ['max'],
                                onChange: ({ value, fieldApi }) =>
                                    giftLimitProblem(value, 1, fieldApi.form.getFieldValue('max') ?? MAX_TOKENS),
                            }}
                        >
                            {(field) => <field.NumberField label='Smallest gift (tokens)' min={1} max={MAX_TOKENS} />}
                        </form.AppField>
                        <form.AppField
                            name='max'
                            validators={{ onChange: ({ value }) => giftLimitProblem(value, 1, MAX_TOKENS) }}
                        >
                            {(field) => <field.NumberField label='Largest gift (tokens)' min={1} max={MAX_TOKENS} />}
                        </form.AppField>
                        <form.AppField
                            name='daily'
                            validators={{ onChange: ({ value }) => giftLimitProblem(value, 0, MAX_TOKENS) }}
                        >
                            {(field) => (
                                <field.NumberField
                                    label='Tokens a player may send in 24 hours'
                                    description='0 is no limit.'
                                    min={0}
                                    max={MAX_TOKENS}
                                />
                            )}
                        </form.AppField>
                        <form.AppField
                            name='gifts'
                            validators={{ onChange: ({ value }) => giftLimitProblem(value, 0, 1000) }}
                        >
                            {(field) => (
                                <field.NumberField
                                    label='Gifts a player may send in 24 hours'
                                    description='0 is no limit.'
                                    min={0}
                                    max={1000}
                                />
                            )}
                        </form.AppField>
                        <form.AppField
                            name='received'
                            validators={{ onChange: ({ value }) => giftLimitProblem(value, 0, MAX_TOKENS) }}
                        >
                            {(field) => (
                                <field.NumberField
                                    label='Gifted tokens a player may receive in 24 hours'
                                    description='0 is no limit. Stops many new accounts pooling tokens into one.'
                                    min={0}
                                    max={MAX_TOKENS}
                                />
                            )}
                        </form.AppField>
                        <form.AppField
                            name='age'
                            validators={{ onChange: ({ value }) => giftLimitProblem(value, 0, 365) }}
                        >
                            {(field) => (
                                <field.NumberField label='Account age to send gifts (days)' min={0} max={365} />
                            )}
                        </form.AppField>
                    </div>
                    <form.AppField name='friendsOnly'>
                        {(field) => (
                            <field.SwitchField
                                label='Friends only'
                                description='Gifts may only go to players on the sender’s friends list.'
                            />
                        )}
                    </form.AppField>
                    <form.AppField name='sameNetwork'>
                        {(field) => (
                            <field.SwitchField
                                label='Refuse gifts within one network'
                                description='A gift to an account that signed up from the sender’s network (/24 or /48) is refused, which stops most alt accounts.'
                            />
                        )}
                    </form.AppField>
                    <p className='text-xs text-muted-foreground'>
                        Gifts are final, like every token: they are not refunded or taken back. Turn gifts on under
                        Settings &gt; General &gt; Features once these limits suit you.
                    </p>
                </div>
                <div className='mt-6 flex justify-end'>
                    <form.AppForm>
                        <form.SubmitButton>Save settings</form.SubmitButton>
                    </form.AppForm>
                </div>
            </Form>
        </Card>
    );
}

function GiftRow({ gift }: { gift: AdminGift }) {
    return (
        <tr className='border-t border-border align-top'>
            <td className='py-2 pr-3 text-sm'>
                <p className='truncate text-foreground'>{gift.sender.username}</p>
                <p className='truncate text-xs text-muted-foreground'>{gift.sender.email ?? 'Deleted account'}</p>
            </td>
            <td className='py-2 pr-3 text-sm'>
                <p className='truncate text-foreground'>{gift.recipient.username}</p>
                <p className='truncate text-xs text-muted-foreground'>{gift.recipient.email ?? 'Deleted account'}</p>
            </td>
            <td className='py-2 pr-3 text-sm tabular-nums text-foreground'>{gift.tokens.toLocaleString('en-US')}</td>
            <td className='py-2 text-sm'>
                {gift.message !== null && <p className='max-w-xs break-words text-muted-foreground'>{gift.message}</p>}
                <time dateTime={gift.created_at} className='text-xs text-muted-foreground'>
                    {formatDate(gift.created_at, 'MMM D, YYYY HH:mm')}
                </time>
            </td>
        </tr>
    );
}

function GiftLog() {
    const [page, setPage] = useState(1);
    const { data, error, refetch } = useAdminGifts(page);

    return (
        <Card title='Gift log'>
            {error && <ServerError message={httpErrorToHuman(error)} onRetry={() => void refetch()} />}
            {!data && !error && <Spinner size='large' centered />}
            {data && data.data.length === 0 && <p className='text-sm text-muted-foreground'>No gifts yet.</p>}
            {data && data.data.length > 0 && (
                <div className='relative overflow-x-auto'>
                    <table className='w-full min-w-[36rem] text-left'>
                        <thead>
                            <tr className='text-xs text-muted-foreground'>
                                <th className='pb-2 font-medium'>From</th>
                                <th className='pb-2 font-medium'>To</th>
                                <th className='pb-2 font-medium'>Tokens</th>
                                <th className='pb-2 font-medium'>Message</th>
                            </tr>
                        </thead>
                        <tbody>
                            {data.data.map((gift) => (
                                <GiftRow key={gift.id} gift={gift} />
                            ))}
                        </tbody>
                    </table>
                    {data.meta.last_page > 1 && (
                        <div className='mt-3 flex items-center justify-end gap-2 text-sm'>
                            <Button.Text
                                type='button'
                                size='xsmall'
                                disabled={page <= 1}
                                onClick={() => setPage(page - 1)}
                            >
                                Previous
                            </Button.Text>
                            <span className='tabular-nums text-muted-foreground'>
                                {page} / {data.meta.last_page}
                            </span>
                            <Button.Text
                                type='button'
                                size='xsmall'
                                disabled={page >= data.meta.last_page}
                                onClick={() => setPage(page + 1)}
                            >
                                Next
                            </Button.Text>
                        </div>
                    )}
                </div>
            )}
        </Card>
    );
}

/** Shop → Gifts: the limits of gift tokens and the log of every gift sent. */
export default function GiftsTab() {
    const { data, error, refetch } = useGiftSettings();

    return (
        <div className='grid gap-6'>
            {error && <ServerError message={httpErrorToHuman(error)} onRetry={() => void refetch()} />}
            {!data && !error && <Spinner size='large' centered />}
            {data && <SettingsForm settings={data} />}
            <GiftLog />
        </div>
    );
}
