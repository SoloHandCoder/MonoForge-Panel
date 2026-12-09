import { useQuery } from '@tanstack/react-query';
import axios, { type AxiosProgressEvent } from 'axios';

import {
    clientDownloadWorld,
    clientGetWorldTransfer,
    clientGetWorldUploadUrl,
    clientImportUploadedWorld,
    type ClientGetWorldTransferResponse,
    type ClientImportUploadedWorldData,
    type ClientListWorldsResponse,
} from '@/api/generated';
import { clientListWorldsOptions, clientListWorldsQueryKey } from '@/api/generated/@tanstack/react-query.gen';
import { retryUnlessClientError } from '@/api/queryRetry';

export type WorldList = ClientListWorldsResponse['attributes'];
export type World = WorldList['worlds'][number];
export type WorldTransfer = ClientGetWorldTransferResponse['attributes'];
export type WorldImport = ClientImportUploadedWorldData['body'];

export const serverWorldsQueryKey = (uuid: string) => clientListWorldsQueryKey({ path: { server_uuid: uuid } });

export const useServerWorlds = (uuid: string) =>
    useQuery({
        ...clientListWorldsOptions({ path: { server_uuid: uuid } }),
        enabled: uuid.length > 0,
        retry: retryUnlessClientError(2),
        select: (response) => response.attributes,
    });

/** Queues packing a world into a .zip; follow it with waitForWorldTransfer. */
export const startWorldDownload = async (uuid: string, world: string): Promise<WorldTransfer> =>
    (await clientDownloadWorld({ path: { server_uuid: uuid }, body: { world } })).data.attributes;

/** Asks for a folder and a signed link to upload one world .zip into, then uploads it. */
export const uploadWorldZip = async (
    uuid: string,
    file: File,
    onUploadProgress: (progress: AxiosProgressEvent) => void,
    signal?: AbortSignal
): Promise<string> => {
    const { data } = await clientGetWorldUploadUrl({ path: { server_uuid: uuid }, signal });

    // The .zip goes straight to Wings through the signed link, like the file manager's uploads.
    await axios.post(
        data.attributes.url,
        { files: file },
        { signal, headers: { 'Content-Type': 'multipart/form-data' }, onUploadProgress }
    );

    return data.attributes.id;
};

/** Queues swapping an uploaded world in; follow it with waitForWorldTransfer. */
export const importWorld = async (uuid: string, body: WorldImport): Promise<WorldTransfer> =>
    (await clientImportUploadedWorld({ path: { server_uuid: uuid }, body })).data.attributes;

export const isTransferFinished = (transfer: Pick<WorldTransfer, 'status'>): boolean =>
    transfer.status === 'completed' || transfer.status === 'failed';

const POLL_MS = 2000;
// A transfer waits for a backup (up to 20 minutes), the server to stop, and Wings' archive work.
const POLL_LIMIT = 1200;

/** Polls a transfer until it completed or failed, reporting every step on the way. */
export const waitForWorldTransfer = async (
    uuid: string,
    id: string,
    onUpdate: (transfer: WorldTransfer) => void = () => {},
    sleep: (ms: number) => Promise<void> = (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
    attempt = 0
): Promise<WorldTransfer> => {
    if (attempt >= POLL_LIMIT) {
        throw new Error('The transfer is taking longer than expected. Come back to this page later.');
    }

    const { data } = await clientGetWorldTransfer({ path: { server_uuid: uuid, transfer: id } });

    onUpdate(data.attributes);

    if (isTransferFinished(data.attributes)) {
        return data.attributes;
    }

    await sleep(POLL_MS);

    return waitForWorldTransfer(uuid, id, onUpdate, sleep, attempt + 1);
};

/** What a running transfer is doing, in words. */
export function transferStepText(transfer: Pick<WorldTransfer, 'type' | 'status' | 'step' | 'world'>): string {
    if (transfer.status === 'queued') {
        return 'Waiting for its turn…';
    }

    switch (transfer.step) {
        case 'compress':
            return `Packing ${transfer.world} into a .zip…`;
        case 'check':
            return 'Checking and unpacking the .zip…';
        case 'backup':
            return 'Backing the server up first…';
        case 'stop':
            return 'Stopping the server…';
        case 'swap':
            return `Putting ${transfer.world} in place…`;
        case 'done':
        case null:
        default:
            return transfer.type === 'download' ? 'Preparing the download…' : 'Working on the upload…';
    }
}

/** Why a chosen file cannot be uploaded as a world, or null. */
export function worldZipError(file: Pick<File, 'name' | 'size'>, maxSize: number): string | null {
    if (!file.name.toLowerCase().endsWith('.zip')) {
        return 'Choose a .zip file.';
    }

    if (file.size > maxSize) {
        return 'The file is larger than this server takes.';
    }

    return null;
}

const WORLD_NAME = /^[A-Za-z0-9][A-Za-z0-9 _.-]{0,47}$/;

/** Why a new world name cannot be used, or null. Mirrors the panel's own check. */
export function newWorldNameError(name: string, worlds: readonly Pick<World, 'name'>[]): string | null {
    const lower = name.toLowerCase();

    if (
        !WORLD_NAME.test(name) ||
        name.endsWith('.') ||
        name.endsWith(' ') ||
        lower.endsWith('_nether') ||
        lower.endsWith('_the_end') ||
        lower.endsWith('.wld')
    ) {
        return 'Use up to 48 letters, digits, spaces, dots, dashes and underscores, starting with a letter or digit.';
    }

    if (worlds.some((world) => world.name.toLowerCase() === lower)) {
        return 'A world with this name already exists.';
    }

    return null;
}
