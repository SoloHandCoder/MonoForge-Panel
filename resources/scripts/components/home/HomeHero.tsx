import { useId, useState, type CSSProperties, type ReactNode } from 'react';
import { ENTRANCE_DOMAIN, liveSlug, NAME_MAX, serverAddress } from './serverAddress';

/** The example server the page shows before anything is typed. */
export const EXAMPLE_SLUG = 'friday-survival';

type Tone = 'info' | 'chat' | 'done';

/** A Paper server starting and two friends joining, as the panel's console shows it. */
const LOG: { time: string; tone: Tone; text: string }[] = [
    { time: '19:58:02', tone: 'info', text: 'Starting minecraft server version 1.21.4' },
    { time: '19:58:05', tone: 'info', text: 'Preparing level "world"' },
    { time: '19:58:09', tone: 'done', text: 'Done (6.214s)! For help, type "help"' },
    { time: '20:01:47', tone: 'info', text: 'mira_builds joined the game' },
    { time: '20:02:13', tone: 'chat', text: '<mira_builds> anyone up for the nether tonight?' },
    { time: '20:03:30', tone: 'info', text: 'tom_on_a_boat joined the game' },
    { time: '20:03:41', tone: 'chat', text: '<tom_on_a_boat> bringing the boat obviously' },
];

const step = (index: number) => ({ '--i': index }) as CSSProperties;

/** A crop of the server console, drawn in HTML as the panel draws it, under the name the visitor typed. */
export function ConsoleFragment({ slug }: { slug: string }) {
    return (
        <div
            data-ui
            role='img'
            aria-label={`The panel's console for the server ${slug}: Paper 1.21.4 starts, then two players join and chat.`}
            className='flex w-full flex-col'
        >
            <div className='ui-bar'>
                <span className='ui-dot' aria-hidden />
                <span className='min-w-0 truncate font-medium'>{slug}</span>
                <span className='ui-muted ml-auto shrink-0'>2 / 20 players</span>
            </div>
            <pre className='ui-code m-0 overflow-hidden px-4 py-4 whitespace-pre'>
                {LOG.map((line, index) => (
                    <span key={line.time} className='home-log-line block' style={step(index)}>
                        <span className='t-time'>{line.time} </span>
                        <span className={`t-${line.tone}`}>{line.text}</span>
                    </span>
                ))}
            </pre>
        </div>
    );
}

/**
 * The first screen: what MonoForge is, and the one thing a visitor can try. A name typed into the
 * large address becomes the address friends join at, and the console below starts under that name.
 */
export default function HomeHero({ action, from }: { action: ReactNode; from: number | null }) {
    const id = useId();
    const [name, setName] = useState('');
    const shown = name === '' ? EXAMPLE_SLUG : name;
    const address = serverAddress(shown);

    return (
        <section aria-labelledby='home-title' className='home-hero home-wrap'>
            <div className='home-enter flex flex-col gap-6 lg:flex-row lg:items-end lg:justify-between'>
                <h1 id='home-title' className='home-title'>
                    Your own game server
                </h1>
                <p className='home-lead home-muted max-w-[38ch] lg:pb-2'>
                    Minecraft Java and Terraria on our own machines in Switzerland, paid in tokens that never expire.
                </p>
            </div>
            <div className='home-enter mt-12 lg:mt-20' style={step(1)}>
                <label htmlFor={id} className='home-body home-muted'>
                    Name it
                </label>
                <div className='home-name mt-2'>
                    <span className='home-name-field'>
                        {/* Gives the field the width of its text, so the domain follows the name. */}
                        <span aria-hidden>{shown}</span>
                        <input
                            id={id}
                            value={name}
                            maxLength={NAME_MAX}
                            placeholder={EXAMPLE_SLUG}
                            autoComplete='off'
                            autoCapitalize='none'
                            spellCheck={false}
                            aria-describedby={`${id}-said`}
                            onChange={(event) => setName(liveSlug(event.target.value))}
                        />
                    </span>
                    <span className='home-name-domain'>.{ENTRANCE_DOMAIN}</span>
                </div>
                <div className='mt-6 flex flex-col gap-6 sm:flex-row sm:items-center sm:justify-between'>
                    <p id={`${id}-said`} aria-live='polite' className='home-body home-muted max-w-[52ch]'>
                        {address.ok
                            ? `Your friends join here, if nobody has the name yet. Its page is /s/${address.slug}.`
                            : address.problem}
                    </p>
                    <div className='flex shrink-0 items-center gap-6'>
                        <a href='#plans' className='home-link'>
                            {from === null ? 'See the plans' : `From ${from.toLocaleString('en-US')} tokens a month`}
                        </a>
                        {action}
                    </div>
                </div>
            </div>
            <div className='home-enter mt-12 lg:mt-16' style={step(2)}>
                <ConsoleFragment slug={address.slug || EXAMPLE_SLUG} />
            </div>
        </section>
    );
}
