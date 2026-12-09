import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import type { ClientGetMinecraftPlayersResponse } from '@/api/generated';
import {
    clientAddToAMinecraftPlayerListMutation,
    clientGetMinecraftPlayersOptions,
    clientKickAMinecraftPlayerMutation,
    clientRemoveFromAMinecraftPlayerListMutation,
} from '@/api/generated/@tanstack/react-query.gen';
import { invalidateGeneratedOperations } from '@/api/mutationUtils';
import { retryUnlessClientError } from '@/api/queryRetry';

export type MinecraftPlayers = ClientGetMinecraftPlayersResponse['attributes'];
export type WhitelistEntry = MinecraftPlayers['whitelist'][number];
export type OpEntry = MinecraftPlayers['ops'][number];
export type BanEntry = MinecraftPlayers['bans'][number];
export type IpBanEntry = NonNullable<MinecraftPlayers['ip_bans']>[number];

/** The lists the Players page changes, as the API names them. */
export type PlayerListKey = 'whitelist' | 'ops' | 'bans' | 'ip-bans';

/** How a change reached the server: a console command (applies at once) or a file edit. */
export type ChangeMethod = 'command' | 'file';

/** A Minecraft Java name, as the panel accepts it. */
export const MINECRAFT_NAME = /^[A-Za-z0-9_]{1,16}$/;

export const isMinecraftName = (name: string): boolean => MINECRAFT_NAME.test(name);

/** The server saves its list a moment after a console command; read it again after that. */
export const COMMAND_SETTLE_MS = 1500;

// The players online come from the game itself (cached for 30 seconds by the panel).
const REFRESH_MS = 60_000;

export const useMinecraftPlayers = (uuid: string) =>
    useQuery({
        ...clientGetMinecraftPlayersOptions({ path: { server_uuid: uuid } }),
        enabled: uuid.length > 0,
        retry: retryUnlessClientError(2),
        refetchInterval: (query) => (query.state.data?.attributes.running ? REFRESH_MS : false),
        select: (response) => response.attributes,
    });

/** Adds, removes and kicks, then reads the lists again once the server has saved them. */
export const useMinecraftPlayerActions = (uuid: string) => {
    const queryClient = useQueryClient();
    const refresh = (method: ChangeMethod) => {
        const run = () => void invalidateGeneratedOperations(queryClient, ['clientGetMinecraftPlayers']);

        if (method === 'command') {
            setTimeout(run, COMMAND_SETTLE_MS);
        } else {
            run();
        }
    };

    const add = useMutation({
        ...clientAddToAMinecraftPlayerListMutation(),
        onSuccess: (response) => refresh(response.attributes.method === 'command' ? 'command' : 'file'),
    });
    const remove = useMutation({
        ...clientRemoveFromAMinecraftPlayerListMutation(),
        onSuccess: (response) => refresh(response.attributes.method === 'command' ? 'command' : 'file'),
    });
    const kick = useMutation({
        ...clientKickAMinecraftPlayerMutation(),
        onSuccess: () => refresh('command'),
    });

    return {
        pending: add.isPending || remove.isPending || kick.isPending,
        add: (list: PlayerListKey, body: { name?: string; ip?: string; reason?: string }) =>
            add.mutateAsync({ path: { server_uuid: uuid, list }, body }),
        remove: (list: PlayerListKey, entry: string) =>
            remove.mutateAsync({ path: { server_uuid: uuid, list, entry } }),
        kick: (name: string, reason?: string) =>
            kick.mutateAsync({ path: { server_uuid: uuid }, body: reason ? { name, reason } : { name } }),
    };
};
