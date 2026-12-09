import { useMemo, useState } from 'react';
import type { UsageHistory, UsageHistoryRange } from '@/api/server/usageHistory/types';
import { USAGE_HISTORY_RANGES, useUsageHistory } from '@/api/server/usageHistory/queries';
import { useFeature } from '@/features';
import { mbToBytes } from '@/lib/formatters';
import { usePermissions } from '@/plugins/usePermissions';
import { implementViews } from '../registry';
import { useLoadedServer } from './loadedServer';

export type ServerUsageHistoryRange = UsageHistoryRange;

/** One stretch of the history; every value is null while the server was stopped (no samples). */
export interface ServerUsageHistoryPoint {
    /** The start of the stretch, in milliseconds since the epoch. */
    readonly t: number;
    /** Average CPU load in percent of one core. */
    readonly cpu: number | null;
    /** Average memory use in bytes. */
    readonly memory: number | null;
    /** Disk use in bytes at the end of the stretch. */
    readonly disk: number | null;
    /** Average bytes received per second. */
    readonly rx: number | null;
    /** Average bytes sent per second. */
    readonly tx: number | null;
    /** The most players online; null when the game cannot be asked or the server was stopped. */
    readonly players: number | null;
}

/** CPU, memory, disk, network and players over the last day, week or month, sampled once a minute. */
export interface ServerUsageHistoryModel {
    /** Usage history is switched on and the viewer may watch the console; the view renders nothing otherwise. */
    readonly available: boolean;
    readonly range: ServerUsageHistoryRange;
    readonly ranges: readonly { readonly value: ServerUsageHistoryRange; readonly label: string }[];
    readonly setRange: (range: ServerUsageHistoryRange) => void;
    /** The first answer for the range has not arrived yet. */
    readonly loading: boolean;
    /** The history could not be loaded. */
    readonly failed: boolean;
    /** How long each point covers, in milliseconds. */
    readonly bucketMs: number;
    /** Every stretch of the range, oldest first, with null values where nothing was recorded. */
    readonly points: readonly ServerUsageHistoryPoint[];
    /** Some stretch of the range has samples. */
    readonly recorded: boolean;
    /** Some stretch reports players, so a players graph means something. */
    readonly players: boolean;
    /** CPU in percent and memory and disk in bytes; 0 when unlimited. */
    readonly limits: { readonly cpu: number; readonly memory: number; readonly disk: number };
}

declare module '../registry' {
    interface ViewModels {
        'server.usageHistory': ServerUsageHistoryModel;
    }
    interface ViewInputs {
        /** The console is showing; the history is only read then. Defaults to true. */
        'server.usageHistory': { readonly active?: boolean };
    }
}

const EMPTY = { cpu: null, memory: null, disk: null, rx: null, tx: null, players: null } as const;

/** Every stretch from `from` to `to`, filled from the points the API returned (it leaves out empty stretches). */
export function usageHistoryPoints(history: UsageHistory): ServerUsageHistoryPoint[] {
    const bucketMs = history.bucket_seconds * 1000;
    const from = Date.parse(history.from);
    const to = Date.parse(history.to);
    const byStart = new Map(history.points.map((point) => [Date.parse(point.at), point]));
    const points: ServerUsageHistoryPoint[] = [];

    if (!Number.isFinite(from) || !Number.isFinite(to) || bucketMs <= 0) {
        return points;
    }

    for (let t = from; t <= to; t += bucketMs) {
        const point = byStart.get(t);

        points.push(
            point
                ? {
                      t,
                      cpu: point.cpu,
                      memory: point.memory_bytes,
                      disk: point.disk_bytes,
                      rx: point.network_rx_bytes_per_second,
                      tx: point.network_tx_bytes_per_second,
                      players: point.players,
                  }
                : { t, ...EMPTY }
        );
    }

    return points;
}

function useServerUsageHistoryModel({ active = true }: { readonly active?: boolean }): ServerUsageHistoryModel {
    const { identifier, limits } = useLoadedServer().attributes;
    const featureOn = useFeature('usage-history');
    const [allowed] = usePermissions('websocket.connect');
    const [range, setRange] = useState<ServerUsageHistoryRange>('24h');
    const available = featureOn && allowed;
    const query = useUsageHistory(identifier, range, available && active);
    const history = query.data;

    return useMemo(() => {
        const points = history ? usageHistoryPoints(history) : [];

        return {
            available,
            range,
            ranges: USAGE_HISTORY_RANGES,
            setRange,
            loading: !history && !query.isError,
            failed: query.isError && !history,
            bucketMs: (history?.bucket_seconds ?? 0) * 1000,
            points,
            recorded: points.some((point) => point.cpu !== null),
            players: points.some((point) => point.players !== null),
            limits: { cpu: limits.cpu, memory: mbToBytes(limits.memory), disk: mbToBytes(limits.disk) },
        };
    }, [available, range, history, query.isError, limits]);
}

const noop = () => {};

const HOUR = 3_600_000;
const GiB = 1024 ** 3;

/** A day of 5-minute points ending now; the server was stopped for a while in the middle. */
function historyFixture(options: Partial<ServerUsageHistoryModel> = {}, withPlayers = true): ServerUsageHistoryModel {
    const bucketMs = 5 * 60_000;
    const end = Math.floor(Date.now() / bucketMs) * bucketMs;
    const points = Array.from({ length: 289 }, (_, index): ServerUsageHistoryPoint => {
        const t = end - (288 - index) * bucketMs;

        if (index > 120 && index < 150) {
            return { t, ...EMPTY };
        }

        return {
            t,
            cpu: 25 + 15 * Math.sin(index / 12),
            memory: 1.2 * GiB + 0.3 * GiB * Math.sin(index / 30),
            disk: 3 * GiB + index * 2 * 1024 ** 2,
            rx: 40_000 + 12_000 * Math.cos(index / 9),
            tx: 9_000 + 3_000 * Math.sin(index / 7),
            players: withPlayers ? Math.max(0, Math.round(4 + 4 * Math.sin((t / HOUR) * 0.26))) : null,
        };
    });

    return {
        available: true,
        range: '24h',
        ranges: USAGE_HISTORY_RANGES,
        setRange: noop,
        loading: false,
        failed: false,
        bucketMs,
        points,
        recorded: true,
        players: true,
        limits: { cpu: 100, memory: 2 * GiB, disk: 10 * GiB },
        ...options,
    };
}

implementViews({
    'server.usageHistory': {
        use: useServerUsageHistoryModel,
        fixtures: {
            day: () => historyFixture(),
            noPlayers: () => historyFixture({ players: false }, false),
            empty: () => historyFixture({ points: [], recorded: false, players: false }),
            loading: () => historyFixture({ loading: true, points: [], recorded: false, players: false }),
            failed: () => historyFixture({ failed: true, points: [], recorded: false, players: false }),
            unavailable: () => historyFixture({ available: false }),
        },
    },
});
