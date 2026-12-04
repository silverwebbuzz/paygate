import { formatPaise } from '@/lib/money';
import type { Tone } from '@/lib/status';
import { cn } from '@/lib/utils';

const SUB_TONES: Record<'up' | 'down' | 'warn' | 'neutral', string> = {
    up: 'text-ok',
    down: 'text-er',
    warn: 'text-wn',
    neutral: 'text-tx3',
};

/** Dashboard metric card. */
export function KpiCard({
    label,
    value,
    sub,
    trend = 'neutral',
}: {
    label: string;
    value: string;
    sub?: string;
    trend?: keyof typeof SUB_TONES;
}) {
    return (
        <div className="flex flex-col gap-1.5 rounded-[10px] border border-ln bg-sf px-3.5 py-[13px]">
            <div className="text-xs text-tx2">{label}</div>
            <div className="text-xl font-semibold tracking-[-.02em]">
                {value}
            </div>
            {sub && (
                <div className={cn('text-xs', SUB_TONES[trend])}>{sub}</div>
            )}
        </div>
    );
}

/** Which box colour each status tone gets (FIGURE_COLORS). */
const TONE_COLORS: Record<Tone, FigureColor> = {
    ok: 'green',
    er: 'red',
    wn: 'orange',
    hd: 'orange',
    in: 'blue',
    rv: 'blue',
    nt: 'blue',
};

/**
 * One value in the shared box style (client request 2026-12-04: every
 * page's top boxes look the same). `icon` is no longer shown; kept so
 * callers need no change. Prefer FigureTile for count and amount.
 */
export function StatTile({
    label,
    value,
    tone = 'nt',
}: {
    label: string;
    value: string;
    icon?: string;
    tone?: Tone;
}) {
    return <FigureTile label={label} color={TONE_COLORS[tone]} value={value} />;
}

/** A row of boxes (same as FigureGrid). */
export function KpiGrid({ children }: { children: React.ReactNode }) {
    return <FigureGrid>{children}</FigureGrid>;
}

/**
 * The dashboard's colours (client request 2026-12-04): blue = total /
 * other, green = success, red = failed, orange = waiting.
 */
export const FIGURE_COLORS = {
    blue: '#2563eb',
    green: '#16a34a',
    red: '#dc2626',
    orange: '#d97706',
} as const;

export type FigureColor = keyof typeof FIGURE_COLORS;

/**
 * The shared top box (client requests 2026-12-04): a coloured top edge,
 * title, an optional grey line, then Count and Amount side by side (amount
 * in the box's colour), as on the dashboard. With only one of count,
 * amount or `value` it shows that one value, in the box's colour.
 * Clickable when `onClick` is given (e.g. a queue's tab).
 *
 * Colours: blue = total / other, green = success, orange = waiting,
 * red = failed. Order on every page: total, success, waiting, failed,
 * then the rest.
 */
export function FigureTile({
    label,
    hint,
    color,
    count,
    amount,
    value,
    onClick,
    active = false,
}: {
    label: string;
    hint?: string;
    color: FigureColor;
    count?: number;
    amount?: number;
    value?: string;
    onClick?: () => void;
    active?: boolean;
}) {
    const hex = FIGURE_COLORS[color];
    const money = amount === undefined ? null : formatPaise(amount);
    const single = value ?? money ?? (count ?? 0).toLocaleString('en-IN');
    const body = (
        <>
            <span className="block h-1" style={{ background: hex }} />
            <span className="flex flex-col gap-2 px-4 pt-2.5 pb-3">
                <span className="block">
                    <span className="flex items-center gap-2 text-[13px] font-semibold text-tx">
                        <span
                            className="size-2 flex-none rounded-full"
                            style={{ background: hex }}
                        />
                        {label}
                    </span>
                    {hint && (
                        <span
                            className="block truncate pl-4 text-[11px] text-tx3"
                            title={hint}
                        >
                            {hint}
                        </span>
                    )}
                </span>
                {count !== undefined && money !== null ? (
                    <span className="grid grid-cols-[minmax(0,2fr)_minmax(0,5fr)] gap-3 pl-4">
                        <span className="min-w-0">
                            <span className="block text-[11px] text-tx3">
                                Count
                            </span>
                            <span className="block truncate text-[19px] leading-tight font-bold tracking-[-.02em] text-tx">
                                {count.toLocaleString('en-IN')}
                            </span>
                        </span>
                        <span className="min-w-0">
                            <span className="block text-[11px] text-tx3">
                                Amount
                            </span>
                            <span
                                className="block truncate text-[19px] leading-tight font-bold tracking-[-.02em]"
                                style={{ color: hex }}
                                title={money}
                            >
                                {money}
                            </span>
                        </span>
                    </span>
                ) : (
                    <span
                        className="block truncate pl-4 text-[19px] leading-tight font-bold tracking-[-.02em]"
                        style={{ color: hex }}
                        title={single}
                    >
                        {single}
                    </span>
                )}
            </span>
        </>
    );
    const frame = 'block overflow-hidden rounded-[10px] border bg-sf text-left';

    return onClick ? (
        <button
            type="button"
            onClick={onClick}
            className={cn(
                frame,
                active
                    ? 'border-ac shadow-[0_0_0_3px_var(--color-acs)]'
                    : 'border-ln hover:border-ac',
            )}
        >
            {body}
        </button>
    ) : (
        <div className={cn(frame, 'border-ln')}>{body}</div>
    );
}

/** A row of FigureTiles: as many as fit, each at least 250 px. */
export function FigureGrid({ children }: { children: React.ReactNode }) {
    return (
        <div className="grid grid-cols-[repeat(auto-fill,minmax(250px,1fr))] gap-3">
            {children}
        </div>
    );
}
