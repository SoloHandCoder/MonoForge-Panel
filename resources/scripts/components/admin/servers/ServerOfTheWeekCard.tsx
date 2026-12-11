import { useAdminServerPageDiscovery } from '@/api/admin/servers/pageDiscovery';
import {
    type AdminServerOfTheWeekPick,
    featureServerOfTheWeekInput,
    useAdminServerOfTheWeek,
    useClearServerOfTheWeek,
    useFeatureServerOfTheWeek,
} from '@/api/admin/servers/serverOfTheWeek';
import Button from '@/components/elements/Button';
import TitledGreyBox from '@/components/elements/TitledGreyBox';
import { useFeature } from '@/features';
import { formatDate } from '@/lib/dates';

const descriptionClass = 'text-sm leading-relaxed text-card-foreground';

/** "the week of 7 Dec 2026", from the Monday the panel sends as YYYY-MM-DD. */
const weekOf = (weekStart: string): string => `the week of ${formatDate(`${weekStart}T00:00:00`, 'D MMM YYYY')}`;

const howPicked = (pick: AdminServerOfTheWeekPick): string => {
    if (pick.source === 'admin') {
        return pick.picked_by ? `picked by ${pick.picked_by}` : 'picked by an administrator';
    }

    return pick.votes === 1 ? 'picked from 1 vote' : `picked from ${pick.votes ?? 0} votes`;
};

const currentSummary = (current: AdminServerOfTheWeekPick | null, serverId: number): string => {
    if (!current) {
        return 'There is no server of the week right now. The next one is picked on Monday from the votes of the week before.';
    }

    if (current.server_id === serverId) {
        return `This server is the server of the week (${howPicked(current)}). It is featured at the top of the discovery page and the homepage until Monday.`;
    }

    return `The server of the week is ${current.name} (/s/${current.slug}, ${howPicked(current)}).`;
};

/** The latest picks, newest first, cleared ones marked. */
function History({ picks }: { picks: AdminServerOfTheWeekPick[] }) {
    if (picks.length === 0) {
        return null;
    }

    return (
        <div>
            <p className='mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase'>Latest picks</p>
            <ul className='flex flex-col gap-1 text-sm text-card-foreground'>
                {picks.map((pick) => (
                    <li key={pick.id} className='flex flex-wrap justify-between gap-x-3'>
                        <span className='min-w-0 break-words'>
                            {pick.url ? (
                                <a
                                    href={pick.url}
                                    target='_blank'
                                    rel='noopener noreferrer'
                                    className='text-accent underline'
                                >
                                    {pick.name}
                                </a>
                            ) : (
                                pick.name
                            )}
                            {pick.ended_at && <span className='text-muted-foreground'> (cleared)</span>}
                        </span>
                        <span className='text-muted-foreground'>
                            {weekOf(pick.week_start)}, {howPicked(pick)}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

const summaryOf = (weekly: ReturnType<typeof useAdminServerOfTheWeek>, serverId: number): string => {
    if (weekly.isError) {
        return 'The server of the week could not be loaded.';
    }

    return weekly.data ? currentSummary(weekly.data.current ?? null, serverId) : 'Loading the server of the week…';
};

/**
 * The server of the week on Admin > Servers > Manage: this week's pick, a button that features
 * this server instead (its owner is told), clearing the slot, and the latest picks.
 */
export default function ServerOfTheWeekCard({ serverId }: { serverId: number }) {
    const featureOn = useFeature('server-of-the-week');
    const weekly = useAdminServerOfTheWeek();
    const page = useAdminServerPageDiscovery(serverId);
    const feature = useFeatureServerOfTheWeek();
    const clear = useClearServerOfTheWeek();
    const current = weekly.data?.current ?? null;
    const listed = page.data?.listed === true;
    const isCurrent = current?.server_id === serverId;
    const busy = feature.isPending || clear.isPending;

    return (
        <TitledGreyBox
            title='Server of the Week'
            className='flex h-full flex-col'
            contentClassName='flex flex-1 flex-col p-0'
        >
            <div className='flex flex-1 flex-col gap-3 p-3'>
                <p className={descriptionClass}>{summaryOf(weekly, serverId)}</p>
                {!listed && page.data && (
                    <p className='text-sm text-muted-foreground'>
                        Only a server whose public page is listed on the discovery page can be featured.
                    </p>
                )}
                <History picks={(weekly.data?.history ?? []).slice(0, 5)} />
            </div>
            <div className='flex flex-wrap items-center justify-end gap-3 border-t border-border p-3'>
                {current && (
                    <Button color='grey' className='whitespace-nowrap' disabled={busy} onClick={() => clear.mutate({})}>
                        Clear this week
                    </Button>
                )}
                <Button
                    color='primary'
                    className='whitespace-nowrap'
                    disabled={!featureOn || !listed || isCurrent || busy}
                    onClick={() => feature.mutate(featureServerOfTheWeekInput(serverId))}
                >
                    {isCurrent ? 'Server of the week' : 'Make server of the week'}
                </Button>
            </div>
        </TitledGreyBox>
    );
}
