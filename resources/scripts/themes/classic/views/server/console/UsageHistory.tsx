import { useEffect, useId, useRef, useState, type KeyboardEvent, type ReactNode, type RefObject } from 'react';
import { ArrowDownUp, Cpu, HardDrive, History, MemoryStick, Users } from 'lucide-react';
import { Button, bytesToString, cn, formatDate, Spinner } from '@/sdk';
import type { ServerUsageHistoryPoint, ServerUsageHistoryRange, ViewProps } from '@/sdk/theme';

const HEIGHT = 132;
const AXIS_WIDTH = 64;
const AXIS_HEIGHT = 18;
const TOP = 8;
const PRIMARY = 'var(--chart-1)';
const SECONDARY = 'var(--chart-2)';

interface HistorySeries {
    readonly label: string;
    readonly color: string;
    readonly values: readonly (number | null)[];
}

/** A round maximum just above the data, so the top gridline reads as a plain number. */
function niceMax(max: number): number {
    if (max <= 0) {
        return 1;
    }

    const magnitude = 10 ** Math.floor(Math.log10(max));
    const step = [1, 2, 2.5, 5, 10].find((candidate) => candidate * magnitude >= max) ?? 10;

    return step * magnitude;
}

/** The element's width in whole pixels; 0 until it has been measured. */
function useWidth(ref: RefObject<HTMLElement | null>): number {
    const [width, setWidth] = useState(0);

    useEffect(() => {
        const element = ref.current;

        if (!element) {
            return;
        }

        const observer = new ResizeObserver((entries) => {
            const entry = entries.at(-1);

            if (entry) {
                setWidth(Math.floor(entry.contentRect.width));
            }
        });

        observer.observe(element);

        return () => observer.disconnect();
    }, [ref]);

    return width;
}

interface RunPoint {
    readonly index: number;
    readonly value: number;
}

/** The lines of a series as SVG paths, broken where the server was stopped; a lone point is drawn as a dot. */
function seriesRuns(values: readonly (number | null)[], x: (index: number) => number, y: (value: number) => number) {
    const runs: RunPoint[][] = [];
    let run: RunPoint[] = [];

    for (const [index, value] of values.entries()) {
        if (value === null) {
            if (run.length) {
                runs.push(run);
            }

            run = [];
        } else {
            run.push({ index, value });
        }
    }

    if (run.length) {
        runs.push(run);
    }

    return runs.map((points) => {
        const line = points
            .map(({ index, value }, i) => `${i === 0 ? 'M' : 'L'}${x(index).toFixed(1)} ${y(value).toFixed(1)}`)
            .join(' ');
        const start = points.at(0)?.index ?? 0;
        const end = points.at(-1)?.index ?? start;

        return {
            line,
            first: x(start).toFixed(1),
            last: x(end).toFixed(1),
            lone: points.length === 1 ? (points.at(0) ?? null) : null,
        };
    });
}

const RANGE_NAMES = {
    '24h': 'the last 24 hours',
    '7d': 'the last 7 days',
    '30d': 'the last 30 days',
} satisfies Record<ServerUsageHistoryRange, string>;

/** Where a time label sits: the first and last hug the plot's edges, the middle one centres on its point. */
function labelPlacement(position: number, count: number, x: number, width: number) {
    if (position === 0) {
        return { anchor: 'start' as const, x: AXIS_WIDTH };
    }

    if (position === count - 1) {
        return { anchor: 'end' as const, x: width };
    }

    return { anchor: 'middle' as const, x };
}

/** The point a key moves to from the active one, or undefined for a key that does not move. */
function keyTarget(key: string, active: number | null, count: number): number | undefined {
    switch (key) {
        case 'ArrowLeft':
            return (active ?? count) - 1;
        case 'ArrowRight':
            return (active ?? -1) + 1;
        case 'Home':
            return 0;
        case 'End':
            return count - 1;
        default:
            return undefined;
    }
}

const timeFormat = (range: ServerUsageHistoryRange) => (range === '24h' ? 'HH:mm' : 'MMM D, HH:mm');
const axisFormat = (range: ServerUsageHistoryRange) => (range === '24h' ? 'HH:mm' : 'MMM D');

function HistoryChart({
    title,
    icon,
    times,
    series,
    format,
    range,
    limit,
}: {
    title: string;
    icon: ReactNode;
    times: readonly number[];
    series: readonly HistorySeries[];
    format: (value: number) => string;
    range: ServerUsageHistoryRange;
    /** Shown beside the peak; 0 or undefined when unlimited or not meaningful. */
    limit?: string;
}) {
    const frame = useRef<HTMLDivElement>(null);
    const width = useWidth(frame);
    const [active, setActive] = useState<number | null>(null);
    const uid = useId();

    const known = series.flatMap((entry) => entry.values.filter((value): value is number => value !== null));
    const peak = known.length ? Math.max(...known) : 0;
    const max = niceMax(peak);
    const plotWidth = Math.max(0, width - AXIS_WIDTH);
    const plotHeight = HEIGHT - AXIS_HEIGHT - TOP;
    const x = (index: number) =>
        AXIS_WIDTH + (times.length > 1 ? (index / (times.length - 1)) * plotWidth : plotWidth / 2);
    const y = (value: number) => TOP + plotHeight - (Math.min(value, max) / max) * plotHeight;
    const describe = (index: number) =>
        `${formatDate(new Date(times[index]), timeFormat(range))}: ${series
            .map((entry) => {
                const value = entry.values[index];

                return `${series.length > 1 ? `${entry.label} ` : ''}${value === null ? 'stopped' : format(value)}`;
            })
            .join(', ')}`;

    const onKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        if (!times.length) {
            return;
        }

        const next = keyTarget(event.key, active, times.length);

        if (next !== undefined) {
            event.preventDefault();
            setActive(Math.min(times.length - 1, Math.max(0, next)));
        } else if (event.key === 'Escape') {
            setActive(null);
        }
    };

    const onPointer = (clientX: number) => {
        const box = frame.current?.getBoundingClientRect();

        if (!box || times.length === 0 || plotWidth <= 0) {
            return;
        }

        const ratio = (clientX - box.left - AXIS_WIDTH) / plotWidth;

        setActive(Math.min(times.length - 1, Math.max(0, Math.round(ratio * (times.length - 1)))));
    };

    const labelled = times.length ? [...new Set([0, Math.floor((times.length - 1) / 2), times.length - 1])] : [];
    const summary = `${title}: peak ${format(peak)} over ${RANGE_NAMES[range]}.`;

    return (
        <div className='rounded-lg border border-border bg-background/40 p-3'>
            <div className='mb-2 flex items-start justify-between gap-2'>
                <h3 className='flex items-center gap-1.5 text-xs font-medium text-muted-foreground'>
                    {icon}
                    {title}
                </h3>
                <p className='text-right text-xs text-muted-foreground tabular-nums'>
                    Peak <span className='font-semibold text-foreground'>{format(peak)}</span>
                    {limit && <span> / {limit}</span>}
                </p>
            </div>
            {series.length > 1 && (
                <p className='mb-1 flex gap-3 text-xs text-muted-foreground'>
                    {series.map((entry) => (
                        <span key={entry.label} className='flex items-center gap-1'>
                            <span
                                aria-hidden='true'
                                className='size-1.5 rounded-full'
                                style={{ backgroundColor: entry.color }}
                            />
                            {entry.label}
                        </span>
                    ))}
                </p>
            )}
            <div
                ref={frame}
                className='relative rounded-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none'
                style={{ height: HEIGHT }}
                role='group'
                aria-label={summary}
                aria-describedby={`${uid}-hint`}
                tabIndex={0}
                onKeyDown={onKeyDown}
                onBlur={() => setActive(null)}
                onMouseMove={(event) => onPointer(event.clientX)}
                onMouseLeave={() => setActive(null)}
            >
                <span id={`${uid}-hint`} className='sr-only'>
                    Use the left and right arrow keys to read each point.
                </span>
                {width > 0 && (
                    <svg width={width} height={HEIGHT} aria-hidden='true' className='block overflow-visible'>
                        {[0, max / 2, max].map((tick) => (
                            <g key={tick}>
                                <line
                                    x1={AXIS_WIDTH}
                                    x2={width}
                                    y1={y(tick)}
                                    y2={y(tick)}
                                    stroke='var(--border)'
                                    strokeWidth={1}
                                />
                                <text
                                    x={AXIS_WIDTH - 6}
                                    y={y(tick)}
                                    textAnchor='end'
                                    dominantBaseline='middle'
                                    fill='var(--muted-foreground)'
                                    fontSize={11}
                                >
                                    {format(tick)}
                                </text>
                            </g>
                        ))}
                        {series.map((entry, seriesIndex) =>
                            seriesRuns(entry.values, x, y).map((run) => (
                                <g key={`${entry.label}-${run.first}`}>
                                    {seriesIndex === 0 && !run.lone && (
                                        <path
                                            d={`${run.line} L${run.last} ${y(0)} L${run.first} ${y(0)} Z`}
                                            fill={entry.color}
                                            opacity={0.14}
                                        />
                                    )}
                                    {run.lone ? (
                                        <circle
                                            cx={x(run.lone.index)}
                                            cy={y(run.lone.value)}
                                            r={1.75}
                                            fill={entry.color}
                                        />
                                    ) : (
                                        <path
                                            d={run.line}
                                            fill='none'
                                            stroke={entry.color}
                                            strokeWidth={1.5}
                                            strokeLinejoin='round'
                                            strokeLinecap='round'
                                        />
                                    )}
                                </g>
                            ))
                        )}
                        {active !== null && (
                            <g>
                                <line
                                    x1={x(active)}
                                    x2={x(active)}
                                    y1={TOP}
                                    y2={TOP + plotHeight}
                                    stroke='var(--muted-foreground)'
                                    strokeDasharray='3 3'
                                />
                                {series.map((entry) => {
                                    const value = entry.values[active];

                                    return value === null ? null : (
                                        <circle
                                            key={entry.label}
                                            cx={x(active)}
                                            cy={y(value)}
                                            r={3}
                                            fill={entry.color}
                                        />
                                    );
                                })}
                            </g>
                        )}
                        {labelled.map((index, position) => {
                            const label = labelPlacement(position, labelled.length, x(index), width);

                            return (
                                <text
                                    key={index}
                                    x={label.x}
                                    y={HEIGHT - 4}
                                    textAnchor={label.anchor}
                                    fill='var(--muted-foreground)'
                                    fontSize={11}
                                >
                                    {formatDate(new Date(times[index]), axisFormat(range))}
                                </text>
                            );
                        })}
                    </svg>
                )}
                {active !== null && (
                    <div
                        className='pointer-events-none absolute top-0 z-10 rounded-md border border-border bg-popover px-2.5 py-1.5 text-xs shadow-md'
                        style={{ left: Math.min(Math.max(0, x(active) - 80), Math.max(0, width - 160)) }}
                    >
                        <p className='text-muted-foreground'>
                            {formatDate(new Date(times[active]), timeFormat(range))}
                        </p>
                        {series.map((entry) => {
                            const value = entry.values[active];

                            return (
                                <p key={entry.label} className='font-medium text-foreground tabular-nums'>
                                    {series.length > 1 && `${entry.label}: `}
                                    {value === null ? 'Stopped' : format(value)}
                                </p>
                            );
                        })}
                    </div>
                )}
                <p className='sr-only' aria-live='polite'>
                    {active === null ? '' : describe(active)}
                </p>
            </div>
        </div>
    );
}

const percent = (value: number) => `${value.toFixed(value >= 10 ? 0 : 1)}%`;
const bytes = (value: number) => bytesToString(Math.round(value));
const rate = (value: number) => `${bytesToString(Math.round(value))}/s`;
const count = (value: number) => String(Math.round(value));

/** The CPU, memory, disk, network and player history below the console, over a day, a week or a month. */
export default function UsageHistory({ model, className }: ViewProps<'server.usageHistory'>) {
    const headingId = useId();

    if (!model.available) {
        return null;
    }

    const times = model.points.map((point) => point.t);
    const values = (pick: (point: ServerUsageHistoryPoint) => number | null) => model.points.map(pick);
    const { limits, range } = model;

    let content: ReactNode;

    if (model.loading) {
        content = (
            <div className='flex items-center justify-center gap-2 py-8 text-sm text-muted-foreground'>
                <Spinner size='small' />
                Loading the usage history…
            </div>
        );
    } else if (model.failed) {
        content = <p className='py-4 text-sm text-destructive'>The usage history could not be loaded.</p>;
    } else if (model.recorded) {
        content = (
            <div className='grid grid-cols-1 gap-3 md:grid-cols-2'>
                <HistoryChart
                    title='CPU Load'
                    icon={<Cpu aria-hidden='true' className='size-3.5' />}
                    times={times}
                    series={[{ label: 'CPU', color: PRIMARY, values: values((point) => point.cpu) }]}
                    format={percent}
                    range={range}
                    limit={limits.cpu ? `${limits.cpu}%` : undefined}
                />
                <HistoryChart
                    title='Memory'
                    icon={<MemoryStick aria-hidden='true' className='size-3.5' />}
                    times={times}
                    series={[{ label: 'Memory', color: PRIMARY, values: values((point) => point.memory) }]}
                    format={bytes}
                    range={range}
                    limit={limits.memory ? bytes(limits.memory) : undefined}
                />
                <HistoryChart
                    title='Disk'
                    icon={<HardDrive aria-hidden='true' className='size-3.5' />}
                    times={times}
                    series={[{ label: 'Disk', color: PRIMARY, values: values((point) => point.disk) }]}
                    format={bytes}
                    range={range}
                    limit={limits.disk ? bytes(limits.disk) : undefined}
                />
                <HistoryChart
                    title='Network'
                    icon={<ArrowDownUp aria-hidden='true' className='size-3.5' />}
                    times={times}
                    series={[
                        { label: 'Inbound', color: PRIMARY, values: values((point) => point.rx) },
                        { label: 'Outbound', color: SECONDARY, values: values((point) => point.tx) },
                    ]}
                    format={rate}
                    range={range}
                />
                {model.players && (
                    <HistoryChart
                        title='Players'
                        icon={<Users aria-hidden='true' className='size-3.5' />}
                        times={times}
                        series={[{ label: 'Players', color: PRIMARY, values: values((point) => point.players) }]}
                        format={count}
                        range={range}
                    />
                )}
            </div>
        );
    } else {
        content = (
            <p className='py-4 text-sm text-muted-foreground'>
                Nothing recorded in this range yet. The panel notes the server&apos;s usage once a minute while it runs.
            </p>
        );
    }

    return (
        <section aria-labelledby={headingId} className={cn('rounded-xl border border-border bg-card p-3', className)}>
            <div className='mb-3 flex flex-wrap items-center justify-between gap-2'>
                <h2 id={headingId} className='flex items-center gap-1.5 text-sm font-medium text-foreground'>
                    <History aria-hidden='true' className='size-4' />
                    Usage history
                </h2>
                <div className='flex flex-wrap gap-1' role='group' aria-label='Time range'>
                    {model.ranges.map((option) => (
                        <Button.Text
                            key={option.value}
                            type='button'
                            size='xsmall'
                            color={model.range === option.value ? 'primary' : 'grey'}
                            aria-pressed={model.range === option.value}
                            onClick={() => model.setRange(option.value)}
                        >
                            {option.label}
                        </Button.Text>
                    ))}
                </div>
            </div>
            {content}
        </section>
    );
}
