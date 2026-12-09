import { useId, useState, type ReactNode } from 'react';
import { toast } from 'sonner';

import { httpErrorToHuman } from '@/api/http';
import {
    isMinecraftName,
    useMinecraftPlayerActions,
    useMinecraftPlayers,
    type ChangeMethod,
    type MinecraftPlayers,
    type PlayerListKey,
} from '@/api/server/minecraft/players';
import { useCurrentServerUuid } from '@/api/server/queries';
import { Alert } from '@/components/elements/alert';
import Button from '@/components/elements/Button';
import { Dialog } from '@/components/elements/dialog';
import PageHeading from '@/components/elements/PageHeading';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import Spinner from '@/components/elements/Spinner';
import TitledGreyBox from '@/components/elements/TitledGreyBox';
import { TextInput } from '@/components/form/controls';
import { notifyHttpError } from '@/plugins/notifications';
import { useServerPermission } from '@/sdk/core';

const REASON_MAX_LENGTH = 100;

/** How the change reached the server, for the toast under it. */
export function changeDescription(method: ChangeMethod): string {
    return method === 'command'
        ? 'Sent to the server console; it applies at once.'
        : 'Saved to the server files; it applies when the server starts.';
}

/** What the page says about how changes are made, from the server's power state. */
export function stateText(players: Pick<MinecraftPlayers, 'state' | 'running'>): string {
    if (players.running) {
        return 'The server is running: changes are sent to its console and apply at once.';
    }

    if (players.state === 'starting' || players.state === 'stopping') {
        return 'The server is starting or stopping. Changes can be made again once it is running or stopped.';
    }

    return 'The server is stopped: changes are saved to its player lists and apply when it starts.';
}

/** The date part of a ban date as the server writes it ("2026-12-09 12:00:00 +0000"). */
export function banDate(created: string | null): string | null {
    const match = created?.match(/^\d{4}-\d{2}-\d{2}/);

    return match ? match[0] : null;
}

const ADDED = {
    whitelist: (name) => `${name} is on the whitelist`,
    ops: (name) => `${name} is now an operator`,
    bans: (name) => `${name} is banned`,
    'ip-bans': () => 'The IP address is banned',
} satisfies Record<PlayerListKey, (target: string) => string>;

const REMOVED = {
    whitelist: (name) => `${name} is off the whitelist`,
    ops: (name) => `${name} is no longer an operator`,
    bans: (name) => `${name} is unbanned`,
    'ip-bans': () => 'The IP address ban is lifted',
} satisfies Record<PlayerListKey, (target: string) => string>;

interface AddFormProps {
    list: PlayerListKey;
    label: string;
    submit: string;
    withReason?: boolean;
    disabled: boolean;
    /** Resolves true once added, false when the user changed their mind. */
    onAdd: (target: string, reason: string) => Promise<boolean>;
}

/** A name (or IP address) field, an optional reason and the add button. */
function AddForm({ list, label, submit, withReason = false, disabled, onAdd }: AddFormProps) {
    const id = useId();
    const [target, setTarget] = useState('');
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const byIp = list === 'ip-bans';
    const trimmed = target.trim();

    return (
        <form
            className='flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end'
            onSubmit={async (event) => {
                event.preventDefault();

                if (trimmed === '' || busy || disabled) {
                    return;
                }

                if (!byIp && !isMinecraftName(trimmed)) {
                    setError('A Minecraft name has 1 to 16 letters, digits and underscores.');

                    return;
                }

                setBusy(true);
                setError(null);

                try {
                    if (await onAdd(trimmed, reason.trim())) {
                        setTarget('');
                        setReason('');
                    }
                } catch (cause) {
                    setError(httpErrorToHuman(cause));
                } finally {
                    setBusy(false);
                }
            }}
        >
            <div className='min-w-0 flex-1'>
                <label htmlFor={`${id}-target`} className='mb-1 block text-sm font-medium'>
                    {label}
                </label>
                <TextInput
                    id={`${id}-target`}
                    value={target}
                    maxLength={byIp ? 45 : 16}
                    autoComplete='off'
                    spellCheck={false}
                    aria-invalid={error !== null}
                    aria-describedby={error === null ? undefined : `${id}-error`}
                    onChange={(event) => setTarget(event.currentTarget.value)}
                />
            </div>
            {withReason && (
                <div className='min-w-0 flex-1'>
                    <label htmlFor={`${id}-reason`} className='mb-1 block text-sm font-medium'>
                        Reason <span className='font-normal text-muted-foreground'>(optional)</span>
                    </label>
                    <TextInput
                        id={`${id}-reason`}
                        value={reason}
                        maxLength={REASON_MAX_LENGTH}
                        autoComplete='off'
                        onChange={(event) => setReason(event.currentTarget.value)}
                    />
                </div>
            )}
            <Button type='submit' disabled={trimmed === '' || disabled} isLoading={busy}>
                {submit}
            </Button>
            {error !== null && (
                <p id={`${id}-error`} role='alert' className='w-full text-sm text-destructive'>
                    {error}
                </p>
            )}
        </form>
    );
}

interface Row {
    key: string;
    title: string;
    detail?: string | null;
}

/** A list of players or addresses, each with an action button when the user may change it. */
function EntryList({
    label,
    rows,
    empty,
    action,
    disabled,
    onAction,
}: {
    label: string;
    rows: readonly Row[];
    empty: string;
    action: string | null;
    disabled: boolean;
    onAction: (row: Row) => void;
}) {
    if (rows.length === 0) {
        return <p className='text-sm text-muted-foreground'>{empty}</p>;
    }

    return (
        <ul className='divide-y divide-border' aria-label={label}>
            {rows.map((row) => (
                <li key={row.key} className='flex flex-wrap items-center gap-3 py-2.5 first:pt-0 last:pb-0'>
                    <div className='min-w-0 flex-1'>
                        <p className='truncate text-sm font-medium'>{row.title}</p>
                        {row.detail && <p className='break-words text-xs text-muted-foreground'>{row.detail}</p>}
                    </div>
                    {action !== null && (
                        <Button
                            type='button'
                            size='xsmall'
                            color='grey'
                            isSecondary
                            disabled={disabled}
                            onClick={() => onAction(row)}
                            aria-label={`${action} ${row.title}`}
                        >
                            {action}
                        </Button>
                    )}
                </li>
            ))}
        </ul>
    );
}

function Section({ title, count, children }: { title: string; count?: number; children: ReactNode }) {
    return (
        <TitledGreyBox title={count === undefined ? title : `${title} (${count})`}>
            <div className='space-y-4'>{children}</div>
        </TitledGreyBox>
    );
}

type Actions = ReturnType<typeof useMinecraftPlayerActions>;

interface PendingOp {
    name: string;
    resolve: (added: boolean) => void;
    reject: (cause: unknown) => void;
}

/** The page's changes, each with its toast; making someone an operator waits for a confirm. */
function usePlayerChanges(actions: Actions) {
    const [pendingOp, setPendingOp] = useState<PendingOp | null>(null);

    const add = async (list: PlayerListKey, target: string, reason: string): Promise<boolean> => {
        const body = list === 'ip-bans' ? { ip: target } : { name: target };
        const response = await actions.add(list, reason === '' ? body : { ...body, reason });
        const { method, name } = response.attributes;

        toast.success(ADDED[list](name ?? target), {
            description: changeDescription(method === 'command' ? 'command' : 'file'),
        });

        return true;
    };

    const remove = async (list: PlayerListKey, target: string) => {
        try {
            const response = await actions.remove(list, target);
            const { method, name } = response.attributes;

            toast.success(REMOVED[list](name ?? target), {
                description: changeDescription(method === 'command' ? 'command' : 'file'),
            });
        } catch (cause) {
            notifyHttpError(cause, 'Could not change the list');
        }
    };

    const kick = async (name: string) => {
        try {
            await actions.kick(name);
            toast.success(`${name} was kicked`);
        } catch (cause) {
            notifyHttpError(cause, `Could not kick ${name}`);
        }
    };

    // Making someone an operator hands them every command in the game, so it asks first.
    const addOp = (name: string) =>
        new Promise<boolean>((resolve, reject) => {
            setPendingOp({ name, resolve, reject });
        });

    const cancelOp = () => {
        pendingOp?.resolve(false);
        setPendingOp(null);
    };

    const confirmOp = () => {
        const op = pendingOp;

        setPendingOp(null);

        if (op) {
            add('ops', op.name, '').then(op.resolve, op.reject);
        }
    };

    return { add, remove, kick, addOp, pendingOp, cancelOp, confirmOp };
}

type Changes = ReturnType<typeof usePlayerChanges>;

/** How changes reach the server and anything about its settings worth knowing. */
function StateNotes({ data, canManage }: { data: MinecraftPlayers; canManage: boolean }) {
    return (
        <>
            <div className='space-y-2 text-sm text-muted-foreground' aria-live='polite'>
                <p>{stateText(data)}</p>
                {!data.online_mode && (
                    <p>
                        This server runs in offline mode, so names are not checked with Mojang. Anyone can join with any
                        name unless the whitelist is on.
                    </p>
                )}
                {!data.whitelist_enabled && (
                    <p>
                        The whitelist is off (white-list in server.properties), so players do not need to be on it to
                        join.
                    </p>
                )}
                {!canManage && <p>Changing these lists needs the Manage players permission. Ask the server owner.</p>}
            </div>
            {data.problems.length > 0 && (
                <Alert type='warning' title='Some lists could not be read'>
                    <ul className='list-disc pl-5'>
                        {data.problems.map((problem) => (
                            <li key={problem}>{problem}</li>
                        ))}
                    </ul>
                </Alert>
            )}
        </>
    );
}

interface SectionProps {
    data: MinecraftPlayers;
    changes: Changes;
    canManage: boolean;
    locked: boolean;
}

function OnlineBody({ data, changes, canManage, locked }: SectionProps) {
    if (!data.running) {
        return <p className='text-sm text-muted-foreground'>The server is not running.</p>;
    }

    if (!data.online.available) {
        return (
            <p className='text-sm text-muted-foreground'>
                The server did not say who is online. Try again in a minute.
            </p>
        );
    }

    const count = data.online.count ?? 0;

    return (
        <>
            {data.online.max !== null && (
                <p className='text-sm text-muted-foreground'>
                    {count} of {data.online.max} players online.
                    {count > data.online.players.length && ' The server only shares some of their names.'}
                </p>
            )}
            <EntryList
                label='Players online'
                rows={data.online.players.map((name) => ({ key: name, title: name }))}
                empty='Nobody is online.'
                action={canManage ? 'Kick' : null}
                disabled={locked}
                onAction={(row) => void changes.kick(row.title)}
            />
        </>
    );
}

const banDetail = (entry: { reason: string | null; created: string | null }): string =>
    [entry.reason, banDate(entry.created)].filter(Boolean).join(' · ');

/** The online players, the whitelist, the operators and the bans, side by side on wide screens. */
function PlayerLists(props: SectionProps) {
    const { data, changes, canManage, locked } = props;
    const action = (label: string) => (canManage ? label : null);
    const onlineCount = data.running && data.online.available ? (data.online.count ?? 0) : undefined;

    return (
        <div className='grid gap-6 lg:grid-cols-2'>
            <Section title='Online now' count={onlineCount}>
                <OnlineBody {...props} />
            </Section>
            <Section title='Whitelist' count={data.whitelist.length}>
                {canManage && (
                    <AddForm
                        list='whitelist'
                        label='Minecraft name'
                        submit='Add'
                        disabled={locked}
                        onAdd={(name) => changes.add('whitelist', name, '')}
                    />
                )}
                <EntryList
                    label='Whitelisted players'
                    rows={data.whitelist.map((entry) => ({ key: entry.name, title: entry.name }))}
                    empty='Nobody is on the whitelist.'
                    action={action('Remove')}
                    disabled={locked}
                    onAction={(row) => void changes.remove('whitelist', row.title)}
                />
            </Section>
            <Section title='Operators' count={data.ops.length}>
                {canManage && (
                    <AddForm
                        list='ops'
                        label='Minecraft name'
                        submit='Make operator'
                        disabled={locked}
                        onAdd={changes.addOp}
                    />
                )}
                <EntryList
                    label='Operators'
                    rows={data.ops.map((entry) => ({
                        key: entry.name,
                        title: entry.name,
                        detail: `Level ${entry.level}`,
                    }))}
                    empty='Nobody is an operator.'
                    action={action('Remove')}
                    disabled={locked}
                    onAction={(row) => void changes.remove('ops', row.title)}
                />
            </Section>
            <Section title='Banned players' count={data.bans.length}>
                {canManage && (
                    <AddForm
                        list='bans'
                        label='Minecraft name'
                        submit='Ban'
                        withReason
                        disabled={locked}
                        onAdd={(name, reason) => changes.add('bans', name, reason)}
                    />
                )}
                <EntryList
                    label='Banned players'
                    rows={data.bans.map((entry) => ({ key: entry.name, title: entry.name, detail: banDetail(entry) }))}
                    empty='Nobody is banned.'
                    action={action('Unban')}
                    disabled={locked}
                    onAction={(row) => void changes.remove('bans', row.title)}
                />
            </Section>
            {data.ip_bans !== null && (
                <Section title='Banned IP addresses' count={data.ip_bans.length}>
                    {canManage && (
                        <AddForm
                            list='ip-bans'
                            label='IP address'
                            submit='Ban address'
                            withReason
                            disabled={locked}
                            onAdd={(ip, reason) => changes.add('ip-bans', ip, reason)}
                        />
                    )}
                    <EntryList
                        label='Banned IP addresses'
                        rows={data.ip_bans.map((entry) => ({
                            key: entry.ip,
                            title: entry.ip,
                            detail: banDetail(entry),
                        }))}
                        empty='No IP address is banned.'
                        action={action('Unban')}
                        disabled={locked}
                        onAction={(row) => void changes.remove('ip-bans', row.title)}
                    />
                </Section>
            )}
        </div>
    );
}

/** The Minecraft Players page: who is online, the whitelist, operators and bans. */
export default function PlayersPage() {
    const uuid = useCurrentServerUuid() ?? '';
    const canManage = useServerPermission('players.manage');
    const players = useMinecraftPlayers(uuid);
    const actions = useMinecraftPlayerActions(uuid);
    const changes = usePlayerChanges(actions);
    const data = players.data;
    const changing = data?.state === 'starting' || data?.state === 'stopping';

    return (
        <ServerContentBlock title='Players'>
            <PageHeading
                title='Players'
                description='See who is online and manage the whitelist, operators and bans of this Minecraft server.'
            />
            <div className='mt-6 space-y-6'>
                {players.isPending && <Spinner size='large' centered />}
                {players.error && (
                    <Alert type='danger' title='Could not load the players'>
                        {httpErrorToHuman(players.error)}
                    </Alert>
                )}
                {data && (
                    <>
                        <StateNotes data={data} canManage={canManage} />
                        <PlayerLists
                            data={data}
                            changes={changes}
                            canManage={canManage}
                            locked={actions.pending || changing}
                        />
                    </>
                )}
            </div>
            <Dialog.Confirm
                open={changes.pendingOp !== null}
                title={`Make ${changes.pendingOp?.name ?? ''} an operator?`}
                confirm='Make operator'
                onClose={changes.cancelOp}
                onConfirmed={changes.confirmOp}
            >
                <p className='text-sm'>
                    Operators can run every command in the game: they can change the world, give items, ban players and
                    stop the server. Only make people you trust operators.
                </p>
            </Dialog.Confirm>
        </ServerContentBlock>
    );
}
