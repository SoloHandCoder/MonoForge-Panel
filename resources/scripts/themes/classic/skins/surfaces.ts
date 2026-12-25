import type { CompleteSkin, UiTone } from '@/sdk/theme';

export const card = {
    root: {
        base: 'rounded-lg border border-border bg-card',
        variants: {
            titled: { true: '', false: 'relative p-5' },
            loading: { true: 'relative' },
        },
    },
    header: {
        base: 'px-5 pt-4',
        variants: { actions: { true: 'flex items-center justify-between gap-3' } },
    },
    title: 'font-header text-base font-medium text-foreground',
    icon: 'mr-2 text-muted-foreground',
    actions: 'flex shrink-0 items-center gap-2',
    body: 'p-5 pt-4',
} satisfies CompleteSkin<'Card'>;

const statusFills = {
    neutral: 'bg-popover',
    success: 'bg-success',
    warning: 'bg-warning',
    danger: 'bg-destructive',
    info: 'bg-primary',
    accent: 'bg-accent',
} satisfies Record<UiTone, string>;

export const listRow = {
    root: {
        base: 'group relative flex rounded-lg no-underline text-foreground items-center bg-card p-4 border border-border overflow-hidden',
        variants: {
            interactive: {
                true: 'transition-[background-color,border-color,color,box-shadow] duration-150 hover:bg-popover hover:border-input-border active:bg-popover/80',
            },
        },
    },
    icon: 'flex w-10 items-center justify-center text-muted-foreground',
    title: 'text-base font-medium wrap-break-word',
    description: 'text-sm text-muted-foreground wrap-break-word line-clamp-2',
    // A dot at the row's right edge.
    status: ({ status }) =>
        `absolute right-4 z-20 top-1/2 size-2 -translate-y-1/2 rounded-full ${statusFills[status ?? 'neutral']}`,
} satisfies CompleteSkin<'ListRow'>;

export const pageFooter = {
    root: 'page-width mb-4',
    text: 'text-center text-muted-foreground text-xs',
    link: 'no-underline text-muted-foreground hover:text-muted-foreground',
} satisfies CompleteSkin<'PageFooter'>;

export const pageHeading = {
    root: 'mb-8 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between',
    text: 'min-w-0',
    title: 'font-header text-2xl font-medium tracking-tight text-foreground',
    description: 'mt-1 text-sm leading-relaxed text-muted-foreground',
    actions: 'shrink-0',
} satisfies CompleteSkin<'PageHeading'>;
