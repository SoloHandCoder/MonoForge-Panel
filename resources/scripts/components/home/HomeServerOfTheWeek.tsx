import type { FeaturedServer, WeeklyPick } from '@/api/public/serverOfTheWeek';
import { useReveal } from './useReveal';

/** What a visitor learns at a glance: the game, who is on and the votes, each only when the owner shows it. */
function facts(server: FeaturedServer): string[] {
    const list: string[] = [];

    if (server.game) {
        list.push(server.game.name);
    }

    if (server.sections.players && server.players) {
        list.push(`${server.players.online} of ${server.players.max} players online`);
    }

    if (server.sections.votes) {
        list.push(server.votes === 1 ? '1 vote' : `${server.votes} votes`);
    }

    return list;
}

/** Mounted only with a pick, so the entrance observer starts once there is something to show. */
function Featured({ pick, browse }: { pick: WeeklyPick; browse: boolean }) {
    const ref = useReveal<HTMLElement>();
    const { server } = pick;
    const details = facts(server);

    return (
        <section
            ref={ref}
            data-reveal
            aria-labelledby='home-sotw-title'
            className='home-wrap home-rise flex flex-col gap-6 pt-16 lg:flex-row lg:items-end lg:justify-between'
        >
            <div className='min-w-0 max-w-[52ch]'>
                <h2 id='home-sotw-title' className='home-body home-muted'>
                    Server of the week
                </h2>
                <p className='home-heading mt-1 break-words'>{server.name}</p>
                {server.tagline !== '' && <p className='home-body mt-1 break-words'>{server.tagline}</p>}
                <ul className='home-body home-muted mt-1 flex list-none flex-wrap gap-x-4 p-0'>
                    {details.map((fact) => (
                        <li key={fact}>{fact}</li>
                    ))}
                    <li>
                        {pick.source === 'admin'
                            ? 'Picked by our team this week.'
                            : 'The most voted server of last week on MonoForge.'}
                    </li>
                </ul>
            </div>
            <div className='flex shrink-0 items-center gap-6'>
                {browse && (
                    <a href='/servers' className='home-link'>
                        Browse all servers
                    </a>
                )}
                <a href={server.url} className='home-button home-button--quiet'>
                    Visit the server<span className='sr-only'> {server.name}</span>
                </a>
            </div>
        </section>
    );
}

/**
 * The server of the week, right under the first screen: its name, its tagline, a line of facts and
 * the way to its page, in the page's own type rather than the owner's colours. Nothing without a pick.
 */
export default function HomeServerOfTheWeek({ pick, browse }: { pick: WeeklyPick | null; browse: boolean }) {
    return pick ? <Featured pick={pick} browse={browse} /> : null;
}
