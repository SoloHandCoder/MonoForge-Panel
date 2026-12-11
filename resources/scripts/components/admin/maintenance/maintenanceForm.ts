import type {
    AdminMaintenanceWindow,
    AdminMaintenanceWindowValues,
    MaintenanceScope,
    MaintenanceStatus,
} from '@/api/admin/maintenance/queries';
import { formatDate } from '@/lib/dates';
import type { UiTone } from '@/themes/skins';

export interface MaintenanceFormValues {
    title: string;
    message: string;
    scope: MaintenanceScope;
    nodes: (string | number)[];
    startsAt: string;
    endsAt: string;
    inGameWarnings: boolean;
}

/** The longest window the API takes. */
export const MAX_DAYS = 14;

const DAY = 86_400_000;

export const statusLabels = {
    planned: 'Planned',
    in_progress: 'In progress',
    ended: 'Ended',
} satisfies Record<MaintenanceStatus, string>;

export const statusTones = {
    planned: 'info',
    in_progress: 'warning',
    ended: 'neutral',
} satisfies Record<MaintenanceStatus, UiTone>;

/** `datetime-local` inputs hold local wall time without a zone; the API takes ISO 8601. */
export const toLocalInput = (iso: string | null | undefined): string =>
    iso ? formatDate(iso, 'YYYY-MM-DDTHH:mm') : '';

export const toIso = (local: string): string | null => {
    if (!local) {
        return null;
    }

    const date = new Date(local);

    return Number.isNaN(date.getTime()) ? null : date.toISOString();
};

export const formValues = (maintenance?: AdminMaintenanceWindow): MaintenanceFormValues => ({
    title: maintenance?.attributes.title ?? '',
    message: maintenance?.attributes.message ?? '',
    scope: maintenance?.attributes.scope ?? 'panel',
    nodes: maintenance?.attributes.nodes.map((node) => node.id) ?? [],
    startsAt: toLocalInput(maintenance?.attributes.starts_at),
    endsAt: toLocalInput(maintenance?.attributes.ends_at),
    inGameWarnings: maintenance?.attributes.in_game_warnings ?? false,
});

/** The request body: nodes only for a node window, times as ISO 8601. */
export const toRequestValues = (values: MaintenanceFormValues): AdminMaintenanceWindowValues => ({
    title: values.title.trim(),
    message: values.message.trim(),
    scope: values.scope,
    nodes: values.scope === 'nodes' ? values.nodes.map(Number) : [],
    starts_at: toIso(values.startsAt) ?? '',
    ends_at: toIso(values.endsAt) ?? '',
    in_game_warnings: values.inGameWarnings,
});

export const validateText = (label: string, max: number, value: string): string | undefined => {
    const length = value.trim().length;

    if (length === 0) {
        return `${label} is required.`;
    }

    return length > max ? `${label} must not exceed ${max} characters.` : undefined;
};

/** The end must come after the start, must not have passed, and is at most MAX_DAYS after the start. */
export const validateEnd = (startsAt: string, endsAt: string, now: number = Date.now()): string | undefined => {
    const starts = toIso(startsAt);
    const ends = toIso(endsAt);

    if (!ends) {
        return 'The end is required.';
    }

    if (starts && ends <= starts) {
        return 'Must be after the start.';
    }

    if (new Date(ends).getTime() <= now) {
        return 'Must be in the future.';
    }

    return starts && new Date(ends).getTime() - new Date(starts).getTime() > MAX_DAYS * DAY
        ? `A window lasts at most ${MAX_DAYS} days.`
        : undefined;
};
