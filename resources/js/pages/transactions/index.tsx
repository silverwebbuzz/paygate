import { Head, Link, router, usePage } from '@inertiajs/react';
import { RefreshCw, Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { PgButton } from '@/components/pg/button';
import {
    ChargebackCell,
    RaiseChargebackDialog,
} from '@/components/pg/chargeback';
import { DataTable, Panel } from '@/components/pg/data-table';
import { ReturnCell, ReturnDialog } from '@/components/pg/payout-return';
import type { ReturnAction } from '@/components/pg/payout-return';
import type { Column } from '@/components/pg/data-table';
import { DownloadMenu } from '@/components/pg/download-menu';
import { EmptyState } from '@/components/pg/empty-state';
import { ViewTabs } from '@/components/pg/filter-bar';
import { FigureGrid, FigureTile } from '@/components/pg/kpi-card';
import type { FigureColor } from '@/components/pg/kpi-card';
import { LiveIndicator, PageHeader } from '@/components/pg/page-header';
import { PaymentHubHeader } from '@/components/pg/payment-hub';
import {
    OlderOpenBanner,
    PeriodFilter,
    periodQuery,
} from '@/components/pg/period-filter';
import type {
    OlderOpen,
    PeriodQuery,
    PeriodValue,
} from '@/components/pg/period-filter';
import { Segmented } from '@/components/pg/segmented';
import { StatusBadge } from '@/components/pg/status-badge';
import {
    METHOD_LABELS,
    TransactionDrawer,
} from '@/components/pg/transaction-drawer';
import type { TxnDetail, TxnRow } from '@/components/pg/transaction-drawer';
import { TxnFilters } from '@/components/pg/txn-filters';
import {
    ReversalDateFilter,
    reversalDatesQuery,
} from '@/components/pg/reversal-date-filter';
import type {
    ReversalDatesQuery,
    ReversalDatesValue,
} from '@/components/pg/reversal-date-filter';
import type { TxnFilterValues } from '@/components/pg/txn-filters';
import { useAutoRefresh } from '@/hooks/use-auto-refresh';
import { formatDateTime } from '@/lib/dates';
import { formatPaise } from '@/lib/money';
import type { HubProps } from '@/lib/payment-hub';
import admin from '@/routes/admin';
import branch from '@/routes/branch';
import { show as fileUrl } from '@/routes/files';
import partner from '@/routes/partner';
import type { UserType } from '@/types';
import { clearDetailParam } from '@/lib/detail-param';

type Group =
    | 'open'
    | 'pending'
    | 'hold'
    | 'success'
    | 'rejected'
    | 'closed'
    | 'chargeback'
    | 'return';

type Props = {
    portal: UserType;
    direction: 'payin' | 'payout';
    transactions: {
        data: TxnRow[];
        total: number;
        from: number | null;
        to: number | null;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: TxnFilterValues & { status: Group | null; search: string };
    /** Null on the Chargebacks / Payout returns pages (every open case). */
    period: PeriodValue | null;
    /** The Chargebacks / Payout returns pages: which date and the period (All by default). */
    dates?: ReversalDatesValue | null;
    /** Open ones created before the period (shown in a banner). */
    older?: OlderOpen;
    partners: { id: string; code: string; name: string }[];
    branch_options: { id: string; code: string; name: string }[];
    summary: Partial<
        Record<
            Group,
            {
                count: number;
                amount: number;
                pending?: number;
                /** Chargeback / return: those approved (the box). */
                approved?: number;
            }
        >
    >;
    selected: string | null;
    detail?: TxnDetail | null;
    /** The Chargebacks / Payout returns page: this list fixed on that tab. */
    page?: 'chargeback' | 'return' | null;
    /** Those pages (Admin, branch): the cases by status, for the boxes. */
    cases?: Record<
        'requested' | 'approved' | 'rejected',
        { count: number; amount: number }
    > | null;
    /** All deposits / All withdrawals: a tab of Payments › Deposit / Withdrawal. */
    hub?: HubProps | null;
};

const LIST_ROUTE = {
    payin: {
        admin: admin.transactions.index,
        partner: partner.payins.index,
        branch: branch.payins.index,
    },
    payout: {
        admin: admin.transactions.payouts,
        partner: partner.payouts.index,
        branch: branch.payouts.history,
    },
};

/** Download (Excel / CSV) of the list as filtered on the screen. */
const EXPORT_ROUTE = {
    payin: {
        admin: admin.transactions.export,
        partner: partner.payins.export,
        branch: branch.payins.export,
    },
    payout: {
        admin: admin.transactions.exportPayouts,
        partner: partner.payouts.export,
        branch: branch.payouts.export,
    },
};

/**
 * Chargebacks and Payout returns have their own pages (Section rollout
 * items). Admin's chargebacks are on Admin › Chargebacks, so its pay-in list
 * keeps the tab.
 */
const PAGE_ROUTE: Record<
    'chargeback' | 'return',
    Partial<Record<UserType, typeof admin.payoutReturns.index>>
> = {
    chargeback: {
        partner: partner.chargebacks.index,
        branch: branch.chargebacks.index,
    },
    return: {
        admin: admin.payoutReturns.index,
        partner: partner.payoutReturns.index,
        branch: branch.payoutReturns.index,
    },
};

const CHARGEBACK_TITLES: Partial<Record<UserType, [string, string]>> = {
    partner: [
        'Chargebacks',
        'Deposits your customers’ banks took back after success. The amount is debited from your balance on the day it was approved; fees stay charged.',
    ],
    branch: [
        'Chargebacks',
        'Chargebacks your branch raised on approved deposits and what Admin decided.',
    ],
};

const RETURNS_TITLES: Record<UserType, [string, string]> = {
    admin: [
        'Payout returns',
        'Paid payouts that came back (all or part). Partners raise “Not received”; the branch, or another admin, confirms what came back.',
    ],
    partner: [
        'Payout returns',
        'Payouts your customers said they didn’t receive. A confirmed amount is credited back to your balance that day; fees stay charged.',
    ],
    branch: [
        'Payout returns',
        'Partners say these payouts weren’t received. Check your bank: confirm what came back (amount, UTR, proof) or reject with a note.',
    ],
};

const TITLES: Record<'payin' | 'payout', Record<UserType, [string, string]>> = {
    payin: {
        admin: [
            'Transactions',
            'Every pay-in across partners and branches. Search by our id, order id, UTR or customer.',
        ],
        partner: [
            'Pay-in',
            'Your customers’ deposits. Credit a customer only when the status is Success.',
        ],
        branch: [
            'Pay-in history',
            'Deposits paid into your accounts, newest first.',
        ],
    },
    payout: {
        admin: ['Transactions', 'Every payout across partners and branches.'],
        partner: ['Pay-out', 'Withdrawals to your customers.'],
        branch: [
            'Pay-out history',
            'Withdrawals your branch paid or couldn’t pay.',
        ],
    },
};

const TABS: Record<'payin' | 'payout', [Group | 'all', string][]> = {
    payin: [
        ['all', 'All'],
        ['pending', 'Pending'],
        ['hold', 'On hold'],
        ['success', 'Success'],
        ['rejected', 'Declined'],
        ['open', 'Not paid yet'],
        ['closed', 'Expired'],
        ['chargeback', 'Chargeback'],
    ],
    payout: [
        ['all', 'All'],
        ['pending', 'Waiting for branch'],
        ['hold', 'Being paid'],
        ['success', 'Paid'],
        ['rejected', 'Failed'],
        ['return', 'Returns'],
    ],
};

const KPIS: Record<'payin' | 'payout', [Group, string, FigureColor][]> = {
    payin: [
        ['success', 'Success', 'green'],
        ['pending', 'Pending', 'orange'],
        ['hold', 'On hold', 'orange'],
        ['rejected', 'Declined', 'red'],
        ['chargeback', 'Chargeback', 'blue'],
    ],
    payout: [
        ['success', 'Paid', 'green'],
        ['pending', 'Waiting for branch', 'orange'],
        ['hold', 'Being paid', 'orange'],
        ['rejected', 'Failed', 'red'],
        ['return', 'Returned', 'blue'],
    ],
};

export default function Transactions({
    portal,
    direction,
    transactions,
    filters,
    period,
    dates = null,
    older = null,
    partners,
    branch_options,
    summary,
    selected,
    detail,
    page = null,
    cases = null,
    hub = null,
}: Props) {
    const { auth } = usePage().props;
    const [search, setSearch] = useState(filters.search);
    const [openId, setOpenId] = useState<string | null>(selected);
    // Closing the panel also takes its id out of the address (a refresh
    // must not open it again).
    const closeDetail = () => {
        setOpenId(null);
        clearDetailParam('txn');
    };
    const [raising, setRaising] = useState<TxnRow | null>(null);
    const [returning, setReturning] = useState<ReturnAction | null>(null);
    const open = transactions.data.find((txn) => txn.id === openId) ?? null;
    const [title, description] =
        (page === 'return' && RETURNS_TITLES[portal]) ||
        (page === 'chargeback' && CHARGEBACK_TITLES[portal]) ||
        TITLES[direction][portal];
    // Chargebacks / returns show only while their section is open (Section rollout).
    const returnsOpen = direction === 'payout' && summary.return !== undefined;
    const chargebacksOpen =
        direction === 'payin' && summary.chargeback !== undefined;
    // Chargebacks / Payout returns pages: no deposit / payout boxes and no
    // status tabs; they counted every deposit / payout, not the cases
    // (client requests 2026-12-07 partner, 2026-12-14 Admin and branch).
    // Admin and branch get boxes of the cases instead.
    const reversalOnly = page !== null;
    const noun =
        page === 'chargeback'
            ? ['chargebacks', 'Chargebacks']
            : page === 'return'
              ? ['returns', 'Returns']
              : direction === 'payin'
                ? ['pay-ins', 'Pay-ins']
                : ['payouts', 'Payouts'];

    const visit = (
        next: Partial<Props['filters'] & PeriodQuery> & ReversalDatesQuery,
    ) => {
        const kept = period && !('range' in next) ? periodQuery(period) : {};
        // A new date filter replaces the old one whole (e.g. custom → All).
        const keptDates =
            dates && !('date_by' in next) ? reversalDatesQuery(dates) : {};
        const merged = { ...filters, ...kept, ...keptDates, search, ...next };
        const target =
            merged.status === 'chargeback' || merged.status === 'return'
                ? (PAGE_ROUTE[merged.status][portal] ?? null)
                : null;
        const query = Object.fromEntries(
            Object.entries({
                ...merged,
                status: target ? null : merged.status,
            }).filter(([, v]) =>
                Array.isArray(v) ? v.length > 0 : v && v !== 'all',
            ),
        );

        router.get(
            (target ?? LIST_ROUTE[direction][portal])({ query }).url,
            {},
            {
                preserveState: (target !== null) === (page !== null),
                replace: true,
            },
        );
    };

    // Every page of the list as filtered now (tab, period, search, partner,
    // branch). For roles that may export.
    const exportHref = (format: 'xlsx' | 'csv') =>
        EXPORT_ROUTE[direction][portal]({
            query: {
                ...(period ? periodQuery(period) : {}),
                ...(filters.status ? { status: filters.status } : {}),
                ...(filters.search ? { search: filters.search } : {}),
                partners: filters.partners,
                branches: filters.branches,
                format,
            },
        }).url;
    const canExport =
        page === null && auth.permissions.includes('reports.export');

    useEffect(() => {
        if (search === filters.search) return;
        const timer = setTimeout(() => visit({ search }), 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    // First page: new transactions appear without reloading. Also the
    // Chargebacks and Payout returns pages (client request 2026-12-28).
    const live = !transactions.prev_page_url;
    useAutoRefresh(
        hub
            ? ['transactions', 'summary', 'hub']
            : ['transactions', 'summary', 'cases'],
        { paused: !live },
    );

    useEffect(() => {
        if (selected && !detail) router.reload({ only: ['detail'] });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const openTxn = (id: string) => {
        setOpenId(id);
        router.reload({ only: ['detail', 'selected'], data: { txn: id } });
    };

    // A deposit with a chargeback (a payout with a return) is also counted
    // under Success. Expired deposits are only in their own tab, not in All
    // (client request 2026-11-19).
    const total = (
        Object.entries(summary) as [Group, { count: number }][]
    ).reduce(
        (sum, [group, figures]) =>
            group === 'chargeback' || group === 'return' || group === 'closed'
                ? sum
                : sum + figures.count,
        0,
    );

    const figure = (group: Group) =>
        summary[group] ?? { count: 0, amount: 0, approved: undefined };

    const columns: Column<TxnRow>[] = [
        {
            key: 'txn',
            header: 'Transaction',
            cell: (t) => (
                <div>
                    <div className="font-mono text-xs font-medium">
                        {t.reference}
                    </div>
                    <div className="text-xs text-tx3">{t.order_id}</div>
                </div>
            ),
        },
        ...(portal !== 'partner'
            ? [
                  {
                      key: 'partner',
                      header: 'Partner',
                      cell: (t: TxnRow) =>
                          t.partner && <span>{t.partner.name}</span>,
                  },
              ]
            : []),
        // Admin sees every branch; branches see only their own, partners none.
        ...(portal === 'admin'
            ? [
                  {
                      key: 'branch',
                      header: 'Branch',
                      cell: (t: TxnRow) =>
                          t.branch ? <div>{t.branch.name}</div> : '—',
                  },
              ]
            : []),
        {
            key: 'customer',
            header: 'Customer',
            cell: (t) => (
                <div>
                    <div>{t.customer?.name ?? t.customer?.id ?? '—'}</div>
                    <div className="text-xs text-tx3">
                        {t.customer?.mobile ?? t.customer?.id}
                    </div>
                </div>
            ),
        },
        {
            key: 'amount',
            header: 'Amount',
            align: 'right',
            cell: (t) => (
                <div>
                    <div className="font-medium">{formatPaise(t.amount)}</div>
                    {t.order_amount !== null && (
                        <div className="text-[11px] text-wn">
                            of {formatPaise(t.order_amount)} ordered
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'method',
            header: 'Method',
            cell: (t) => (
                <div>
                    <div>{t.method ? METHOD_LABELS[t.method] : '—'}</div>
                    {t.account && (
                        <div className="text-xs text-tx3">
                            {t.account.bank ?? t.account.upi}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'utr',
            header: 'UTR',
            cell: (t) => (
                <span className="font-mono text-xs">
                    {t.bank_utr ?? t.customer_utr ?? '—'}
                </span>
            ),
        },
        ...(portal !== 'partner' && direction === 'payin'
            ? [
                  {
                      key: 'proof',
                      header: 'Proof',
                      cell: (t: TxnRow) =>
                          t.proof_file_id ? (
                              <a
                                  href={fileUrl(t.proof_file_id).url}
                                  target="_blank"
                                  rel="noreferrer"
                                  onClick={(event) => event.stopPropagation()}
                                  className="text-xs font-medium text-ac hover:underline"
                              >
                                  View
                              </a>
                          ) : (
                              '—'
                          ),
                  },
              ]
            : []),
        {
            key: 'status',
            header: 'Status',
            cell: (t) => <StatusBadge status={t.status} />,
        },
        ...(chargebacksOpen
            ? [
                  {
                      key: 'chargeback',
                      header: 'Chargeback',
                      cell: (t: TxnRow) => (
                          <ChargebackCell txn={t} onRaise={setRaising} />
                      ),
                  },
              ]
            : returnsOpen
              ? [
                    {
                        key: 'return',
                        header: 'Return',
                        cell: (t: TxnRow) => (
                            <ReturnCell txn={t} onAction={setReturning} />
                        ),
                    },
                ]
              : []),
        {
            key: 'created',
            header: 'Created ↓',
            cell: (t) => (
                <span className="text-xs whitespace-nowrap">
                    {formatDateTime(t.created_at)}
                </span>
            ),
        },
        {
            key: 'decided',
            header: portal === 'partner' ? 'Decided' : 'Decided · By',
            cell: (t) => (
                <div className="text-xs">
                    <div className="whitespace-nowrap text-tx3">
                        {formatDateTime(t.decided_at)}
                    </div>
                    {t.decided_by && <div>{t.decided_by}</div>}
                </div>
            ),
        },
    ];

    return (
        <>
            {hub ? (
                <PaymentHubHeader
                    hub={hub}
                    view="all"
                    live={live}
                    description={description}
                    eyebrow={
                        live && (
                            <LiveIndicator>
                                Live · refreshes every 5 s
                            </LiveIndicator>
                        )
                    }
                    actions={
                        <>
                            {canExport && (
                                <DownloadMenu
                                    total={transactions.total}
                                    href={exportHref}
                                />
                            )}
                            <PgButton onClick={() => router.reload()}>
                                <RefreshCw className="size-3.5" /> Refresh
                            </PgButton>
                        </>
                    }
                />
            ) : (
                <>
                    <Head title={title} />
                    <PageHeader
                        title={title}
                        description={description}
                        eyebrow={
                            live && (
                                <LiveIndicator>
                                    Live · refreshes every 5 s
                                </LiveIndicator>
                            )
                        }
                        actions={
                            <>
                                {portal === 'admin' && (
                                    <Segmented
                                        options={[
                                            {
                                                value: 'payin',
                                                label: 'Pay-ins',
                                            },
                                            {
                                                value: 'payout',
                                                label: 'Payouts',
                                            },
                                        ]}
                                        value={direction}
                                        onChange={(value) =>
                                            router.get(
                                                LIST_ROUTE[value].admin().url,
                                            )
                                        }
                                    />
                                )}
                                <PgButton onClick={() => router.reload()}>
                                    <RefreshCw className="size-3.5" /> Refresh
                                </PgButton>
                            </>
                        }
                    />
                </>
            )}

            {page && cases && (
                <FigureGrid>
                    {(
                        [
                            [
                                'approved',
                                page === 'return' ? 'Came back' : 'Approved',
                                'green',
                            ],
                            ['requested', 'Waiting', 'orange'],
                            ['rejected', 'Rejected', 'red'],
                        ] as const
                    ).map(([status, label, color]) => (
                        <FigureTile
                            key={status}
                            label={label}
                            color={color}
                            count={cases[status].count}
                            amount={cases[status].amount}
                        />
                    ))}
                </FigureGrid>
            )}

            {!reversalOnly && (
                <FigureGrid>
                    {KPIS[direction]
                        .filter(
                            ([group]) =>
                                (group !== 'return' || returnsOpen) &&
                                (group !== 'chargeback' || chargebacksOpen),
                        )
                        .map(([group, label, color]) => (
                            <FigureTile
                                key={group}
                                label={label}
                                color={color}
                                count={
                                    figure(group).approved ??
                                    figure(group).count
                                }
                                amount={figure(group).amount}
                            />
                        ))}
                </FigureGrid>
            )}

            <Panel className="overflow-hidden">
                <ViewTabs
                    views={TABS[direction]
                        .filter(
                            ([key]) =>
                                (!reversalOnly || key === page) &&
                                (key !== 'return' || returnsOpen) &&
                                (key !== 'chargeback' || chargebacksOpen),
                        )
                        .map(([key, label]) => ({
                            key,
                            label,
                            count: key === 'all' ? total : figure(key).count,
                        }))}
                    active={filters.status ?? 'all'}
                    onChange={(key) =>
                        visit({ status: key === 'all' ? null : (key as Group) })
                    }
                />
                {period && (
                    <div className="border-b border-ln2 px-3 py-2.5">
                        <PeriodFilter period={period} onChange={visit} />
                        <p className="mt-1.5 text-[11.5px] text-tx3">
                            The period applies to finished ones (paid, approved,
                            failed, declined) by the time they finished, and to
                            waiting ones by creation time.
                        </p>
                        <div className="mt-2 empty:hidden">
                            <OlderOpenBanner
                                older={older}
                                noun={
                                    direction === 'payin'
                                        ? ['open deposit', 'open deposits']
                                        : ['open payout', 'open payouts']
                                }
                                onShow={visit}
                            />
                        </div>
                    </div>
                )}
                {dates && page && (
                    <div className="border-b border-ln2 px-3 py-2.5">
                        <ReversalDateFilter
                            kind={page}
                            value={dates}
                            onChange={visit}
                        />
                    </div>
                )}
                <div className="flex flex-wrap items-center gap-2 border-b border-ln2 px-3 py-2.5">
                    <label className="flex h-[30px] w-[320px] items-center gap-2 rounded-[7px] border border-ln px-2.5 text-tx3 focus-within:border-ac">
                        <Search className="size-3.5" />
                        <input
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Transaction id, order id, UTR, customer id or mobile"
                            className="w-full bg-transparent text-[12.5px] text-tx outline-none placeholder:text-tx3"
                        />
                    </label>
                    <TxnFilters
                        value={filters}
                        partners={partners}
                        branches={branch_options}
                        onChange={visit}
                    />
                    <div className="flex-1" />
                    <span className="text-xs text-tx3">
                        {transactions.total === 0
                            ? 'No results'
                            : `Showing ${transactions.from}–${transactions.to} of ${transactions.total}`}{' '}
                        · newest first
                        {direction === 'payin' &&
                            !filters.status &&
                            !filters.search &&
                            figure('closed').count > 0 &&
                            ` · ${figure('closed').count} expired in the Expired tab`}
                    </span>
                </div>
                <DataTable
                    columns={columns}
                    rows={transactions.data}
                    rowKey={(t) => t.id}
                    onView={(t) => openTxn(t.id)}
                    empty={
                        <EmptyState
                            title={`No ${noun[0]} found`}
                            description={
                                filters.search ||
                                filters.status ||
                                filters.partners.length > 0 ||
                                filters.branches.length > 0 ||
                                period ||
                                dates?.period
                                    ? 'Try another search, filter, period or tab.'
                                    : `${noun[1]} appear here as soon as they are created.`
                            }
                        />
                    }
                />
                {(transactions.prev_page_url || transactions.next_page_url) && (
                    <div className="flex justify-end gap-2 px-3 py-2.5 text-xs">
                        {transactions.prev_page_url && (
                            <Link
                                href={transactions.prev_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                ‹ Newer
                            </Link>
                        )}
                        {transactions.next_page_url && (
                            <Link
                                href={transactions.next_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                Older ›
                            </Link>
                        )}
                    </div>
                )}
            </Panel>

            {raising && (
                <RaiseChargebackDialog
                    txn={raising}
                    portal={portal}
                    onClose={() => setRaising(null)}
                />
            )}

            {returning && (
                <ReturnDialog
                    action={returning}
                    portal={portal}
                    onClose={() => setReturning(null)}
                />
            )}

            {open && (
                <TransactionDrawer
                    txn={open}
                    detail={detail && detail.id === open.id ? detail : null}
                    portal={portal}
                    onClose={() => closeDetail()}
                />
            )}
        </>
    );
}
