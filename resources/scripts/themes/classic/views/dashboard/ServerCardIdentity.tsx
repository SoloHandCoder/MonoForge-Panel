/* oxlint-disable rules/design-tokens -- the status pill uses the brand's status tokens */
import { cn, PanelLink } from '@/sdk';
import { Slot, type ServerCardState, type ViewProps } from '@/sdk/theme';

type Tone = 'online' | 'busy' | 'offline';

interface Pill {
    tone: Tone;
    label: string;
}

function pillOf(state: ServerCardState): Pill {
    if (state.kind !== 'ready') {
        return { tone: 'offline', label: state.kind === 'loading' ? 'Loading' : 'Unavailable' };
    }

    if (state.power === 'running') {
        return { tone: 'online', label: 'Online' };
    }

    if (state.power === 'offline') {
        return { tone: 'offline', label: 'Offline' };
    }

    return { tone: 'busy', label: state.power === 'starting' ? 'Starting' : 'Stopping' };
}

const pillClass = {
    online: 'text-[var(--status-online-fg)]',
    busy: 'text-[var(--status-busy-fg)]',
    offline: 'text-[var(--status-offline-fg)]',
} satisfies Record<Tone, string>;

const dotClass = {
    online: 'bg-[var(--status-online)]',
    busy: 'bg-[var(--status-busy)] animate-pulse [animation-duration:0.8s]',
    offline: 'bg-[var(--status-offline)]',
} satisfies Record<Tone, string>;

function StatusPill({ state }: { state: ServerCardState }) {
    const { tone, label } = pillOf(state);

    return (
        <span
            data-part='status-pill'
            data-tone={tone}
            className={cn('inline-flex shrink-0 items-center gap-1.5 rounded-full text-xs', pillClass[tone])}
        >
            <span aria-hidden='true' className={cn('size-1.5 rounded-full', dotClass[tone])} />
            {label}
        </span>
    );
}

export default function ServerCardIdentity({ model, server, className }: ViewProps<'dashboard.serverCard.identity'>) {
    return (
        <div className={cn('flex items-start gap-3', className)}>
            <div className='min-w-0 flex-1'>
                <PanelLink
                    destination={{ to: '/server/$id', params: { id: model.identifier } }}
                    aria-label={model.name}
                    className="block truncate font-medium text-foreground outline-none after:absolute after:inset-0 after:content-['']"
                >
                    {model.name}
                </PanelLink>
                {!!model.description && <p className='truncate text-xs text-muted-foreground'>{model.description}</p>}
            </div>
            <Slot name='dashboard.serverRow.name.after' data={server} />
            <StatusPill state={model.state} />
        </div>
    );
}
