import { keepPreviousData, queryOptions, useQuery } from '@tanstack/react-query';
import { clientGetServerUsageHistoryOptions } from '@/api/generated/@tanstack/react-query.gen';
import { useFeature } from '@/features';
import type { UsageHistoryRange } from './types';

export type { UsageHistory, UsageHistoryPoint, UsageHistoryRange } from './types';

export const USAGE_HISTORY_RANGES: readonly { value: UsageHistoryRange; label: string }[] = [
    { value: '24h', label: '24 hours' },
    { value: '7d', label: '7 days' },
    { value: '30d', label: '30 days' },
];

/** The panel records a row a minute and caches each answer for a minute, so asking more often shows nothing new. */
export const USAGE_HISTORY_POLL_INTERVAL = 60_000;

export const usageHistoryQueryOptions = (uuid: string, range: UsageHistoryRange) =>
    queryOptions({
        ...clientGetServerUsageHistoryOptions({ path: { server_uuid: uuid }, query: { range } }),
        refetchInterval: USAGE_HISTORY_POLL_INTERVAL,
        staleTime: USAGE_HISTORY_POLL_INTERVAL / 2,
        placeholderData: keepPreviousData,
        select: (resource) => resource.attributes,
    });

/** The server's usage history; not asked for while the feature is off or `enabled` is false. */
export const useUsageHistory = (uuid: string, range: UsageHistoryRange, enabled: boolean) => {
    const featureOn = useFeature('usage-history');

    return useQuery({ ...usageHistoryQueryOptions(uuid, range), enabled: featureOn && enabled });
};
