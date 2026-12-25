import { bytesToString } from '@/sdk';
import type { ServerListModel } from '@/sdk/theme';

export interface WelcomeStats {
    online: number;
    total: number;
    /** Memory of the servers with live stats; null until one has them. A null limit means unlimited. */
    memory: { used: number; limit: number | null } | null;
}

/** What the tiles show: servers running on the page, and the memory of every server with live stats. */
export function welcomeStats({ servers, totals }: ServerListModel): WelcomeStats {
    const ready = servers.flatMap(({ state }) => (state.kind === 'ready' ? [state.memory] : []));
    const used = ready.reduce((sum, { value }) => sum + value, 0);
    // One server without a limit makes the total unlimited.
    const limit = ready.some((each) => each.limit === 0) ? null : ready.reduce((sum, each) => sum + each.limit, 0);

    return {
        online: totals.runningOnPage,
        total: servers.length,
        memory: ready.length > 0 ? { used, limit } : null,
    };
}

const isLoaded = (model: ServerListModel) => !model.loading && model.pagination !== null;

/** The greeting after the username: only what the loaded list shows to be true. */
function greeting(model: ServerListModel, { online, total }: WelcomeStats): string {
    if (model.scope === 'others') {
        return ", here are other users' servers.";
    }

    if (!isLoaded(model) || online === 0) {
        return ', here are your servers.';
    }

    if (online === total) {
        return ', your worlds are running.';
    }

    return `, ${online} of your ${total} servers ${online === 1 ? 'is' : 'are'} online.`;
}

/** One line of greeting and, beside it, the numbers the loaded list shows to be true. */
export default function Welcome({ model }: { model: ServerListModel }) {
    const stats = welcomeStats(model);
    const { online, total, memory } = stats;

    return (
        <section
            data-part='welcome'
            className='mb-10 flex flex-col gap-3 sm:flex-row sm:items-baseline sm:justify-between'
        >
            {/* Not a heading: the page's one h1 is the "Servers" heading below. */}
            <p className='text-2xl font-medium tracking-tight text-balance text-foreground'>
                Hey {model.username}
                <span className='text-muted-foreground'>{greeting(model, stats)}</span>
            </p>
            {model.scope !== 'others' && isLoaded(model) && (
                <dl className='flex shrink-0 gap-5 text-sm tabular-nums'>
                    <div className='flex items-baseline gap-1.5'>
                        <dt className='order-2 text-muted-foreground'>servers online</dt>
                        <dd className='text-foreground'>
                            {online} / {total}
                        </dd>
                    </div>
                    {memory && (
                        <div className='flex items-baseline gap-1.5'>
                            <dt className='order-2 text-muted-foreground'>memory in use</dt>
                            <dd className='text-foreground'>
                                {bytesToString(memory.used)} /{' '}
                                {memory.limit === null ? '∞' : bytesToString(memory.limit)}
                            </dd>
                        </div>
                    )}
                </dl>
            )}
        </section>
    );
}
