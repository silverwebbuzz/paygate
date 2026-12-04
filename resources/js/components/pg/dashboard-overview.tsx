import { router, usePage } from '@inertiajs/react';
import { Component, Suspense, lazy, useState } from 'react';
import type { ReactNode } from 'react';
import { formatPaise } from '@/lib/money';
import { cn } from '@/lib/utils';
import type { UserType } from '@/types';
import { Panel } from './data-table';
import { MultiSelect } from './multi-select';

const ApexChart = lazy(() => import('./apex-chart'));

/** Shapes from App\Domain\Reporting\DashboardOverview. */
type Figures = {
    total_count: number;
    total_amount: number;
    success_count: number;
    success_amount: number;
    failed_count: number;
    failed_amount: number;
};

export type Overview = {
    direction: 'payin' | 'payout';
    summary: Figures;
    /** Waiting for a branch right now, from any day. */
    pending: { count: number; amount: number };
    bucket: 'hour' | 'day';
    points: (Figures & { at: string })[];
    methods: { method: string; count: number; amount: number }[];
};

type Org = { id: string; code: string; name: string };

/** Pay-in, then Pay-out; null for a partner without pay-out. */
export type Overviews = { payin: Overview; payout: Overview | null };

export type OverviewFilters = {
    partners: string[];
    branches: string[];
};

export type OverviewOptions = { partners: Org[]; branches: Org[] } | null;

type Period = { range: string; from: string; to: string; label: string };

const RANGES: [string, string][] = [
    ['1h', '1h'],
    ['24h', '24h'],
    ['7d', '7 Days'],
    ['30d', '30 Days'],
    ['today', 'Today'],
    ['yesterday', 'Yesterday'],
    ['this_month', 'This Month'],
    ['prev_month', 'Previous Month'],
];

const METHODS: Record<string, string> = {
    upi: 'UPI',
    qr: 'QR',
    upi_intent: 'UPI Intent',
    bank_transfer: 'Bank transfer',
    other: 'Other',
};

const COLORS = {
    total: '#2563eb',
    success: '#16a34a',
    failed: '#dc2626',
    pending: '#d97706',
};

/** "2026-09-25T14:30" in business time, for the date-time pickers. */
const local = (iso: string) => iso.slice(0, 16);

/**
 * The top of the dashboard, laid out like the client's existing system:
 * range buttons, filters (admin: partners and branches) with a date-time
 * range, then a Pay-in section and below it a Pay-out section (no tab,
 * client request 2026-12-04; a partner without pay-out sees Pay-in only),
 * each with total / successful / failed / pending cards, then four charts
 * with their own Pay-in / Pay-out and Amount / Count switches. Total counts by created time, Successful and
 * Failed by the time money moved (paid / approved / failed), Pending is
 * live (client decision 2026-12-04: matches the Withdrawal page and
 * settlement). Only super admins see the charts and their switches; other
 * admin roles, branches and partners see the cards only (client requests
 * 2026-11-24).
 */
export function DashboardOverview({
    portal,
    home,
    period,
    filters,
    options,
    overview,
}: {
    portal: UserType;
    home: string;
    period: Period;
    filters: OverviewFilters;
    options: OverviewOptions;
    overview: Overviews;
}) {
    const [measure, setMeasure] = useState<'amount' | 'count'>('amount');
    const [chartDirection, setChartDirection] = useState<'payin' | 'payout'>(
        'payin',
    );
    const chart =
        (chartDirection === 'payout' ? overview.payout : null) ??
        overview.payin;
    // Super admins only; other admins, branches and partners see the cards
    // only (client requests 2026-11-24).
    const { superAdmin } = usePage().props;
    const showCharts = portal === 'admin' && superAdmin;
    const [draft, setDraft] = useState({
        partners: filters.partners,
        branches: filters.branches,
        from: local(period.from),
        to: local(period.to),
    });

    const visit = (query: Record<string, string | string[]>) =>
        router.get(
            home,
            {
                partners: filters.partners,
                branches: filters.branches,
                ...query,
            },
            { preserveState: true, preserveScroll: true },
        );

    const isAmount = measure === 'amount';
    const format = (value: number) =>
        isAmount
            ? compactRupees(value)
            : Math.round(value).toLocaleString('en-IN');
    const pick = (figures: Figures, key: 'total' | 'success' | 'failed') =>
        figures[`${key}_${measure}`];
    const slot = (at: string) =>
        chart.bucket === 'hour'
            ? `${at.slice(8, 10)}-${monthName(at)} ${at.slice(11, 16)}`
            : `${at.slice(8, 10)}-${monthName(at)}`;
    const noun = chart.direction === 'payin' ? 'Pay-in' : 'Pay-out';

    return (
        <div className="flex flex-col gap-3">
            {/* Range buttons */}
            <div className="flex flex-wrap items-center gap-2">
                {RANGES.map(([key, label]) => (
                    <button
                        key={key}
                        type="button"
                        onClick={() => visit({ range: key })}
                        className={cn(
                            'h-9 rounded-lg border px-4 text-[13px] font-medium transition-colors',
                            period.range === key
                                ? 'border-transparent bg-brand text-white'
                                : 'border-ln bg-sf text-tx2 hover:border-ac/40 hover:text-tx',
                        )}
                    >
                        {label}
                    </button>
                ))}
            </div>

            {/* Filters */}
            <form
                className="flex flex-wrap items-center gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    visit({
                        range: 'custom',
                        from: draft.from,
                        to: draft.to,
                        partners: draft.partners,
                        branches: draft.branches,
                    });
                }}
            >
                {options && (
                    <>
                        <MultiSelect
                            noun="partners"
                            items={options.partners}
                            selected={draft.partners}
                            onChange={(partners) =>
                                setDraft({ ...draft, partners })
                            }
                        />
                        <MultiSelect
                            noun="branches"
                            items={options.branches}
                            selected={draft.branches}
                            onChange={(branches) =>
                                setDraft({ ...draft, branches })
                            }
                        />
                    </>
                )}
                <input
                    type="datetime-local"
                    aria-label="From"
                    value={draft.from}
                    onChange={(event) =>
                        setDraft({ ...draft, from: event.target.value })
                    }
                    className="h-10 min-w-[200px] flex-1 rounded-lg border border-ln bg-sf px-3 text-[13px]"
                />
                <input
                    type="datetime-local"
                    aria-label="To"
                    value={draft.to}
                    onChange={(event) =>
                        setDraft({ ...draft, to: event.target.value })
                    }
                    className="h-10 min-w-[200px] flex-1 rounded-lg border border-ln bg-sf px-3 text-[13px]"
                />
                <button
                    type="submit"
                    className="h-10 min-w-[140px] rounded-lg bg-brand px-6 text-[13px] font-semibold text-white hover:brightness-110"
                >
                    Submit
                </button>
            </form>

            <span className="text-xs text-tx3">{period.label}</span>

            {/* Pay-in, then Pay-out: both at once, no tab */}
            <DirectionSection overview={overview.payin} />
            {overview.payout && <DirectionSection overview={overview.payout} />}

            {/* Charts (super admins only) */}
            {showCharts && (
                <div className="mt-1 flex flex-wrap items-center gap-3">
                    <span className="text-sm font-semibold text-tx2">
                        Charts
                    </span>
                    {overview.payout && (
                        <Toggle
                            value={chartDirection}
                            options={[
                                ['payin', 'Pay-in'],
                                ['payout', 'Pay-out'],
                            ]}
                            onChange={setChartDirection}
                        />
                    )}
                    <Toggle
                        value={measure}
                        options={[
                            ['amount', 'Amount'],
                            ['count', 'Count'],
                        ]}
                        onChange={setMeasure}
                    />
                </div>
            )}
            {showCharts && (
                <div className="grid gap-3 xl:grid-cols-2">
                    <ChartPanel title="Successful Transactions">
                        <ApexChart
                            type="area"
                            name={`Successful (${measure})`}
                            color={COLORS.success}
                            categories={chart.points.map((p) => slot(p.at))}
                            values={chart.points.map((p) => pick(p, 'success'))}
                            xTitle="Time"
                            yTitle={isAmount ? 'Amount' : 'Count'}
                            format={format}
                        />
                    </ChartPanel>
                    <ChartPanel title="Failed Transactions">
                        <ApexChart
                            type="area"
                            name={`Failed (${measure})`}
                            color={COLORS.failed}
                            categories={chart.points.map((p) => slot(p.at))}
                            values={chart.points.map((p) => pick(p, 'failed'))}
                            xTitle="Time"
                            yTitle={isAmount ? 'Amount' : 'Count'}
                            format={format}
                        />
                    </ChartPanel>
                    <ChartPanel title={`Total ${noun} Requests`}>
                        <ApexChart
                            type="area"
                            name={`Total (${measure})`}
                            color={COLORS.total}
                            categories={chart.points.map((p) => slot(p.at))}
                            values={chart.points.map((p) => pick(p, 'total'))}
                            xTitle="Time"
                            yTitle={isAmount ? 'Amount' : 'Count'}
                            format={format}
                        />
                    </ChartPanel>
                    <ChartPanel title="Payment Method (successful)">
                        {chart.methods.length === 0 ? (
                            <div className="grid h-[300px] place-items-center text-[13px] text-tx3">
                                No successful {noun.toLowerCase()}s in this
                                period
                                {portal === 'admin'
                                    ? ' for this selection'
                                    : ''}
                                .
                            </div>
                        ) : (
                            <ApexChart
                                type="bar"
                                name={`Successful (${measure})`}
                                color={COLORS.total}
                                categories={chart.methods.map(
                                    (m) => METHODS[m.method] ?? m.method,
                                )}
                                values={chart.methods.map((m) => m[measure])}
                                yTitle={isAmount ? 'Amount' : 'Count'}
                                format={format}
                            />
                        )}
                    </ChartPanel>
                </div>
            )}
        </div>
    );
}

/** "₹13.3 L" style for chart labels; exact amounts in the cards. */
function compactRupees(paise: number): string {
    const rupees = paise / 100;

    if (rupees >= 1e7) return `₹${(rupees / 1e7).toFixed(2)} Cr`;
    if (rupees >= 1e5) return `₹${(rupees / 1e5).toFixed(2)} L`;
    if (rupees >= 1e3) return `₹${(rupees / 1e3).toFixed(1)} K`;

    return `₹${Math.round(rupees)}`;
}

function monthName(at: string): string {
    return [
        'Jan',
        'Feb',
        'Mar',
        'Apr',
        'May',
        'Jun',
        'Jul',
        'Aug',
        'Sep',
        'Oct',
        'Nov',
        'Dec',
    ][Number(at.slice(5, 7)) - 1];
}

function Toggle<T extends string>({
    value,
    options,
    onChange,
}: {
    value: T;
    options: [T, string][];
    onChange: (value: T) => void;
}) {
    return (
        <div className="flex rounded-lg border border-ln bg-sf p-[3px]">
            {options.map(([key, label]) => (
                <button
                    key={key}
                    type="button"
                    onClick={() => onChange(key)}
                    className={cn(
                        'h-7 rounded-md px-3 text-xs font-semibold',
                        value === key
                            ? 'bg-[#1c0b36] text-white dark:bg-white dark:text-[#1c0b36]'
                            : 'text-tx2 hover:text-tx',
                    )}
                >
                    {label}
                </button>
            ))}
        </div>
    );
}

/**
 * One direction: a heading and its four cards. Total counts by created
 * time, Successful / Failed by the time money moved, Pending is live.
 */
function DirectionSection({ overview }: { overview: Overview }) {
    const isPayin = overview.direction === 'payin';

    return (
        <section className="flex flex-col gap-2">
            <div className="mt-1 flex items-baseline gap-2">
                <h2 className="text-[15px] font-semibold">
                    {isPayin ? 'Pay-in' : 'Pay-out'}
                </h2>
                <span className="text-xs text-tx3">
                    {isPayin
                        ? 'Money in · deposits'
                        : 'Money out · withdrawals'}
                </span>
            </div>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <SummaryCard
                    title={`Total ${isPayin ? 'Pay-in' : 'Pay-out'} Requests`}
                    hint="Created in this period"
                    color={COLORS.total}
                    count={overview.summary.total_count}
                    amount={overview.summary.total_amount}
                />
                <SummaryCard
                    title="Successful"
                    hint={
                        isPayin
                            ? 'By approved time · counts in settlement'
                            : 'By paid time · counts in settlement'
                    }
                    color={COLORS.success}
                    count={overview.summary.success_count}
                    amount={overview.summary.success_amount}
                />
                <SummaryCard
                    title="Failed"
                    hint={
                        isPayin
                            ? 'By declined / expired time'
                            : 'By failed time'
                    }
                    color={COLORS.failed}
                    count={overview.summary.failed_count}
                    amount={overview.summary.failed_amount}
                />
                <SummaryCard
                    title="Pending Now"
                    hint={
                        isPayin
                            ? 'Waiting for branch approval · any date'
                            : 'Waiting to be paid · any date'
                    }
                    color={COLORS.pending}
                    count={overview.pending.count}
                    amount={overview.pending.amount}
                />
            </div>
        </section>
    );
}

/** A compact card with a coloured top edge: count and amount side by side. */
function SummaryCard({
    title,
    hint,
    color,
    count,
    amount,
}: {
    title: string;
    hint: string;
    color: string;
    count: number;
    amount: number;
}) {
    const money = formatPaise(amount);

    return (
        <Panel className="overflow-hidden">
            <div className="h-1" style={{ background: color }} />
            <div className="flex flex-col gap-2 px-4 pt-2.5 pb-3">
                <div>
                    <div className="flex items-center gap-2 text-[13px] font-semibold">
                        <span
                            className="size-2 flex-none rounded-full"
                            style={{ background: color }}
                        />
                        {title}
                    </div>
                    <div
                        className="truncate pl-4 text-[11px] text-tx3"
                        title={hint}
                    >
                        {hint}
                    </div>
                </div>
                <div className="grid grid-cols-[minmax(0,2fr)_minmax(0,5fr)] gap-3 pl-4">
                    <div className="min-w-0">
                        <div className="text-[11px] text-tx3">Count</div>
                        <div className="truncate text-[19px] leading-tight font-bold tracking-[-.02em]">
                            {count.toLocaleString('en-IN')}
                        </div>
                    </div>
                    <div className="min-w-0">
                        <div className="text-[11px] text-tx3">Amount</div>
                        <div
                            className="truncate text-[19px] leading-tight font-bold tracking-[-.02em]"
                            style={{ color }}
                            title={money}
                        >
                            {money}
                        </div>
                    </div>
                </div>
            </div>
        </Panel>
    );
}

function ChartPanel({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <Panel className="px-3 pt-3 pb-1">
            <div className="px-1 text-[13px] font-semibold">{title}</div>
            <ChartBoundary>
                <Suspense
                    fallback={
                        <div className="grid h-[300px] place-items-center text-xs text-tx3">
                            Loading chart…
                        </div>
                    }
                >
                    {children}
                </Suspense>
            </ChartBoundary>
        </Panel>
    );
}

/**
 * If a chart can't load (e.g. its script failed to download), show a note in
 * its panel instead of taking the whole dashboard down.
 */
class ChartBoundary extends Component<
    { children: ReactNode },
    { failed: boolean }
> {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    render() {
        return this.state.failed ? (
            <div className="grid h-[300px] place-items-center text-[13px] text-tx3">
                This chart couldn't load. Refresh the page to try again.
            </div>
        ) : (
            this.props.children
        );
    }
}

/** Pick some partners or branches: "103 HP +3" chip, checklist with search. */
