import './home.css';
import { Link } from '@tanstack/react-router';
import { useEffect, type ReactNode } from 'react';
import { LEGAL_DOCUMENT_IDS, useLegalDocuments } from '@/api/legal';
import { useServerOfTheWeek } from '@/api/public/serverOfTheWeek';
import { usePublicStorePlans, type PublicPlan } from '@/api/public/storePlans';
import { useSiteSettings } from '@/api/settings/queries';
import { LegalLink } from '@/components/legal/LegalLinks';
import { useFeature } from '@/features';
import MonoForgeMark from '@/themes/classic/views/brand/MonoForgeMark';
import { DISCORD_INVITE_URL } from '@/themes/classic/views/brand/links';
import { Main } from '@/views/a11y';
import { setPageTitle } from '@/views/pageTitle';
import HomeHero from './HomeHero';
import HomePanel from './HomePanel';
import HomePlans, { cheapestMonthly } from './HomePlans';
import HomeServerOfTheWeek from './HomeServerOfTheWeek';
import { rise, useReveal } from './useReveal';

export const HOME_TITLE = 'MonoForge | Game server hosting for Minecraft and Terraria';

const discordLink = { href: DISCORD_INVITE_URL, target: '_blank', rel: 'noopener noreferrer' } as const;

/** Where "Get started" goes: sign-up while the panel allows it, the sign-in page otherwise. */
function GetStarted({ className, children, plan }: { className: string; children: ReactNode; plan?: PublicPlan }) {
    const registration = useSiteSettings()?.registration?.enabled ?? false;

    if (registration) {
        return (
            <Link to='/auth/register' className={className}>
                {children}
            </Link>
        );
    }

    return (
        <Link to='/auth/login' search={plan ? { redirect: `/store/${plan.id}` } : {}} className={className}>
            {children}
        </Link>
    );
}

const NAV = [
    ['#plans', 'Plans'],
    ['#panel', 'Panel'],
    ['#faq', 'Questions'],
    ['/servers', 'Servers'],
] as const;

/** The plain top row: the wordmark, the sections, sign in and the one action. */
function Header() {
    const discoveryOn = useFeature('server-discovery');

    return (
        <header className='home-wrap flex h-18 items-center gap-6'>
            <a href='#top' className='flex items-center gap-2.5 font-medium text-(--home-ink) no-underline'>
                <MonoForgeMark className='size-7' />
                <span className='sr-only sm:not-sr-only'>MonoForge</span>
            </a>
            <nav aria-label='Homepage' className='ml-6 hidden items-center gap-6 md:flex'>
                {NAV.filter(([href]) => discoveryOn || href !== '/servers').map(([href, label]) => (
                    <a key={href} href={href} className='home-link home-link--muted'>
                        {label}
                    </a>
                ))}
            </nav>
            <div className='ml-auto flex items-center gap-5'>
                <Link to='/auth/login' className='home-link whitespace-nowrap'>
                    Sign in
                </Link>
                <GetStarted className='home-button home-button--small'>Get started</GetStarted>
            </div>
        </header>
    );
}

const FAQ: { question: string; answer: ReactNode }[] = [
    {
        question: 'How do tokens work?',
        answer: 'Tokens are the panel currency. Buy a pack in your wallet, then spend them on a server for the period you choose. Tokens never expire.',
    },
    {
        question: 'How fast is my server ready?',
        answer: 'Usually within a minute of checking out. The game is installed for you, so you only have to press start.',
    },
    {
        question: 'How do my friends join?',
        answer: 'Minecraft servers get an address of their own on play.monoforge.net, and every server has a playit.gg address. Share it and your friends connect straight away, with no port forwarding on your side.',
    },
    {
        question: 'Can I install mods and plugins?',
        answer: 'Yes. Install them from Modrinth and Hangar in a click, or upload your own and edit your files in the web file editor.',
    },
    {
        question: 'What happens when my period ends?',
        answer: 'The server renews from your token balance. If you run low you get a warning first, and you can top up at any time.',
    },
    {
        question: 'Where do the servers run?',
        answer: 'On our own machines in Switzerland. The status page shows how they are doing right now.',
    },
    {
        question: 'Can I get a refund?',
        answer: (
            <>
                Token purchases are final, but the tokens never expire. The details are in our{' '}
                <LegalLink document='refunds'>refund policy</LegalLink>.
            </>
        ),
    },
];

/** How paying works, in the order it happens. */
const PAYING: { lead: string; text: string }[] = [
    { lead: 'Buy tokens.', text: 'Packs are in your wallet, paid through Tebex. They never expire.' },
    { lead: 'Pick a plan.', text: 'Longer periods cost less a month, and some plans can be tried free first.' },
    { lead: 'Sleep for less.', text: 'With auto-sleep, the hours nobody plays cost less when the plan renews.' },
    { lead: 'Keep playing.', text: 'It renews from your balance, with a warning first if you run low.' },
];

function Paying() {
    const ref = useReveal<HTMLElement>();

    return (
        <section ref={ref} id='tokens' data-reveal aria-labelledby='tokens-title' className='home-section home-wrap'>
            <h2 id='tokens-title' className='home-display home-rise'>
                How paying works
            </h2>
            <ol className='mt-12 grid gap-x-8 gap-y-10 sm:grid-cols-2 lg:grid-cols-4'>
                {PAYING.map((part, index) => (
                    <li key={part.lead} className='home-rise' style={rise(index + 1)}>
                        <p className='home-lead'>{part.lead}</p>
                        <p className='home-body home-muted mt-2 max-w-[34ch]'>{part.text}</p>
                    </li>
                ))}
            </ol>
        </section>
    );
}

/** The questions, each opening its answer. */
function Faq() {
    const ref = useReveal<HTMLElement>();
    const helpOn = useFeature('help-center');

    return (
        <section
            ref={ref}
            id='faq'
            data-reveal
            aria-labelledby='faq-title'
            className='home-section home-wrap grid gap-y-12 lg:grid-cols-2'
        >
            <div>
                <h2 id='faq-title' className='home-display home-rise'>
                    Questions people ask
                </h2>
                {helpOn && (
                    <p className='home-body home-muted home-rise mt-4 max-w-[36ch]' style={rise(1)}>
                        The{' '}
                        <a href='/help' className='home-link'>
                            help center
                        </a>{' '}
                        has a guide for every part of the panel.
                    </p>
                )}
            </div>
            <div className='home-rise' style={rise(1)}>
                {FAQ.map((item) => (
                    <details key={item.question} className='home-question'>
                        <summary className='home-lead'>{item.question}</summary>
                        <div className='home-body home-muted max-w-[56ch] pb-5'>{item.answer}</div>
                    </details>
                ))}
            </div>
        </section>
    );
}

/** The close: every way on in one row, then the name at full width. */
function Footer() {
    const documents = useLegalDocuments();
    const statusOn = useFeature('status-page');
    const helpOn = useFeature('help-center');
    const discoveryOn = useFeature('server-discovery');
    const links = [
        discoveryOn && { href: '/servers', label: 'Discover servers' },
        helpOn && { href: '/help', label: 'Help center' },
        statusOn && { href: '/status', label: 'Status' },
    ].filter((link) => link !== false);

    return (
        <footer className='home-wrap overflow-hidden pt-24'>
            <div className='home-body flex flex-wrap gap-x-6 gap-y-3'>
                {links.map((link) => (
                    <a key={link.href} href={link.href} className='home-link home-link--muted'>
                        {link.label}
                    </a>
                ))}
                <a {...discordLink} className='home-link home-link--muted'>
                    Discord
                </a>
                {LEGAL_DOCUMENT_IDS.map((id) => (
                    <a
                        key={id}
                        href={documents[id].url}
                        target='_blank'
                        rel='noopener noreferrer'
                        className='home-link home-link--muted'
                    >
                        {{ terms: 'Terms', privacy: 'Privacy', refunds: 'Refunds' }[id]}
                    </a>
                ))}
                <p className='home-body home-muted sm:ml-auto'>
                    &copy; <span suppressHydrationWarning>{new Date().getFullYear()}</span> MonoForge, hosted in
                    Switzerland
                </p>
            </div>
            <svg viewBox='0 0 1000 176' role='img' aria-label='MonoForge' className='home-wordmark'>
                <text x='-4' y='172' textLength='996' lengthAdjust='spacingAndGlyphs'>
                    MonoForge
                </text>
            </svg>
        </footer>
    );
}

/** The plans, live from the shop. */
function Plans({ plans }: { plans: ReturnType<typeof usePublicStorePlans> }) {
    const ref = useReveal<HTMLElement>();

    return (
        <section ref={ref} id='plans' data-reveal aria-labelledby='plans-title' className='home-section home-wrap'>
            <h2 id='plans-title' className='home-display home-rise mb-10'>
                Plans and prices
            </h2>
            <div className='home-rise' style={rise(1)}>
                <HomePlans
                    data={plans.data}
                    loading={plans.isPending}
                    action={(plan) => (
                        <GetStarted plan={plan} className='home-button home-button--quiet'>
                            Choose<span className='sr-only'> {plan.name}</span>
                        </GetStarted>
                    )}
                    fallback={
                        <div className='flex flex-col gap-6 rounded-lg border border-border p-8 sm:flex-row sm:items-center sm:justify-between'>
                            <div>
                                <p className='home-lead'>New plans are being forged</p>
                                <p className='home-body home-muted mt-1'>
                                    Join our Discord to hear the moment they open.
                                </p>
                            </div>
                            <a {...discordLink} className='home-button home-button--quiet'>
                                Join the Discord
                            </a>
                        </div>
                    }
                />
            </div>
        </section>
    );
}

/**
 * The public homepage at "/" for visitors who are not signed in: an address to name, the live plans,
 * the panel, how paying works and the questions. Signed-in users get the dashboard.
 */
export default function HomePage() {
    const plans = usePublicStorePlans();
    const discoveryOn = useFeature('server-discovery');
    const serverOfTheWeek = useServerOfTheWeek();
    const lowest = (plans.data?.enabled ? plans.data.categories : [])
        .map(cheapestMonthly)
        .filter((price) => price !== null);

    useEffect(() => {
        setPageTitle(HOME_TITLE);
    }, []);

    return (
        <div id='top' className='home relative isolate min-h-svh overflow-x-clip'>
            <Header />
            <Main>
                <HomeHero
                    from={lowest.length > 0 ? Math.min(...lowest) : null}
                    action={<GetStarted className='home-button'>Get started</GetStarted>}
                />
                <HomeServerOfTheWeek pick={serverOfTheWeek} browse={discoveryOn} />
                <Plans plans={plans} />
                <HomePanel assistant={plans.data?.assistantEnabled ?? false} />
                <Paying />
                <Faq />
            </Main>
            <Footer />
        </div>
    );
}
