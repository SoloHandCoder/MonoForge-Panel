import { useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { toast } from 'sonner';

import { httpErrorToHuman } from '@/api/http';
import { useCurrentServerUuid } from '@/api/server/queries';
import {
    importWorld,
    isTransferFinished,
    newWorldNameError,
    serverWorldsQueryKey,
    startWorldDownload,
    transferStepText,
    uploadWorldZip,
    useServerWorlds,
    waitForWorldTransfer,
    worldZipError,
    type World,
    type WorldImport,
    type WorldList,
    type WorldTransfer,
} from '@/api/server/worlds/queries';
import { Alert } from '@/components/elements/alert';
import Badge from '@/components/elements/Badge';
import Button, { LinkButton } from '@/components/elements/Button';
import { Dialog } from '@/components/elements/dialog';
import PageHeading from '@/components/elements/PageHeading';
import ProgressBar from '@/components/elements/ProgressBar';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import Spinner from '@/components/elements/Spinner';
import Checkbox from '@/components/ui/Checkbox';
import { bytesToString } from '@/lib/formatters';
import { useServerPermission } from '@/sdk/core';

type UploadMode = 'replace' | 'add';

/** What the files of a world are, in words: "with its nether and end", "with its tModLoader data". */
export function worldFilesText(world: Pick<World, 'name' | 'files'>, game: string): string | null {
    const extra = world.files.filter((file) => file !== world.name && file !== `${world.name}.wld`);

    if (extra.length === 0) {
        return null;
    }

    if (game === 'minecraft') {
        const parts = [
            extra.includes(`${world.name}_nether`) ? 'nether' : null,
            extra.includes(`${world.name}_the_end`) ? 'end' : null,
        ].filter((part): part is string => part !== null);

        return parts.length > 0 ? `With its ${parts.join(' and ')}` : null;
    }

    return `With ${extra.join(', ')}`;
}

/** What the confirmation says an upload will do. */
export function uploadSummary(request: Pick<WorldImport, 'mode' | 'world' | 'keep_old'>, canBackUp: boolean): string {
    if (request.mode === 'add') {
        return `The server stops, ${request.world} is added as a new world and the server loads it from now on. Your other worlds are kept.`;
    }

    let old = `The old ${request.world} is deleted for good: no backup can be made.`;

    if (request.keep_old) {
        old = `The old ${request.world} is kept as a copy next to it.`;
    } else if (canBackUp) {
        old = `The old ${request.world} is deleted after the backup.`;
    }

    return `${canBackUp ? 'The server is backed up, then stops' : 'The server stops'} and ${request.world} is replaced by the upload. ${old}`;
}

function TransferStatus({ transfer, error }: { transfer: WorldTransfer | null; error: string | null }) {
    if (error) {
        return (
            <Alert type='danger' title='Something went wrong'>
                {error}
            </Alert>
        );
    }

    if (!transfer) {
        return null;
    }

    if (!isTransferFinished(transfer)) {
        return (
            <Alert
                type='info'
                title={transfer.type === 'download' ? 'Preparing your download' : 'Uploading your world'}
            >
                <span className='flex items-center gap-2'>
                    <Spinner size='small' />
                    {transferStepText(transfer)}
                </span>
            </Alert>
        );
    }

    if (transfer.status === 'failed') {
        return (
            <Alert type='danger' title={transfer.type === 'download' ? 'The download failed' : 'The upload failed'}>
                {transfer.message ?? 'Please try again.'}
            </Alert>
        );
    }

    if (transfer.type === 'upload') {
        return (
            <Alert type='success' title='World uploaded'>
                {transfer.message ?? `${transfer.world} is in place.`}
                {transfer.backup === 'created' && ' A backup was made first.'}
            </Alert>
        );
    }

    return (
        <Alert type='success' title={`${transfer.world} is ready`}>
            {transfer.download_url ? (
                <span className='flex flex-wrap items-center gap-3'>
                    <LinkButton href={transfer.download_url} download={transfer.file_name ?? undefined}>
                        Download {transfer.file_name}
                    </LinkButton>
                    <span className='text-xs'>The link works for 15 minutes; the file is kept for an hour.</span>
                </span>
            ) : (
                (transfer.message ?? 'The download has expired. Download the world again.')
            )}
        </Alert>
    );
}

function WorldRow({
    world,
    game,
    canDownload,
    busy,
    onDownload,
}: {
    world: World;
    game: string;
    canDownload: boolean;
    busy: boolean;
    onDownload: (world: World) => void;
}) {
    const files = worldFilesText(world, game);
    const details = [
        files,
        world.size === null ? null : bytesToString(world.size),
        world.modified ? `Changed ${new Date(world.modified).toLocaleString()}` : null,
    ].filter((detail): detail is string => detail !== null);

    return (
        <li className='flex flex-wrap items-center gap-3 rounded-lg border border-border bg-card p-3'>
            <div className='min-w-0 flex-1'>
                <p className='flex flex-wrap items-center gap-2 font-medium break-all text-foreground'>
                    {world.name}
                    {world.current && (
                        <Badge tone='success' variant='soft' size='sm'>
                            Current
                        </Badge>
                    )}
                </p>
                {details.length > 0 && <p className='text-xs text-muted-foreground'>{details.join(' · ')}</p>}
            </div>
            {canDownload && (
                <Button
                    isSecondary
                    disabled={busy}
                    onClick={() => onDownload(world)}
                    aria-label={`Download ${world.name}`}
                >
                    Download
                </Button>
            )}
        </li>
    );
}

const inputClass = 'h-10 w-full rounded-md border border-border bg-background px-2 text-sm text-foreground';
const fieldLabelClass = 'mb-1 block text-xs font-medium text-muted-foreground';

function FieldError({ id, error }: { id: string; error: string | null }) {
    return error ? (
        <p id={id} className='mt-1 text-xs text-destructive'>
            {error}
        </p>
    ) : null;
}

function ZipField({
    error,
    busy,
    onChange,
}: {
    error: string | null;
    busy: boolean;
    onChange: (file: File | null) => void;
}) {
    const id = useId();

    return (
        <div>
            <label htmlFor={id} className={fieldLabelClass}>
                World .zip
            </label>
            <input
                id={id}
                type='file'
                accept='.zip,application/zip'
                disabled={busy}
                aria-describedby={error ? `${id}-error` : undefined}
                onChange={(event) => onChange(event.currentTarget.files?.[0] ?? null)}
                className='block w-full max-w-full text-sm text-foreground file:mr-3 file:min-h-10 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:text-sm file:text-secondary-foreground'
            />
            <FieldError id={`${id}-error`} error={error} />
        </div>
    );
}

function ModeField({
    mode,
    canReplace,
    onChange,
}: {
    mode: UploadMode;
    canReplace: boolean;
    onChange: (mode: UploadMode) => void;
}) {
    const id = useId();

    return (
        <fieldset>
            <legend className='mb-2 text-sm font-medium text-foreground'>What to do with it</legend>
            <div className='flex flex-col gap-2 sm:flex-row sm:gap-6'>
                {(['replace', 'add'] as const).map((option) => (
                    <label key={option} className='flex min-h-10 cursor-pointer items-center gap-2 text-sm'>
                        <input
                            type='radio'
                            name={`${id}-mode`}
                            value={option}
                            checked={mode === option}
                            disabled={option === 'replace' && !canReplace}
                            onChange={() => onChange(option)}
                            className='h-4 w-4'
                        />
                        {option === 'replace' ? 'Replace a world' : 'Add it as a new world'}
                    </label>
                ))}
            </div>
        </fieldset>
    );
}

function ReplaceOptions({
    list,
    target,
    keepOld,
    onTarget,
    onKeepOld,
}: {
    list: WorldList;
    target: string;
    keepOld: boolean;
    onTarget: (world: string) => void;
    onKeepOld: (keep: boolean) => void;
}) {
    const id = useId();

    return (
        <div className='space-y-3'>
            <div className='w-full sm:max-w-sm'>
                <label htmlFor={`${id}-target`} className={fieldLabelClass}>
                    World to replace
                </label>
                <select
                    id={`${id}-target`}
                    className={inputClass}
                    value={target}
                    onChange={(event) => onTarget(event.currentTarget.value)}
                >
                    {list.worlds.map((item) => (
                        <option key={item.name} value={item.name}>
                            {item.current ? `${item.name} (current)` : item.name}
                        </option>
                    ))}
                </select>
            </div>
            <p className='text-sm text-muted-foreground'>
                {list.can_back_up
                    ? 'The server is backed up before the world is replaced.'
                    : 'No backup can be made (you cannot create backups, or there is no free backup slot).'}
            </p>
            <label htmlFor={`${id}-keep`} className='flex min-h-9 cursor-pointer items-center gap-2 text-sm'>
                <Checkbox id={`${id}-keep`} checked={keepOld} onChange={onKeepOld} />
                Keep the old world as a copy (it uses disk space)
            </label>
            {!keepOld && !list.can_back_up && (
                <Alert type='warning'>
                    The old world will be deleted for good. Download it first if you may need it.
                </Alert>
            )}
        </div>
    );
}

function NewNameField({
    name,
    error,
    onChange,
}: {
    name: string;
    error: string | null;
    onChange: (name: string) => void;
}) {
    const id = useId();

    return (
        <div className='w-full sm:max-w-sm'>
            <label htmlFor={id} className={fieldLabelClass}>
                New world name
            </label>
            <input
                id={id}
                type='text'
                value={name}
                maxLength={48}
                autoComplete='off'
                aria-invalid={error !== null}
                aria-describedby={error ? `${id}-error` : undefined}
                onChange={(event) => onChange(event.currentTarget.value)}
                className={inputClass}
            />
            <FieldError id={`${id}-error`} error={error} />
        </div>
    );
}

/** The import request the form describes. */
function importRequest(
    mode: UploadMode,
    world: string,
    keepOld: boolean,
    canBackUp: boolean
): Omit<WorldImport, 'upload'> {
    if (mode === 'add') {
        return { mode, world };
    }

    return { mode, world, keep_old: keepOld, confirm_without_backup: !keepOld && !canBackUp };
}

/** The upload form's state and what follows from it. */
function useUploadForm(list: WorldList) {
    const [file, setFile] = useState<File | null>(null);
    const [mode, setMode] = useState<UploadMode>(list.worlds.length > 0 ? 'replace' : 'add');
    const [target, setTarget] = useState(list.current ?? list.worlds[0]?.name ?? '');
    const [name, setName] = useState('');
    const [keepOld, setKeepOld] = useState(!list.can_back_up);
    const fileError = file ? worldZipError(file, list.max_upload_size) : null;
    const world = mode === 'replace' ? target : name;
    const worldError = mode === 'add' ? newWorldNameError(name, list.worlds) : null;

    return {
        file,
        setFile,
        mode,
        setMode,
        target,
        setTarget,
        name,
        setName,
        keepOld,
        setKeepOld,
        fileError,
        world,
        nameError: name === '' ? null : worldError,
        ready: file !== null && fileError === null && world !== '' && worldError === null,
        request: importRequest(mode, world, keepOld, list.can_back_up),
    };
}

function UploadSection({
    list,
    busy,
    uploadProgress,
    onUpload,
}: {
    list: WorldList;
    busy: boolean;
    uploadProgress: number | null;
    onUpload: (file: File, request: Omit<WorldImport, 'upload'>) => void;
}) {
    const id = useId();
    const form = useUploadForm(list);
    const [confirming, setConfirming] = useState(false);
    const replacing = form.mode === 'replace';
    const uploading = uploadProgress !== null;
    const what = list.game === 'minecraft' ? 'the world folder (the one with level.dat in it)' : 'the .wld file';

    return (
        <section aria-labelledby={`${id}-title`} className='space-y-4 rounded-lg border border-border bg-card p-4'>
            <div>
                <h2 id={`${id}-title`} className='text-base font-medium text-foreground'>
                    Upload a world
                </h2>
                <p className='text-sm text-muted-foreground'>
                    Zip {what} on your computer and upload the .zip, up to {bytesToString(list.max_upload_size)}.
                </p>
            </div>
            <ZipField error={form.fileError} busy={busy} onChange={form.setFile} />
            <ModeField mode={form.mode} canReplace={list.worlds.length > 0} onChange={form.setMode} />
            {replacing ? (
                <ReplaceOptions
                    list={list}
                    target={form.target}
                    keepOld={form.keepOld}
                    onTarget={form.setTarget}
                    onKeepOld={form.setKeepOld}
                />
            ) : (
                <NewNameField name={form.name} error={form.nameError} onChange={form.setName} />
            )}
            {uploading && <ProgressBar value={uploadProgress} tone='accent' label='Upload progress' />}
            <Button disabled={!form.ready || busy} isLoading={uploading} onClick={() => setConfirming(true)}>
                Upload
            </Button>
            <Dialog.Confirm
                open={confirming}
                title={replacing ? `Replace ${form.world}?` : `Add ${form.world}?`}
                confirm={replacing ? 'Replace world' : 'Add world'}
                onClose={() => setConfirming(false)}
                onConfirmed={() => {
                    setConfirming(false);

                    if (form.file) {
                        onUpload(form.file, form.request);
                    }
                }}
            >
                <p className='text-sm'>{uploadSummary(form.request, list.can_back_up)}</p>
                <p className='mt-2 text-sm'>Players are disconnected while the world is swapped in.</p>
            </Dialog.Confirm>
        </section>
    );
}

/** The Worlds page of a Minecraft or Terraria server: download a world as a .zip, or upload one. */
export default function WorldsPage() {
    const uuid = useCurrentServerUuid() ?? '';
    const queryClient = useQueryClient();
    const canDownload = useServerPermission('world.download');
    const mayUpload = useServerPermission('world.upload');
    // The signed upload link can write any file, so it also needs the file manager's upload permissions.
    const canUploadFiles = useServerPermission(['file.create', 'file.update']);
    const canUpload = mayUpload && canUploadFiles;
    const list = useServerWorlds(uuid);
    const [transfer, setTransfer] = useState<WorldTransfer | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [uploadProgress, setUploadProgress] = useState<number | null>(null);
    const following = useRef<string | null>(null);

    const follow = useCallback(
        async (started: WorldTransfer) => {
            following.current = started.id;
            setTransfer(started);

            try {
                const done = await waitForWorldTransfer(uuid, started.id, (update) => {
                    if (following.current === update.id) {
                        setTransfer(update);
                    }
                });

                if (done.type === 'upload' && done.status === 'completed') {
                    toast.success(`${done.world} is in place`);
                    await queryClient.invalidateQueries({ queryKey: serverWorldsQueryKey(uuid) });
                }
            } catch (caught) {
                setError(httpErrorToHuman(caught));
            }
        },
        [queryClient, uuid]
    );

    // Picks up a transfer that was already running when the page opened.
    const running = list.data?.transfer ?? null;

    useEffect(() => {
        if (running && following.current === null) {
            void follow(running);
        }
    }, [running, follow]);

    const busy = uploadProgress !== null || (transfer !== null && !isTransferFinished(transfer));

    const download = async (world: World) => {
        setError(null);

        try {
            await follow(await startWorldDownload(uuid, world.name));
        } catch (caught) {
            setError(httpErrorToHuman(caught));
        }
    };

    const upload = async (file: File, request: Omit<WorldImport, 'upload'>) => {
        setError(null);
        setTransfer(null);
        setUploadProgress(0);

        try {
            const id = await uploadWorldZip(uuid, file, (event) =>
                setUploadProgress(event.total ? Math.round((event.loaded / event.total) * 100) : null)
            );
            const started = await importWorld(uuid, { ...request, upload: id });

            setUploadProgress(null);
            await follow(started);
        } catch (caught) {
            setUploadProgress(null);
            setError(httpErrorToHuman(caught));
        }
    };

    const data = list.data;

    return (
        <ServerContentBlock title='Worlds'>
            <PageHeading
                title='Worlds'
                description='Download a world as a .zip to keep or play it on your computer, or upload one to replace a world or add a new one.'
            />
            <div className='mt-6 space-y-6'>
                {list.isPending && <Spinner size='large' centered />}
                {list.error && (
                    <Alert type='danger' title='Could not load the worlds'>
                        {httpErrorToHuman(list.error)}
                    </Alert>
                )}
                <div aria-live='polite'>
                    <TransferStatus transfer={transfer} error={error} />
                </div>
                {data && (
                    <>
                        <section aria-label='Worlds on this server' className='space-y-2'>
                            {data.worlds.length === 0 ? (
                                <p className='text-sm text-muted-foreground'>
                                    {data.game === 'minecraft'
                                        ? 'No world was found. A world is a folder with a level.dat in it; start the server once to create one.'
                                        : 'No world was found in the worlds folder yet.'}
                                </p>
                            ) : (
                                <ul className='space-y-2'>
                                    {data.worlds.map((world) => (
                                        <WorldRow
                                            key={world.name}
                                            world={world}
                                            game={data.game}
                                            canDownload={canDownload}
                                            busy={busy}
                                            onDownload={(item) => void download(item)}
                                        />
                                    ))}
                                </ul>
                            )}
                        </section>
                        {mayUpload && !canUploadFiles && (
                            <p className='text-sm text-muted-foreground'>
                                Uploading a world also needs the file create and update permissions. Ask the server
                                owner.
                            </p>
                        )}
                        {canUpload && (
                            <UploadSection
                                list={data}
                                busy={busy}
                                uploadProgress={uploadProgress}
                                onUpload={(file, request) => void upload(file, request)}
                            />
                        )}
                    </>
                )}
            </div>
        </ServerContentBlock>
    );
}
