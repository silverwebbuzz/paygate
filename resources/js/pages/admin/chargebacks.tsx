import { Head, Link, router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { PgButton } from '@/components/pg/button';
import { ChargebackBadge, ProofLinks } from '@/components/pg/chargeback';
import { ConfirmDialog } from '@/components/pg/confirm-dialog';
import { DataTable, Panel } from '@/components/pg/data-table';
import type { Column } from '@/components/pg/data-table';
import { EmptyState } from '@/components/pg/empty-state';
import { ViewTabs } from '@/components/pg/filter-bar';
import { FigureGrid, FigureTile } from '@/components/pg/kpi-card';
import { LiveIndicator, PageHeader } from '@/components/pg/page-header';
import {
    ReversalDateFilter,
    reversalDatesQuery,
} from '@/components/pg/reversal-date-filter';
import type {
    ReversalDatesQuery,
    ReversalDatesValue,
} from '@/components/pg/reversal-date-filter';
import { StatusBadge } from '@/components/pg/status-badge';
import { METHOD_LABELS } from '@/components/pg/transaction-drawer';
import { TxnFilters } from '@/components/pg/txn-filters';
import type { TxnFilterValues } from '@/components/pg/txn-filters';
import { useAutoRefresh } from '@/hooks/use-auto-refresh';
import { formatDateTime } from '@/lib/dates';
import { formatPaise } from '@/lib/money';
import adminChargebacks from '@/routes/admin/chargebacks';
import admin from '@/routes/admin';

type Tab = 'requested' | 'approved' | 'rejected';

type Row = {
    id: string;
    reference: string;
    status: Tab;
    amount: number;
    utr: string | null;
    debited_at: string | null;
    utr_also_on: string[];
    reason: string | null;
    proof: { id: string; name: string | null; mime: string } | null;
    requested_by: string;
    requested_at: string | null;
    decided_by: string | null;
    decided_at: string | null;
    decision_note: string | null;
    partner: { code: string; name: string };
    branch: { code: string; name: string };
    transaction: {
        id: string;
        reference: string;
        order_id: string;
        status: string;
        amount: number;
        method: string | null;
        bank_utr: string | null;
        customer: {
            id: string;
            name: string | null;
            mobile: string | null;
        } | null;
        created_at: string | null;
        succeeded_at: string | null;
    };
    can_decide: boolean;
};

type Org = { id: string; code: string; name: string };

type Props = {
    tab: Tab;
    search: string;
    filters: TxnFilterValues;
    dates: ReversalDatesValue;
    partners: Org[];
    branch_options: Org[];
    items: {
        data: Row[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    totals: Record<Tab, { count: number; amount: number }>;
};

/**
 * Chargebacks (decided 2026-10-21): branches raise them on approved
 * deposits with the bank's notice; Admin approves (booked today: partner
 * −amount, branch +amount) or rejects. The deposit stays Success.
 */
export default function Chargebacks({
    tab,
    search,
    filters,
    dates,
    partners,
    branch_options,
    items,
    totals,
}: Props) {
    const [query, setQuery] = useState(search);
    const [deciding, setDeciding] = useState<{
        row: Row;
        approve: boolean;
    } | null>(null);

    const visit = (
        next: { tab?: Tab; search?: string } & Partial<TxnFilterValues> &
            ReversalDatesQuery,
    ) =>
        router.get(
            adminChargebacks.index({
                query: Object.fromEntries(
                    Object.entries({
                        tab,
                        search: query,
                        ...filters,
                        // A new date filter replaces the old one whole (e.g. custom → All).
                        ...('date_by' in next ? {} : reversalDatesQuery(dates)),
                        ...next,
                    }).filter(([, v]) =>
                        Array.isArray(v) ? v.length > 0 : v && v !== 'all',
                    ),
                ),
            }).url,
            {},
            { preserveState: true, replace: true },
        );

    useEffect(() => {
        if (query === search) return;
        const timer = setTimeout(() => visit({ search: query }), 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query]);

    useAutoRefresh(['items', 'totals'], { paused: deciding !== null });

    const columns: Column<Row>[] = [
        {
            key: 'reference',
            header: 'Chargeback',
            cell: (row) => (
                <div className="text-xs">
                    <div className="font-mono font-medium">{row.reference}</div>
                    <div className="mt-1">
                        <ChargebackBadge status={row.status} />
                    </div>
                </div>
            ),
        },
        {
            key: 'parties',
            header: 'Partner · Branch',
            cell: (row) => (
                <div className="text-xs">
                    <div>
                        <span className="text-tx3">Partner </span>
                        {row.partner.name}
                    </div>
                    <div>
                        <span className="text-tx3">Branch </span>
                        {row.branch.name}
                    </div>
                </div>
            ),
        },
        {
            key: 'customer',
            header: 'Customer',
            cell: (row) => (
                <div className="text-xs">
                    <div>
                        {row.transaction.customer?.name ??
                            row.transaction.customer?.id ??
                            '—'}
                    </div>
                    <div className="text-tx3">
                        {row.transaction.customer?.mobile}
                    </div>
                </div>
            ),
        },
        {
            key: 'deposit',
            header: 'Deposit',
            cell: (row) => (
                <div className="text-xs">
                    <Link
                        href={
                            admin.transactions.index({
                                query: { txn: row.transaction.id },
                            }).url
                        }
                        className="font-mono font-medium text-ac hover:underline"
                    >
                        {row.transaction.reference}
                    </Link>
                    <div className="text-tx3">
                        Order {row.transaction.order_id}
                    </div>
                    <div className="mt-0.5 flex items-center gap-1.5">
                        <b>{formatPaise(row.transaction.amount)}</b>
                        <StatusBadge status={row.transaction.status} />
                    </div>
                    <div className="text-tx3">
                        {row.transaction.method
                            ? METHOD_LABELS[row.transaction.method]
                            : '—'}{' '}
                        · approved{' '}
                        {formatDateTime(row.transaction.succeeded_at)}
                    </div>
                </div>
            ),
        },
        {
            key: 'utr',
            header: 'Bank debit · UTR',
            cell: (row) => (
                <div className="text-xs">
                    <div className="whitespace-nowrap">
                        <span className="text-tx3">Bank debit </span>
                        {row.debited_at ? formatDateTime(row.debited_at) : '—'}
                    </div>
                    {row.utr && (
                        <div>
                            <span className="text-tx3">Debit UTR </span>
                            <span className="font-mono">{row.utr}</span>
                        </div>
                    )}
                    <div>
                        <span className="text-tx3">Deposit </span>
                        <span className="font-mono">
                            {row.transaction.bank_utr ?? '—'}
                        </span>
                    </div>
                    {row.utr_also_on.length > 0 && (
                        <div className="text-wn">
                            Same debit UTR on {row.utr_also_on.join(', ')}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'amount',
            header: 'Chargeback',
            align: 'right',
            cell: (row) => (
                <div className="text-xs">
                    <div className="text-[13px] font-semibold">
                        {formatPaise(row.amount)}
                    </div>
                    {row.amount !== row.transaction.amount && (
                        <div className="text-wn">
                            of {formatPaise(row.transaction.amount)}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'proof',
            header: 'Bank’s notice',
            cell: (row) =>
                row.proof ? (
                    <ProofLinks fileId={row.proof.id} />
                ) : (
                    <span className="text-tx3">—</span>
                ),
        },
        {
            key: 'raised',
            header: 'Raised',
            cell: (row) => (
                <div className="max-w-[220px] text-xs">
                    <div className="whitespace-nowrap">
                        {formatDateTime(row.requested_at)}
                    </div>
                    <div className="text-tx3">{row.requested_by}</div>
                    {row.reason && <div className="mt-0.5">{row.reason}</div>}
                </div>
            ),
        },
        {
            key: 'decision',
            header: tab === 'requested' ? '' : 'Decided',
            cell: (row) =>
                row.status === 'requested' ? (
                    row.can_decide ? (
                        <div className="flex gap-1.5">
                            <PgButton
                                variant="danger"
                                className="h-7 px-2 text-xs"
                                onClick={() =>
                                    setDeciding({ row, approve: false })
                                }
                            >
                                Reject
                            </PgButton>
                            <PgButton
                                variant="primary"
                                className="h-7 px-2 text-xs"
                                onClick={() =>
                                    setDeciding({ row, approve: true })
                                }
                            >
                                Approve
                            </PgButton>
                        </div>
                    ) : (
                        <span className="text-xs text-tx3">
                            Another admin approves
                        </span>
                    )
                ) : (
                    <div className="max-w-[220px] text-xs">
                        <div className="whitespace-nowrap">
                            {formatDateTime(row.decided_at)}
                        </div>
                        <div className="text-tx3">{row.decided_by}</div>
                        {row.decision_note && (
                            <div className="mt-0.5">{row.decision_note}</div>
                        )}
                    </div>
                ),
        },
    ];

    return (
        <>
            <Head title="Chargebacks" />
            <PageHeader
                title="Chargebacks"
                eyebrow={
                    <LiveIndicator>Live · refreshes every 5 s</LiveIndicator>
                }
                description="A customer’s bank took back an approved deposit. Branches raise them with the bank’s notice; approving books it today: the partner is debited the amount and the branch owes that much less. The deposit stays Success, and fees already earned stay earned."
            />
            <FigureGrid>
                <FigureTile
                    label="Approved"
                    color="green"
                    count={totals.approved.count}
                    amount={totals.approved.amount}
                />
                <FigureTile
                    label="Awaiting approval"
                    color="orange"
                    count={totals.requested.count}
                    amount={totals.requested.amount}
                />
                <FigureTile
                    label="Rejected"
                    color="red"
                    count={totals.rejected.count}
                    amount={totals.rejected.amount}
                />
            </FigureGrid>
            <Panel className="overflow-hidden">
                <ViewTabs
                    views={[
                        {
                            key: 'requested',
                            label: 'Awaiting approval',
                            count: totals.requested.count,
                        },
                        {
                            key: 'approved',
                            label: 'Approved',
                            count: totals.approved.count,
                        },
                        {
                            key: 'rejected',
                            label: 'Rejected',
                            count: totals.rejected.count,
                        },
                    ]}
                    active={tab}
                    onChange={(key) => visit({ tab: key as Tab })}
                />
                <div className="border-b border-ln2 px-3 py-2.5">
                    <ReversalDateFilter
                        kind="chargeback"
                        value={dates}
                        onChange={visit}
                    />
                </div>
                <div className="flex flex-wrap items-center gap-2 border-b border-ln2 px-3 py-2.5">
                    <label className="flex h-[30px] w-[320px] max-w-full items-center gap-2 rounded-[7px] border border-ln px-2.5 text-tx3 focus-within:border-ac">
                        <Search className="size-3.5" />
                        <input
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder="Chargeback id, deposit id, order id or UTR"
                            className="w-full bg-transparent text-[12.5px] text-tx outline-none placeholder:text-tx3"
                        />
                    </label>
                    <TxnFilters
                        value={filters}
                        partners={partners}
                        branches={branch_options}
                        onChange={visit}
                    />
                </div>
                <div className="overflow-x-auto">
                    <DataTable
                        columns={columns}
                        rows={items.data}
                        rowKey={(row) => row.id}
                        empty={
                            <EmptyState
                                title={
                                    tab === 'requested'
                                        ? 'Nothing waiting for approval'
                                        : 'No chargebacks'
                                }
                                description={
                                    filters.partners.length > 0 ||
                                    filters.branches.length > 0 ||
                                    dates.period
                                        ? 'Try another partner, branch or period.'
                                        : 'Branches raise chargebacks from Deposit › All deposits.'
                                }
                            />
                        }
                    />
                </div>
                {(items.prev_page_url || items.next_page_url) && (
                    <div className="flex justify-end gap-2 px-3 py-2.5 text-xs">
                        {items.prev_page_url && (
                            <Link
                                href={items.prev_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                ‹ Newer
                            </Link>
                        )}
                        {items.next_page_url && (
                            <Link
                                href={items.next_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                Older ›
                            </Link>
                        )}
                    </div>
                )}
            </Panel>

            {deciding && (
                <ConfirmDialog
                    open
                    onOpenChange={(next) => !next && setDeciding(null)}
                    title={`${deciding.approve ? 'Approve' : 'Reject'} ${deciding.row.reference}?`}
                    description={
                        deciding.approve
                            ? `Booked today: ${deciding.row.partner.name} is debited ${formatPaise(deciding.row.amount)} and ${deciding.row.branch.name} owes ${formatPaise(deciding.row.amount)} less. It shows in today’s settlements. The partner is notified. This can’t be undone.`
                            : 'Nothing is booked. The branch sees your note and can raise it again.'
                    }
                    confirmLabel={deciding.approve ? 'Approve' : 'Reject'}
                    tone={deciding.approve ? 'primary' : 'danger'}
                    input={{
                        label: deciding.approve
                            ? 'Note (optional)'
                            : 'Why (required)',
                        required: !deciding.approve,
                    }}
                    onConfirm={(note) =>
                        router.post(
                            (deciding.approve
                                ? adminChargebacks.approve
                                : adminChargebacks.reject)(deciding.row.id).url,
                            { note },
                            {
                                preserveScroll: true,
                                onFinish: () => setDeciding(null),
                            },
                        )
                    }
                />
            )}
        </>
    );
}
