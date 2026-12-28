import { Link, router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { DataTable, Panel } from '@/components/pg/data-table';
import type { Column } from '@/components/pg/data-table';
import { EmptyState } from '@/components/pg/empty-state';
import { ViewTabs } from '@/components/pg/filter-bar';
import { FigureGrid, FigureTile } from '@/components/pg/kpi-card';
import { LiveIndicator } from '@/components/pg/page-header';
import { PaymentHubHeader } from '@/components/pg/payment-hub';
import { PeriodFilter, periodQuery } from '@/components/pg/period-filter';
import type { PeriodValue } from '@/components/pg/period-filter';
import { TransactionDrawer } from '@/components/pg/transaction-drawer';
import type { TxnDetail, TxnRow } from '@/components/pg/transaction-drawer';
import { TxnFilters } from '@/components/pg/txn-filters';
import type { TxnFilterValues } from '@/components/pg/txn-filters';
import { useAutoRefresh } from '@/hooks/use-auto-refresh';
import { formatDate, formatDateTime, formatRelative } from '@/lib/dates';
import { formatPaise } from '@/lib/money';
import type { HubProps } from '@/lib/payment-hub';
import adminCases from '@/routes/admin/cases';
import adminReconciliation from '@/routes/admin/reconciliation';
import branchCases from '@/routes/branch/cases';
import branchReconciliation from '@/routes/branch/reconciliation';
import type { UserType } from '@/types';
import { clearDetailParam } from '@/lib/detail-param';

type Figure = { count: number; amount: number };

type Props = {
    portal: UserType;
    hub: HubProps;
    direction: 'payin' | 'payout';
    tab: 'missing' | 'matched';
    items: {
        data: TxnRow[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: TxnFilterValues & { search: string };
    /** By approval (pay-ins) or payment (payouts) time. */
    period: PeriodValue;
    summary: Record<'all' | 'matched' | 'missing', Figure>;
    open_cases: number;
    partners: { id: string; code: string; name: string }[];
    branch_options: { id: string; code: string; name: string }[];
    selected: string | null;
    detail?: TxnDetail | null;
};

/**
 * UTR Reconciliation: approved deposits and paid payouts, and whether a bank
 * statement line confirms each one.
 */
export default function Reconciliation(props: Props) {
    const { portal, direction, tab, items, filters, summary } = props;
    const routes =
        portal === 'admin' ? adminReconciliation : branchReconciliation;
    const cases = portal === 'admin' ? adminCases : branchCases;
    const [search, setSearch] = useState(filters.search);
    const [openId, setOpenId] = useState<string | null>(props.selected);
    // Closing the panel also takes its id out of the address (a refresh
    // must not open it again).
    const closeDetail = () => {
        setOpenId(null);
        clearDetailParam('txn');
    };
    const open = items.data.find((txn) => txn.id === openId) ?? null;

    const visit = (
        next: Record<string, string | string[] | null | undefined>,
    ) =>
        router.get(
            routes.index({
                query: Object.fromEntries(
                    Object.entries({
                        direction,
                        tab,
                        ...filters,
                        ...('range' in next ? {} : periodQuery(props.period)),
                        search,
                        ...next,
                    }).filter(([, value]) =>
                        Array.isArray(value) ? value.length > 0 : value,
                    ),
                ),
            }).url,
            {},
            { preserveState: true, replace: true },
        );

    useEffect(() => {
        if (search === filters.search) return;
        const timer = setTimeout(() => visit({ search }), 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    useAutoRefresh(['items', 'summary', 'open_cases', 'hub']);

    const openTxn = (id: string) => {
        setOpenId(id);
        router.reload({ only: ['detail', 'selected'], data: { txn: id } });
    };

    const columns: Column<TxnRow>[] = [
        {
            key: 'txn',
            header: 'Transaction',
            cell: (t) => (
                <div>
                    <div className="font-mono text-xs font-medium">
                        {t.reference}
                    </div>
                    <div className="text-xs text-tx3">
                        {t.partner?.name ?? t.order_id}
                    </div>
                </div>
            ),
        },
        ...(portal === 'admin'
            ? [
                  {
                      key: 'branch',
                      header: 'Branch',
                      cell: (t: TxnRow) =>
                          t.branch && (
                              <span className="rounded-md bg-sf2 px-2 py-0.5 text-xs">
                                  {t.branch.name}
                              </span>
                          ),
                  },
              ]
            : []),
        {
            key: 'account',
            header: direction === 'payin' ? 'Paid into' : 'Paid to',
            cell: (t) => (
                <span className="text-xs">
                    {t.account
                        ? `${t.account.label}${t.account.number ? ` · ${t.account.number}` : ''}`
                        : (t.beneficiary?.masked ?? '—')}
                </span>
            ),
        },
        {
            key: 'amount',
            header: 'Amount',
            align: 'right',
            cell: (t) => <b>{formatPaise(t.amount)}</b>,
        },
        {
            key: 'utr',
            header: 'Bank UTR',
            cell: (t) => (
                <span className="font-mono text-xs">{t.bank_utr ?? '—'}</span>
            ),
        },
        {
            key: 'decided',
            header: direction === 'payin' ? 'Approved' : 'Paid',
            cell: (t) => (
                <div className="text-xs whitespace-nowrap">
                    <div>{formatDateTime(t.decided_at)}</div>
                    {tab === 'missing' && (
                        <div className="text-tx3">
                            {formatRelative(t.decided_at)}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'line',
            header: 'Bank statement',
            cell: (t) =>
                t.bank_line ? (
                    <div className="text-xs">
                        <span className="font-medium text-ok">✓ Matched</span>{' '}
                        <span className="text-tx3">
                            {formatDate(t.bank_line.value_date)}
                        </span>
                    </div>
                ) : (
                    <span className="text-xs text-hd">
                        Not in a statement yet
                    </span>
                ),
        },
    ];

    return (
        <>
            <PaymentHubHeader
                hub={props.hub}
                view="utr"
                live
                eyebrow={
                    <LiveIndicator>Live · refreshes every 5 s</LiveIndicator>
                }
                description={
                    direction === 'payin'
                        ? 'Approved deposits and the bank statement line that confirms each one. A deposit with no line either isn’t in an entered statement yet, or its approval needs a second look.'
                        : 'Paid payouts and the debit on the branch’s bank statement that confirms each one.'
                }
                actions={
                    <Link
                        href={cases.index().url}
                        className="inline-flex h-8 items-center rounded-[7px] border border-ln bg-sf px-3 text-[13px] font-medium"
                    >
                        Unsettled UTR · {props.open_cases}
                    </Link>
                }
            />

            <FigureGrid>
                <FigureTile
                    label={direction === 'payin' ? 'Approved' : 'Paid'}
                    color="blue"
                    count={summary.all.count}
                    amount={summary.all.amount}
                />
                <FigureTile
                    label="Confirmed by the bank"
                    color="green"
                    count={summary.matched.count}
                    amount={summary.matched.amount}
                />
                <FigureTile
                    label="Not in a statement yet"
                    color="orange"
                    count={summary.missing.count}
                    amount={summary.missing.amount}
                />
                <FigureTile
                    label="Open unsettled cases"
                    color="orange"
                    count={props.open_cases}
                />
            </FigureGrid>

            <Panel className="overflow-hidden">
                <ViewTabs
                    views={[
                        {
                            key: 'missing',
                            label: 'Not in a statement',
                            count: summary.missing.count,
                        },
                        {
                            key: 'matched',
                            label: 'Confirmed by the bank',
                            count: summary.matched.count,
                        },
                    ]}
                    active={tab}
                    onChange={(key) => visit({ tab: key })}
                />
                <PeriodFilter
                    period={props.period}
                    onChange={visit}
                    className="border-b border-ln2 px-3 py-2.5"
                />
                <div className="flex flex-wrap items-center gap-2 border-b border-ln2 px-3 py-2.5">
                    <label className="flex h-[30px] w-[280px] items-center gap-2 rounded-[7px] border border-ln px-2.5 text-tx3 focus-within:border-ac">
                        <Search className="size-3.5" />
                        <input
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Transaction id, order id or UTR"
                            className="w-full bg-transparent text-[12.5px] text-tx outline-none placeholder:text-tx3"
                        />
                    </label>
                    <TxnFilters
                        value={filters}
                        partners={props.partners}
                        branches={props.branch_options}
                        onChange={visit}
                    />
                    <div className="flex-1" />
                    <span className="text-xs text-tx3">
                        {items.total} · newest first
                    </span>
                </div>
                <DataTable
                    columns={columns}
                    rows={items.data}
                    rowKey={(t) => t.id}
                    onView={(t) => openTxn(t.id)}
                    empty={
                        <EmptyState
                            title={
                                tab === 'missing'
                                    ? 'Everything is confirmed'
                                    : 'Nothing confirmed yet'
                            }
                            description={
                                tab === 'missing'
                                    ? 'Every approval in this period has its bank statement line.'
                                    : 'Enter or import the bank statements of this period.'
                            }
                        />
                    }
                />
                {(items.prev_page_url || items.next_page_url) && (
                    <div className="flex justify-end gap-2 px-3 py-2.5 text-xs">
                        {items.prev_page_url && (
                            <Link
                                href={items.prev_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                ‹ Previous
                            </Link>
                        )}
                        {items.next_page_url && (
                            <Link
                                href={items.next_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                Next ›
                            </Link>
                        )}
                    </div>
                )}
            </Panel>

            {open && (
                <TransactionDrawer
                    txn={open}
                    detail={
                        props.detail && props.detail.id === open.id
                            ? props.detail
                            : null
                    }
                    portal={portal}
                    onClose={() => closeDetail()}
                />
            )}
        </>
    );
}
