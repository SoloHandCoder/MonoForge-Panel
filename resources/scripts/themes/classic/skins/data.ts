import type { CompleteSkin, UiTone } from '@/sdk/theme';

const fading = { fetching: { true: 'opacity-55' } };

export const table = {
    root: '@container overflow-hidden rounded-lg border border-border bg-card',
    empty: { base: 'flex transition-opacity', variants: fading },
    scroller: 'relative overflow-x-auto scrollbar-thin scrollbar-thumb-(--scrollbar-thumb)',
    table: 'w-full border-collapse text-left text-sm',
    head: 'border-b border-border',
    headerRow: '',
    headerCell: 'h-10 whitespace-nowrap px-4 text-xs font-medium text-muted-foreground',
    body: { base: 'divide-y divide-border transition-opacity', variants: fading },
    row: 'transition-colors hover:bg-muted/35',
    cell: 'px-4 py-3 align-middle text-foreground',
} satisfies CompleteSkin<'Table'>;

export const pagination = {
    root: 'mt-4 flex justify-center',
    page: 'p-0 w-9 h-9 not-last-of-type:mr-2',
} satisfies CompleteSkin<'Pagination'>;

export const code = {
    root: {
        base: 'font-mono px-1.5 py-0.5 inline-block rounded-sm',
        variants: { dark: { true: 'bg-muted text-foreground', false: 'bg-sunken' } },
    },
} satisfies CompleteSkin<'Code'>;

export const copyOnClick = {
    root: 'fixed z-50 bottom-0 right-0 m-4',
    status: 'rounded-md border border-border py-2.5 px-4 text-sm text-foreground bg-popover',
    message: '',
    target: 'cursor-pointer',
} satisfies CompleteSkin<'CopyOnClick'>;

export const avatar = { root: '' } satisfies CompleteSkin<'Avatar'>;

/** A tile's bar on a phone, by tone. */
const tileFill = {
    neutral: 'bg-card',
    success: 'bg-success',
    warning: 'bg-warning',
    danger: 'bg-destructive',
    info: 'bg-primary',
    accent: 'bg-accent',
} satisfies Record<UiTone, string>;
/** The icon, and the value of an inline stat, by tone. */
const inlineInk = {
    neutral: 'text-muted-foreground',
    success: 'text-success',
    warning: 'text-warning',
    danger: 'text-destructive',
    info: 'text-primary',
    accent: 'text-accent',
} satisfies Record<UiTone, string>;

export const stat = {
    root: {
        variants: {
            variant: {
                tile: 'relative flex items-center rounded-lg border border-border bg-card px-4 py-3',
                // The icon and value share a centred line and the limit takes the next.
                inline: 'flex flex-wrap justify-center',
            },
        },
    },
    indicator: ({ variant, tone }) =>
        variant === 'tile' ? `absolute top-0 left-0 h-full w-1 rounded-l-sm sm:hidden ${tileFill[tone]}` : 'hidden',
    icon: ({ variant }) => (variant === 'tile' ? 'hidden shrink-0 self-start pt-0.5 sm:mr-3 sm:flex' : 'flex'),
    glyph: ({ variant, tone }) =>
        variant === 'tile' ? `size-4 ${inlineInk[tone]}` : `size-[1em] shrink-0 ${inlineInk[tone]}`,
    body: {
        variants: {
            variant: {
                tile: 'flex w-full flex-wrap content-center items-baseline overflow-hidden',
                // Its parts join the root's lines.
                inline: 'contents',
            },
        },
    },
    label: {
        variants: {
            variant: {
                tile: 'basis-full text-xs leading-tight md:text-sm text-muted-foreground',
                inline: 'sr-only',
            },
        },
    },
    value: ({ variant, tone, unavailable }) =>
        variant === 'tile'
            ? `mt-1 h-7 min-w-0 truncate text-lg font-medium leading-7 tabular-nums md:text-xl ${unavailable ? 'text-muted-foreground' : 'text-foreground'}`
            : `ml-2 text-sm ${unavailable ? 'text-muted-foreground' : inlineInk[tone]}`,
    limit: {
        variants: {
            variant: {
                tile: 'ml-1 shrink-0 select-none text-xs text-muted-foreground',
                inline: 'mt-1 basis-full text-center text-xs text-muted-foreground',
            },
        },
    },
} satisfies CompleteSkin<'Stat'>;

export const chartCard = {
    root: 'group relative rounded-lg border border-border bg-card pt-2',
    header: 'flex items-center justify-between px-4 py-2',
    title: 'text-sm text-muted-foreground',
    legend: 'text-sm flex items-center',
    body: 'z-10 ml-2',
} satisfies CompleteSkin<'ChartCard'>;
