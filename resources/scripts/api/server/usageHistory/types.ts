import type { ClientServerUsageHistoryAttributes } from '@/api/generated/types.gen';

/** A server's usage history as the API returns it: the points of a range that have samples. */
export type UsageHistory = ClientServerUsageHistoryAttributes;
export type UsageHistoryRange = UsageHistory['range'];
export type UsageHistoryPoint = UsageHistory['points'][number];
