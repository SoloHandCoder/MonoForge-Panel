import type { FeaturedServer, WeeklyPick } from '@/api/public/serverOfTheWeek';
import { rise, useReveal } from './useReveal';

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
            className='home-wrap pb-[clamp(2rem,5vw,4rem)]'
        >
            <div className='home-grid gap-y-6 bg-(--home-surface) px-[clamp(1.25rem,3vw,2.5rem)] py-[clamp(1.75rem,4vw,3rem)]'>
                <div className='col-span-12 flex flex-col gap-3 lg:col-span-7'>
                    <h2 id='home-sotw-title' className='home-body home-muted home-rise font-semibold'>
                        Server of the week
                    </h2>
                    <p className='home-display home-rise break-words' style={rise(1)}>
                        {server.name}
                    </p>
                    {server.tagline !== '' && (
                        <p className='home-lead home-rise max-w-[40ch] break-words' style={rise(2)}>
                            {server.tagline}
                        </p>
                    )}
                </div>
                <div
                    className='home-rise col-span-12 flex flex-col gap-6 lg:col-span-4 lg:col-start-9 lg:self-end'
                    style={rise(3)}
                >
                    {details.length > 0 && (
                        <ul className='home-body home-muted m-0 flex list-none flex-wrap gap-x-5 gap-y-1 p-0'>
                            {details.map((fact) => (
                                <li key={fact}>{fact}</li>
                            ))}
                        </ul>
                    )}
                    <p className='home-body home-muted'>
                        {pick.source === 'admin'
                            ? 'Picked by our team this week.'
                            : 'The most voted server of last week on MonoForge.'}
                    </p>
                    <div className='flex flex-wrap items-center gap-x-6 gap-y-4'>
                        <a href={server.url} className='home-button'>
                            Visit the server<span className='sr-only'> {server.name}</span>
                        </a>
                        {browse && (
                            <a href='/servers' className='home-link'>
                                Browse all servers
                            </a>
                        )}
                    </div>
                </div>
            </div>
        </section>
    );
}

/**
 * The server of the week on the homepage, right under the first screen: its name large, its
 * tagline, a line of facts and the way to its page. In the page's own type and surface rather
 * than the owner's colours; the owner's text is shown as text. Renders nothing without a pick.
 */
export default function HomeServerOfTheWeek({ pick, browse }: { pick: WeeklyPick | null; browse: boolean }) {
    return pick ? <Featured pick={pick} browse={browse} /> : null;
}
