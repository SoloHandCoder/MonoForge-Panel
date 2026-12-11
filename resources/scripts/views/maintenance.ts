import { useEffect, useState } from 'react';
import { formatDate } from '@/lib/dates';

/** How often a countdown on the page moves on; it counts whole minutes, so twice a minute is enough. */
export const COUNTDOWN_TICK = 30_000;

const MINUTE = 60_000;

/**
 * The time until `to` in words, rounded up to the minute: "under a minute", "45 min",
 * "2 h 15 min", "3 days", and "now" once it has come; rounding up never says "0 min" early.
 */
export function timeUntil(to: string, now: number = Date.now()): string {
    const minutes = Math.ceil((new Date(to).getTime() - now) / MINUTE);

    if (minutes <= 1) {
        return minutes <= 0 ? 'now' : 'under a minute';
    }

    if (minutes < 60) {
        return `${minutes} min`;
    }

    const hours = Math.floor(minutes / 60);

    if (hours >= 48) {
        return `${Math.floor(hours / 24)} days`;
    }

    const rest = minutes % 60;

    return rest === 0 ? `${hours} h` : `${hours} h ${rest} min`;
}

export interface MaintenanceTimes {
    readonly starts_at: string;
    readonly ends_at: string;
}

/** Whether the window is under way at `now` (the server's status is a minute old at most). */
export const maintenanceUnderway = (window: MaintenanceTimes, now: number = Date.now()): boolean =>
    new Date(window.starts_at).getTime() <= now;

/** One line on when the maintenance happens, counting down to its start or, during it, to its end. */
export function maintenanceWhen(window: MaintenanceTimes, now: number = Date.now()): string {
    const ends = formatDate(window.ends_at, 'D MMM, HH:mm');

    if (maintenanceUnderway(window, now)) {
        return `Under way, ends in ${timeUntil(window.ends_at, now)} (${ends}).`;
    }

    return `Starts in ${timeUntil(window.starts_at, now)} (${formatDate(window.starts_at, 'D MMM, HH:mm')}), until ${ends}.`;
}

/**
 * The current time, moved on every COUNTDOWN_TICK while `enabled`, so a countdown re-renders
 * without a timer per banner. Off, it stays where it was and costs nothing.
 */
export function useCountdownClock(enabled: boolean): number {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        if (!enabled) {
            return;
        }

        setNow(Date.now());
        const timer = window.setInterval(() => setNow(Date.now()), COUNTDOWN_TICK);

        return () => window.clearInterval(timer);
    }, [enabled]);

    return now;
}
