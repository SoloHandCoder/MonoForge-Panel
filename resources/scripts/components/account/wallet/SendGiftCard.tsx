import { type ChangeEvent, useRef, useState } from 'react';
import { Gift } from 'lucide-react';
import { useFriends } from '@/api/account/friends/queries';
import {
    parseGiftTokens,
    useGifts,
    useSendGift,
    validateGift,
    type GiftDraft,
    type GiftProblems,
    type RecentGift,
} from '@/api/account/wallet/gifts';
import { formatTokens } from '@/api/account/wallet/queries';
import { newIdempotencyKey } from '@/api/store/queries';
import { httpErrorToHuman } from '@/api/http';
import Button from '@/components/elements/Button';
import Card from '@/components/elements/Card';
import { Dialog } from '@/components/elements/dialog';
import { ServerError } from '@/components/elements/ScreenBlock';
import Spinner from '@/components/elements/Spinner';
import { TextInput } from '@/components/form/controls';
import { useFeature } from '@/features';
import { formatDate } from '@/lib/dates';

const EMPTY: GiftDraft = { username: '', tokens: '', message: '' };

/** Friends' usernames offered as suggestions for the recipient field. */
function FriendSuggestions({ id }: { id: string }) {
    const { data } = useFriends();

    return (
        <datalist id={id}>
            {data?.attributes.friends.map((friend) => (
                <option key={friend.uuid} value={friend.username} />
            ))}
        </datalist>
    );
}

/** "Sent 250 tokens to alex" or "Received 40 tokens from sam". */
export const giftSummary = (gift: RecentGift): string =>
    gift.direction === 'sent'
        ? `Sent ${formatTokens(gift.tokens)} tokens to ${gift.username}`
        : `Received ${formatTokens(gift.tokens)} tokens from ${gift.username}`;

function RecentGifts({ gifts }: { gifts: RecentGift[] }) {
    if (gifts.length === 0) {
        return null;
    }

    return (
        <div className='mt-5 border-t border-border pt-4'>
            <h3 className='text-xs font-medium text-muted-foreground'>Recent gifts</h3>
            <ul className='mt-2 grid gap-2'>
                {gifts.slice(0, 5).map((gift) => (
                    <li key={gift.id} className='text-sm'>
                        <p className='truncate text-foreground'>{giftSummary(gift)}</p>
                        {gift.message !== null && (
                            <p className='break-words text-xs text-muted-foreground'>&ldquo;{gift.message}&rdquo;</p>
                        )}
                        <time dateTime={gift.created_at} className='text-xs text-muted-foreground'>
                            {formatDate(gift.created_at, 'MMM D, YYYY')}
                        </time>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/**
 * "Send a gift": tokens from the player's wallet to another player, by username (friends are
 * suggested), with an optional short message. A confirm step says that gifts are final.
 */
export default function SendGiftCard() {
    const friendsOn = useFeature('friends');
    const { data, error, refetch } = useGifts();
    const send = useSendGift();
    const [draft, setDraft] = useState<GiftDraft>(EMPTY);
    const [problems, setProblems] = useState<GiftProblems>({});
    const [confirming, setConfirming] = useState(false);
    // One key per confirmed gift: a retry of the same request is not sent twice.
    const keyRef = useRef('');

    if (error && !data) {
        return (
            <Card title='Send a gift' icon={Gift} className='animate-rise'>
                <ServerError message={httpErrorToHuman(error)} onRetry={() => void refetch()} />
            </Card>
        );
    }

    if (!data) {
        return (
            <Card title='Send a gift' icon={Gift} className='animate-rise'>
                <Spinner size='small' />
            </Card>
        );
    }

    const tokens = parseGiftTokens(draft.tokens) ?? 0;
    const update = (field: keyof GiftDraft) => (event: ChangeEvent<HTMLInputElement>) =>
        setDraft({ ...draft, [field]: event.target.value });
    const describedBy = (field: keyof GiftDraft, help?: string) => (problems[field] ? `gift-${field}-error` : help);
    const remaining =
        data.usage.remaining_tokens === null
            ? null
            : `You can send ${formatTokens(data.usage.remaining_tokens)} more tokens in the next 24 hours.`;

    return (
        <Card title='Send a gift' icon={Gift} className='animate-rise'>
            {data.problem === null ? (
                <form
                    noValidate
                    onSubmit={(event) => {
                        event.preventDefault();
                        const found = validateGift(draft, data.limits, data.balance);

                        setProblems(found);

                        if (Object.keys(found).length === 0) {
                            keyRef.current = newIdempotencyKey();
                            setConfirming(true);
                        }
                    }}
                >
                    <div className='grid gap-3'>
                        <div>
                            <label htmlFor='gift-username' className='text-sm text-muted-foreground'>
                                {data.limits.friends_only ? 'Friend' : 'Player'}
                            </label>
                            <TextInput
                                id='gift-username'
                                className='mt-1'
                                value={draft.username}
                                maxLength={191}
                                autoComplete='off'
                                spellCheck={false}
                                placeholder='Username'
                                list={friendsOn ? 'gift-friends' : undefined}
                                $hasError={!!problems.username}
                                aria-invalid={!!problems.username}
                                aria-describedby={describedBy('username')}
                                onChange={update('username')}
                            />
                            {friendsOn && <FriendSuggestions id='gift-friends' />}
                            {problems.username && (
                                <p id='gift-username-error' className='mt-1 text-sm text-destructive'>
                                    {problems.username}
                                </p>
                            )}
                        </div>
                        <div>
                            <label htmlFor='gift-tokens' className='text-sm text-muted-foreground'>
                                Tokens
                            </label>
                            <TextInput
                                id='gift-tokens'
                                className='mt-1'
                                value={draft.tokens}
                                inputMode='numeric'
                                autoComplete='off'
                                placeholder={`${data.limits.min_tokens} to ${data.limits.max_tokens}`}
                                $hasError={!!problems.tokens}
                                aria-invalid={!!problems.tokens}
                                aria-describedby={describedBy('tokens', 'gift-tokens-help')}
                                onChange={update('tokens')}
                            />
                            {problems.tokens ? (
                                <p id='gift-tokens-error' className='mt-1 text-sm text-destructive'>
                                    {problems.tokens}
                                </p>
                            ) : (
                                <p id='gift-tokens-help' className='mt-1 text-xs text-muted-foreground'>
                                    {remaining ?? `Up to ${formatTokens(data.limits.max_tokens)} tokens a gift.`}
                                </p>
                            )}
                        </div>
                        <div>
                            <label htmlFor='gift-message' className='text-sm text-muted-foreground'>
                                Message (optional)
                            </label>
                            <TextInput
                                id='gift-message'
                                className='mt-1'
                                value={draft.message}
                                maxLength={data.limits.message_length}
                                autoComplete='off'
                                $hasError={!!problems.message}
                                aria-invalid={!!problems.message}
                                aria-describedby={describedBy('message')}
                                onChange={update('message')}
                            />
                            {problems.message && (
                                <p id='gift-message-error' className='mt-1 text-sm text-destructive'>
                                    {problems.message}
                                </p>
                            )}
                        </div>
                    </div>
                    <div className='mt-4 flex justify-end'>
                        <Button type='submit' disabled={send.isPending}>
                            Send gift
                        </Button>
                    </div>
                </form>
            ) : (
                <p className='text-sm text-muted-foreground'>{data.problem}</p>
            )}
            <RecentGifts gifts={data.recent} />
            <Dialog.Confirm
                open={confirming}
                onClose={() => setConfirming(false)}
                title='Send this gift?'
                confirm='Send gift'
                pending={send.isPending}
                onConfirmed={() => {
                    send.mutate(
                        {
                            body: {
                                username: draft.username.trim(),
                                tokens,
                                message: draft.message.trim() === '' ? undefined : draft.message.trim(),
                                idempotency_key: keyRef.current,
                            },
                        },
                        {
                            onSuccess: () => {
                                setDraft(EMPTY);
                                setConfirming(false);
                            },
                            onError: () => setConfirming(false),
                        }
                    );
                }}
            >
                <p className='text-sm text-muted-foreground'>
                    {formatTokens(tokens)} tokens go from your wallet to {draft.username.trim()}. Gifts are final: they
                    cannot be undone or refunded.
                </p>
            </Dialog.Confirm>
        </Card>
    );
}
