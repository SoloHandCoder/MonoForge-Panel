import { queryOptions, useQuery } from '@tanstack/react-query';
import { apiGetTheServerOfTheWeekOptions } from '@/api/generated/@tanstack/react-query.gen';
import type { ApiGetTheServerOfTheWeekResponse } from '@/api/generated';
import { useFeature } from '@/features';

export type ServerOfTheWeek = ApiGetTheServerOfTheWeekResponse;
export type FeaturedServer = NonNullable<ServerOfTheWeek['server']>;

/** This week's pick: the server, and whether the votes or an administrator chose it. */
export interface WeeklyPick {
    server: FeaturedServer;
    source: NonNullable<ServerOfTheWeek['source']>;
}

/** The panel caches the pick for a minute; it changes once a week or when an admin picks one. */
export const serverOfTheWeekQueryOptions = () =>
    queryOptions({
        ...apiGetTheServerOfTheWeekOptions(),
        staleTime: 5 * 60_000,
        retry: false,
    });

/**
 * The server of the week featured on the discovery page and the homepage. Not asked at all while
 * the feature is off (its endpoint answers 404 then); `server` is null when the week has no pick.
 */
export const useServerOfTheWeek = (): WeeklyPick | null => {
    const enabled = useFeature('server-of-the-week');
    const { data } = useQuery({ ...serverOfTheWeekQueryOptions(), enabled });

    if (!enabled || !data?.server) {
        return null;
    }

    return { server: data.server, source: data.source ?? 'auto' };
};
