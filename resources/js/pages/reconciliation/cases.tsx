import { Link, router, useForm, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { PgButton } from '@/components/pg/button';
import { ConfirmDialog } from '@/components/pg/confirm-dialog';
import { DataTable, Panel } from '@/components/pg/data-table';
import type { Column } from '@/components/pg/data-table';
import { Drawer } from '@/components/pg/drawer';
import { EmptyState } from '@/components/pg/empty-state';
import { Field, SelectInput, TextInput } from '@/components/pg/field';
import { ViewTabs } from '@/components/pg/filter-bar';
import { LiveIndicator } from '@/components/pg/page-header';
import {
    OlderOpenBanner,
    PeriodFilter,
    periodQuery,
} from '@/components/pg/period-filter';
import type { OlderOpen, PeriodValue } from '@/components/pg/period-filter';
import { FormDialog } from '@/components/pg/form-dialog';
import { FigureGrid, FigureTile } from '@/components/pg/kpi-card';
import { PaymentHubHeader } from '@/components/pg/payment-hub';
import {
    CompareBlock,
    LineAmount,
    LineSummary,
    MATCH_LABELS,
    MoveLineDialog,
} from '@/components/pg/reconciliation';
import type {
    CaseSummary,
    LineTxn,
    StatementLine,
} from '@/components/pg/reconciliation';
import { StatusBadge } from '@/components/pg/status-badge';
import { useAutoRefresh } from '@/hooks/use-auto-refresh';
import { formatDate, formatDateTime, formatRelative } from '@/lib/dates';
import { formatPaise } from '@/lib/money';
import type { HubProps } from '@/lib/payment-hub';
import adminAdjustments from '@/routes/admin/adjustments';
import adminCases from '@/routes/admin/cases';
import branchCases from '@/routes/branch/cases';
import type { UserType } from '@/types';
import { cleanUtr } from '@/lib/utr';
import { clearDetailParam } from '@/lib/detail-param';

type CaseRow = CaseSummary & {
    branch: { code: string; name: string };
    entry: StatementLine | null;
    resolved_by: string | null;
    resolved_at: string | null;
    created_at: string | null;
    can: { resolve: boolean; approve_late: boolean };
    /** Wrong branch: the waiting deposit Admin can move to this line's account. */
    move: {
        reference: string;
        amount: number;
        status: string;
        branch: string | null;
    } | null;
    /** A typed line: the branch's other accounts it can be moved to. */
    move_line: {
        id: string;
        label: string;
        bank: string | null;
        last4: string | null;
        upi: string | null;
    }[];
};

type Candidate = LineTxn & { late: boolean; same_amount: boolean };

type Props = {
    portal: UserType;
    hub: HubProps;
    tab: 'open' | 'resolved';
    cases: {
        data: CaseRow[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: { type: string | null; branch: string | null; search: string };
    /** Open cases by when they were opened, resolved ones by when resolved. */
    period: PeriodValue;
    /** Open cases opened before the period (banner). */
    older?: OlderOpen;
    counts: { open: number; resolved: number; types: Record<string, number> };
    kpis: {
        credit: number;
        credit_count: number;
        debit: number;
        debit_count: number;
        resolved_today: number;
    };
    types: Record<string, string>;
    branches: { id: string; code: string; name: string }[];
    selected: string | null;
    /** The linked case when it isn't on this page of the list. */
    selected_case: CaseRow | null;
    candidates?: Candidate[];
};

type Action =
    | null
    | { kind: 'link'; txn: Candidate }
    | { kind: 'late'; txn: Candidate }
    | { kind: 'move' }
    | { kind: 'move_line' }
    | { kind: 'close'; resolution: 'rejected' | 'refunded' };

/**
 * Unsettled UTR (Admin and branch): the reconciliation
 * case queue. Each open case is a bank line that didn't match cleanly;
 * the drawer offers the transactions it could belong to.
 */
export default function Cases(props: Props) {
    const {
        portal,
        tab,
        cases,
        filters,
        period,
        counts,
        kpis,
        types,
        branches,
    } = props;
    const routes = portal === 'admin' ? adminCases : branchCases;
    const [search, setSearch] = useState(filters.search);
    const [openId, setOpenId] = useState<string | null>(props.selected);
    // Closing the panel also takes its id out of the address (a refresh
    // must not open it again).
    const closeDetail = () => {
        setOpenId(null);
        clearDetailParam('case', 'find');
    };
    const open =
        cases.data.find((item) => item.id === openId) ??
        (props.selected_case?.id === openId ? props.selected_case : null);

    const visit = (next: Record<string, string | null | undefined>) =>
        router.get(
            routes.index({
                query: Object.fromEntries(
                    Object.entries({
                        tab,
                        ...filters,
                        ...('range' in next ? {} : periodQuery(period)),
                        search,
                        ...next,
                    }).filter(([, value]) => value),
                ) as Record<string, string>,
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

    useEffect(() => {
        if (props.selected && !props.candidates)
            router.reload({ only: ['candidates'] });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Not while a case is open: its search and forms stay as they are.
    useAutoRefresh(['cases', 'counts', 'kpis', 'hub'], {
        paused: openId !== null,
    });

    const openCase = (id: string) => {
        setOpenId(id);
        router.reload({
            only: ['candidates', 'selected'],
            data: { case: id, find: null },
        });
    };

    const columns: Column<CaseRow>[] = [
        {
            key: 'case',
            header: 'Case',
            cell: (item) => (
                <div>
                    <div className="font-mono text-xs">{item.reference}</div>
                    <span className="mt-0.5 inline-block rounded-md bg-hdb px-1.5 py-px text-[11.5px] font-medium text-hd">
                        {item.type_label}
                    </span>
                </div>
            ),
        },
        {
            key: 'line',
            header: 'Bank line',
            cell: (item) =>
                item.entry && (
                    <div className="max-w-[240px]">
                        <LineAmount line={item.entry} />
                        <div className="font-mono text-xs">
                            {item.entry.utr ?? 'no UTR'}
                        </div>
                        {item.entry.description && (
                            <div className="truncate text-xs">
                                {item.entry.description}
                            </div>
                        )}
                        <div className="truncate text-xs text-tx3">
                            {formatDate(item.entry.value_date)} ·{' '}
                            {item.entry.account.label}
                        </div>
                    </div>
                ),
        },
        {
            key: 'txn',
            header: 'Transaction',
            cell: (item) =>
                item.entry?.transaction ? (
                    <div>
                        <div className="font-mono text-xs">
                            {item.entry.transaction.reference}
                        </div>
                        <div className="text-xs text-tx3">
                            {formatPaise(item.entry.transaction.amount)} ·{' '}
                            {item.entry.transaction.branch}
                        </div>
                        <StatusBadge
                            className="mt-1"
                            status={item.entry.transaction.status}
                        />
                    </div>
                ) : (
                    <span className="text-xs text-tx3">none found</span>
                ),
        },
        ...(portal === 'admin'
            ? [
                  {
                      key: 'branch',
                      header: 'Bank entry branch',
                      cell: (item: CaseRow) => (
                          <span className="rounded-md bg-sf2 px-2 py-0.5 text-xs">
                              {item.branch.name}
                          </span>
                      ),
                  },
              ]
            : []),
        {
            key: 'match',
            header: 'Branch match',
            cell: (item) =>
                item.entry && (
                    <StatusBadge
                        status={item.entry.branch_match}
                        label={MATCH_LABELS[item.entry.branch_match]}
                    />
                ),
        },
        {
            key: 'notes',
            header: 'Why',
            cell: (item) => (
                <div className="max-w-[300px] text-xs whitespace-pre-line text-tx2">
                    {item.notes}
                </div>
            ),
        },
        {
            // Exact date and time (client request 2026-11-18), with how long
            // it has been waiting underneath.
            key: 'opened',
            header: 'Opened',
            cell: (item) => (
                <div className="text-xs whitespace-nowrap">
                    <div>{formatDateTime(item.created_at)}</div>
                    {tab === 'open' &&
                        formatRelative(item.created_at).endsWith(' ago') && (
                            <div className="text-tx3">
                                waiting{' '}
                                {formatRelative(item.created_at).replace(
                                    ' ago',
                                    '',
                                )}
                            </div>
                        )}
                </div>
            ),
        },
        ...(tab === 'resolved'
            ? [
                  {
                      key: 'when',
                      header: 'Resolution',
                      cell: (item: CaseRow) => (
                          <div className="text-xs">
                              <div className="font-medium">
                                  {item.resolution_label}
                              </div>
                              <div className="whitespace-nowrap text-tx3">
                                  {item.resolved_by} ·{' '}
                                  {formatDateTime(item.resolved_at)}
                              </div>
                          </div>
                      ),
                  },
              ]
            : []),
        {
            key: 'action',
            header: '',
            align: 'right',
            // Branch login: no Resolve button (client request 2026-11-17);
            // the branch acts from Manual Entry.
            cell: (item) =>
                portal !== 'branch' &&
                item.can.resolve && (
                    <PgButton
                        variant="primary"
                        className="h-7 px-2 text-xs"
                        onClick={(event) => {
                            event.stopPropagation();
                            openCase(item.id);
                        }}
                    >
                        Resolve
                    </PgButton>
                ),
        },
    ];

    return (
        <>
            <PaymentHubHeader
                hub={props.hub}
                view="unsettled"
                live={openId === null}
                eyebrow={
                    <LiveIndicator>Live · refreshes every 5 s</LiveIndicator>
                }
                description="Bank statement lines that didn’t match a transaction exactly (same UTR, amount and account). Link each to its transaction, or close it with the reason."
            />

            <FigureGrid>
                <FigureTile
                    label="Resolved today"
                    color="green"
                    count={kpis.resolved_today}
                />
                <FigureTile
                    label="Open cases"
                    color="orange"
                    count={counts.open}
                />
                <FigureTile
                    label="Money received · waiting"
                    color="orange"
                    count={kpis.credit_count}
                    amount={kpis.credit}
                />
                <FigureTile
                    label="Money paid out · waiting"
                    color="orange"
                    count={kpis.debit_count}
                    amount={kpis.debit}
                />
            </FigureGrid>

            <Panel className="overflow-hidden">
                <ViewTabs
                    views={[
                        { key: 'open', label: 'Open', count: counts.open },
                        {
                            key: 'resolved',
                            label: 'Resolved',
                            count: counts.resolved,
                        },
                    ]}
                    active={tab}
                    onChange={(key) => visit({ tab: key })}
                />
                <div className="border-b border-ln2 px-3 py-2.5">
                    <PeriodFilter period={period} onChange={visit} />
                    <p className="mt-1.5 text-[11.5px] text-tx3">
                        The period applies to open cases by when they were
                        opened, and to resolved ones by when they were resolved.
                    </p>
                    <div className="mt-2 empty:hidden">
                        <OlderOpenBanner
                            older={props.older}
                            noun={['open case', 'open cases']}
                            onShow={visit}
                        />
                    </div>
                </div>
                <div className="flex flex-wrap items-center gap-2 border-b border-ln2 px-3 py-2.5">
                    <SelectInput
                        className="h-[30px] w-[240px] text-[12.5px]"
                        value={filters.type ?? ''}
                        onChange={(event) =>
                            visit({ type: event.target.value || null })
                        }
                    >
                        <option value="">All reasons</option>
                        {Object.entries(types).map(([key, label]) => (
                            <option key={key} value={key}>
                                {label}
                                {counts.types[key]
                                    ? ` (${counts.types[key]} open)`
                                    : ''}
                            </option>
                        ))}
                    </SelectInput>
                    {portal === 'admin' && (
                        <SelectInput
                            className="h-[30px] w-[190px] text-[12.5px]"
                            value={filters.branch ?? ''}
                            onChange={(event) =>
                                visit({ branch: event.target.value || null })
                            }
                        >
                            <option value="">All branches</option>
                            {branches.map((branch) => (
                                <option key={branch.id} value={branch.id}>
                                    {branch.name}
                                </option>
                            ))}
                        </SelectInput>
                    )}
                    <label className="flex h-[30px] w-[280px] items-center gap-2 rounded-[7px] border border-ln px-2.5 text-tx3 focus-within:border-ac">
                        <Search className="size-3.5" />
                        <input
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Case, UTR or transaction id"
                            className="w-full bg-transparent text-[12.5px] text-tx outline-none placeholder:text-tx3"
                        />
                    </label>
                    <div className="flex-1" />
                    <span className="text-xs text-tx3">
                        {cases.total} · newest first
                    </span>
                </div>
                <div className="overflow-x-auto">
                    <DataTable
                        columns={columns}
                        rows={cases.data}
                        rowKey={(item) => item.id}
                        onView={(item) => openCase(item.id)}
                        empty={
                            <EmptyState
                                title={
                                    tab === 'open'
                                        ? 'Nothing unsettled'
                                        : 'No resolved cases'
                                }
                                description={
                                    tab === 'open'
                                        ? 'Every statement line matched its transaction.'
                                        : undefined
                                }
                            />
                        }
                    />
                </div>
                {(cases.prev_page_url || cases.next_page_url) && (
                    <div className="flex justify-end gap-2 px-3 py-2.5 text-xs">
                        {cases.prev_page_url && (
                            <Link
                                href={cases.prev_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                ‹ Previous
                            </Link>
                        )}
                        {cases.next_page_url && (
                            <Link
                                href={cases.next_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                Next ›
                            </Link>
                        )}
                    </div>
                )}
            </Panel>

            {open && (
                <CaseDrawer
                    portal={portal}
                    item={open}
                    candidates={props.candidates ?? null}
                    onClose={() => closeDetail()}
                />
            )}
        </>
    );
}

function CaseDrawer({
    portal,
    item,
    candidates,
    onClose,
}: {
    portal: UserType;
    item: CaseRow;
    candidates: Candidate[] | null;
    onClose: () => void;
}) {
    const routes = portal === 'admin' ? adminCases : branchCases;
    const [find, setFind] = useState('');
    const [action, setAction] = useState<Action>(null);
    const line = item.entry;
    const txn = line?.transaction ?? null;
    const isOpen = item.status !== 'resolved';
    const { errors: pageErrors, auth } = usePage().props;
    const errors = pageErrors as Record<string, string | undefined>;
    const canAdjust = auth.permissions.includes('adjustments.create');
    const problem =
        errors.transaction ??
        errors.case ??
        errors.resolution ??
        errors.payment_account_id ??
        errors.note;

    const lookup = () =>
        router.reload({
            only: ['candidates'],
            data: { case: item.id, find: find || null },
        });

    return (
        <Drawer
            open
            onOpenChange={(next) => !next && onClose()}
            kind="Unsettled case"
            title={item.reference}
            monoTitle
            status={<StatusBadge status={item.status} />}
            subtitle={`${item.type_label} · ${item.branch.name} · opened ${formatDateTime(item.created_at)}`}
            summaries={[
                {
                    label: 'Bank line',
                    value: line ? <LineAmount line={line} /> : '—',
                },
                {
                    label: 'Transaction',
                    value: txn ? formatPaise(txn.amount) : 'None found',
                },
                { label: 'Reason', value: item.type_label },
            ]}
        >
            <div className="rounded-lg bg-hdb px-3 py-2.5 text-[12.5px] whitespace-pre-line text-hd">
                {item.notes}
            </div>
            {problem && (
                <div className="rounded-lg bg-erb px-3 py-2.5 text-[12.5px] text-er">
                    {problem}
                </div>
            )}
            {line && <LineSummary line={line} />}
            {line && (
                <CompareBlock
                    transactionBranch={txn?.branch ?? null}
                    transactionSub={
                        txn ? `Points at ${txn.reference}` : 'No transaction'
                    }
                    lineBranch={line.branch.name}
                    lineSub={line.account.label}
                    state={line.branch_match}
                />
            )}

            {!isOpen && (
                <div className="rounded-lg bg-okb px-3 py-2.5 text-[12.5px] text-ok">
                    {item.resolution_label} · {item.resolved_by} ·{' '}
                    {formatDateTime(item.resolved_at)}
                </div>
            )}

            {isOpen && item.can.resolve && line && (
                <>
                    <section className="flex flex-col gap-2.5">
                        <h3 className="text-[12px] font-semibold tracking-[.04em] text-tx3 uppercase">
                            Link to a{' '}
                            {line.direction === 'credit' ? 'deposit' : 'payout'}
                        </h3>
                        <p className="text-xs text-tx3">
                            {line.direction === 'credit'
                                ? line.utr
                                    ? `Deposits with UTR ${line.utr}. Only the same UTR and the exact amount can be linked.`
                                    : 'Deposits on this account for exactly this amount, around the line’s date. Only an exact amount can be linked.'
                                : 'Paid payouts of this branch for exactly this amount, around the line’s date.'}
                        </p>
                        <form
                            className="flex gap-2"
                            onSubmit={(event) => {
                                event.preventDefault();
                                lookup();
                            }}
                        >
                            <TextInput
                                className="h-8 font-mono text-[13px]"
                                placeholder="Or find by transaction id, order id or UTR"
                                value={find}
                                onChange={(event) =>
                                    setFind(event.target.value)
                                }
                            />
                            <PgButton type="submit">Find</PgButton>
                        </form>
                        {candidates === null ? (
                            <p className="py-4 text-center text-xs text-tx3">
                                Loading…
                            </p>
                        ) : candidates.length === 0 ? (
                            <p className="rounded-lg border border-dashed border-ln px-3 py-4 text-center text-xs text-tx3">
                                No matching transaction found.
                            </p>
                        ) : (
                            candidates.map((candidate) => (
                                <div
                                    key={candidate.id}
                                    className="flex items-center justify-between gap-3 rounded-lg border border-ln p-3 text-[12.5px]"
                                >
                                    <div className="min-w-0">
                                        <div className="flex items-center gap-2">
                                            <span className="font-mono text-xs font-medium">
                                                {candidate.reference}
                                            </span>
                                            <StatusBadge
                                                status={candidate.status}
                                            />
                                        </div>
                                        <div className="text-xs text-tx3">
                                            <span
                                                className={
                                                    candidate.same_amount
                                                        ? ''
                                                        : 'text-er'
                                                }
                                            >
                                                {formatPaise(candidate.amount)}
                                            </span>{' '}
                                            · {candidate.partner} · created{' '}
                                            {formatDateTime(
                                                candidate.created_at,
                                            )}
                                        </div>
                                        <div className="font-mono text-xs text-tx3">
                                            UTR{' '}
                                            {candidate.bank_utr ??
                                                candidate.customer_utr ??
                                                '—'}
                                        </div>
                                    </div>
                                    {line.utr &&
                                    candidate.direction === 'payin' &&
                                    candidate.customer_utr !== line.utr &&
                                    candidate.bank_utr !== line.utr ? (
                                        <span className="max-w-[200px] text-right text-xs text-tx3">
                                            Different UTR: only the deposit with
                                            UTR {line.utr} can be linked.
                                        </span>
                                    ) : candidate.late ? (
                                        !candidate.same_amount ? (
                                            <span className="max-w-[200px] text-right text-xs text-tx3">
                                                Different amount: it can’t be
                                                approved. If the bank line was
                                                typed wrong, Admin corrects it.
                                            </span>
                                        ) : item.can.approve_late ? (
                                            <PgButton
                                                variant="primary"
                                                className="h-7 px-2 text-xs"
                                                onClick={() =>
                                                    setAction({
                                                        kind: 'late',
                                                        txn: candidate,
                                                    })
                                                }
                                            >
                                                Approve late
                                            </PgButton>
                                        ) : (
                                            <span className="text-right text-xs text-tx3">
                                                {candidate.status}: ask an
                                                administrator
                                            </span>
                                        )
                                    ) : candidate.same_amount ? (
                                        <PgButton
                                            variant="primary"
                                            className="h-7 px-2 text-xs"
                                            onClick={() =>
                                                setAction({
                                                    kind: 'link',
                                                    txn: candidate,
                                                })
                                            }
                                        >
                                            Link
                                        </PgButton>
                                    ) : (
                                        <span className="max-w-[200px] text-right text-xs text-tx3">
                                            {line.direction === 'debit'
                                                ? 'No transfer of this amount without a bank line: only exact amounts can be linked'
                                                : candidate.status === 'success'
                                                  ? 'Different amount: only exact amounts can be linked'
                                                  : 'A different amount can’t be approved: decline it from the statement line (Manual Entry), and this line waits for a deposit of the amount the bank shows. If the line was typed wrong, Admin corrects it.'}
                                        </span>
                                    )}
                                </div>
                            ))
                        )}
                    </section>

                    {item.move && (
                        <section className="flex items-center justify-between gap-3 rounded-lg border border-ac bg-acs p-3 text-[12.5px]">
                            <div className="min-w-0">
                                <div className="font-medium">
                                    The customer’s deposit is waiting at{' '}
                                    {item.move.branch ?? 'another branch'}
                                </div>
                                <div className="text-xs text-tx2">
                                    <span className="font-mono">
                                        {item.move.reference}
                                    </span>{' '}
                                    · {formatPaise(item.move.amount)} ·{' '}
                                    {item.move.status.replaceAll('_', ' ')}.
                                    This line shows the money arrived here.
                                </div>
                            </div>
                            <PgButton
                                variant="primary"
                                className="h-7 flex-none px-2 text-xs"
                                onClick={() => setAction({ kind: 'move' })}
                            >
                                Move deposit here
                            </PgButton>
                        </section>
                    )}

                    {item.move_line.length > 0 && (
                        <section className="flex items-center justify-between gap-3 rounded-lg border border-ln p-3 text-[12.5px]">
                            <div className="min-w-0">
                                <div className="font-medium">
                                    Typed under the wrong account?
                                </div>
                                <div className="text-xs text-tx2">
                                    This line is on {line.account.label}. If the
                                    money came into another account of the
                                    branch, move the line there; it is matched
                                    again.
                                </div>
                            </div>
                            <PgButton
                                className="h-7 flex-none px-2 text-xs"
                                onClick={() => setAction({ kind: 'move_line' })}
                            >
                                Change account
                            </PgButton>
                        </section>
                    )}

                    {/* Only Admin closes a line (client request 2026-11-17). */}
                    {portal === 'admin' && (
                        <section className="flex flex-col gap-2.5">
                            <h3 className="text-[12px] font-semibold tracking-[.04em] text-tx3 uppercase">
                                Or close it
                            </h3>
                            <div className="flex flex-wrap gap-2">
                                <PgButton
                                    onClick={() =>
                                        setAction({
                                            kind: 'close',
                                            resolution: 'rejected',
                                        })
                                    }
                                >
                                    Not a customer payment
                                </PgButton>
                                {line.direction === 'credit' && (
                                    <PgButton
                                        onClick={() =>
                                            setAction({
                                                kind: 'close',
                                                resolution: 'refunded',
                                            })
                                        }
                                    >
                                        Returned to customer
                                    </PgButton>
                                )}
                                {portal === 'admin' && canAdjust && (
                                    <Link
                                        href={
                                            adminAdjustments.index({
                                                query: { case: item.id },
                                            }).url
                                        }
                                        className="inline-flex h-8 items-center rounded-[7px] border border-ln bg-sf px-3 text-[13px] font-medium"
                                    >
                                        Correct with an adjustment
                                    </Link>
                                )}
                            </div>
                        </section>
                    )}
                </>
            )}

            {action?.kind === 'link' && (
                <ConfirmDialog
                    open
                    onOpenChange={(next) => !next && setAction(null)}
                    title={`Link this line to ${action.txn.reference}?`}
                    description={
                        action.txn.status === 'success'
                            ? 'The approved transaction becomes reconciled with this bank line.'
                            : 'The deposit is marked as found in the bank. It still has to be approved in Manual Deposit or from the statement line.'
                    }
                    confirmLabel="Link"
                    input={{ label: 'Note (optional)' }}
                    onConfirm={(note) =>
                        router.post(
                            routes.link(item.id).url,
                            { transaction_id: action.txn.id, note },
                            {
                                preserveScroll: true,
                                onFinish: () => setAction(null),
                                onSuccess: onClose,
                            },
                        )
                    }
                />
            )}
            {action?.kind === 'move' && item.move && (
                <ConfirmDialog
                    open
                    onOpenChange={(next) => !next && setAction(null)}
                    title={`Move ${item.move.reference} to this account?`}
                    description="The deposit leaves the branch it was given and comes to this line’s branch and account, back in Pending. This line links to it, and the branch can approve it."
                    confirmLabel="Move deposit"
                    input={{
                        label: 'Note (required, kept in the history)',
                        required: true,
                    }}
                    onConfirm={(note) =>
                        router.post(
                            adminCases.move(item.id).url,
                            { note },
                            {
                                preserveScroll: true,
                                onFinish: () => setAction(null),
                                onSuccess: onClose,
                            },
                        )
                    }
                />
            )}
            {action?.kind === 'move_line' && line && (
                <MoveLineDialog
                    url={routes.moveLine(item.id).url}
                    from={line.account.label}
                    accounts={item.move_line.map((account) => ({
                        id: account.id,
                        name: [
                            account.label,
                            account.bank &&
                                `${account.bank}${account.last4 ? ` ··${account.last4}` : ''}`,
                            account.upi,
                        ]
                            .filter(Boolean)
                            .join(' · '),
                    }))}
                    preselect={txn?.account_id}
                    onClose={() => setAction(null)}
                    onDone={onClose}
                />
            )}
            {action?.kind === 'late' && line && (
                <ApproveLate
                    url={adminCases.approveLate(item.id).url}
                    txn={action.txn}
                    line={line}
                    onClose={() => setAction(null)}
                    onDone={onClose}
                />
            )}
            {action?.kind === 'close' && (
                <ConfirmDialog
                    open
                    onOpenChange={(next) => !next && setAction(null)}
                    title={
                        action.resolution === 'rejected'
                            ? 'Close as not a customer payment?'
                            : 'Close as returned to the customer?'
                    }
                    description={
                        action.resolution === 'rejected'
                            ? 'For bank charges, interest, own transfers or a line typed by mistake. The line stays in the statement, marked closed, and its UTR is freed: a line with the same UTR waiting as a duplicate is matched again.'
                            : 'The branch sent this money back to the customer outside PayGate. Nothing is credited to any partner.'
                    }
                    confirmLabel="Close case"
                    tone="warning"
                    input={{ label: 'Note (required)', required: true }}
                    onConfirm={(note) =>
                        router.post(
                            routes.close(item.id).url,
                            { resolution: action.resolution, note },
                            {
                                preserveScroll: true,
                                onFinish: () => setAction(null),
                                onSuccess: onClose,
                            },
                        )
                    }
                />
            )}
        </Drawer>
    );
}

/** Admin: approve an expired / declined deposit whose money arrived (G-25). */
function ApproveLate({
    url,
    txn,
    line,
    onClose,
    onDone,
}: {
    url: string;
    txn: Candidate;
    line: StatementLine;
    onClose: () => void;
    onDone: () => void;
}) {
    const form = useForm({
        transaction_id: txn.id,
        bank_utr: line.utr ?? '',
        note: '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <FormDialog
            open
            onOpenChange={(next) => !next && onClose()}
            title={`Approve ${txn.reference} late?`}
            description={`The deposit is ${txn.status}, but the bank shows ${formatPaise(line.amount)} on ${formatDate(line.value_date)}. Approving credits the partner ${formatPaise(txn.amount)} now and sends payin.success with “late”. This can’t be undone.`}
            submitLabel="Approve late"
            processing={form.processing}
            onSubmit={() =>
                form.post(url, {
                    preserveScroll: true,
                    onSuccess: () => {
                        onClose();
                        onDone();
                    },
                })
            }
        >
            {(errors.transaction || errors.status) && (
                <div className="rounded-lg bg-erb px-3 py-2.5 text-[12.5px] text-er">
                    {errors.transaction ?? errors.status}
                </div>
            )}
            <Field label="Bank UTR" error={errors.bank_utr}>
                <TextInput
                    autoCapitalize="characters"
                    required
                    className="font-mono"
                    value={form.data.bank_utr}
                    onChange={(event) =>
                        form.setData('bank_utr', cleanUtr(event.target.value))
                    }
                />
            </Field>
            <Field label="Note (optional)">
                <TextInput
                    value={form.data.note}
                    onChange={(event) =>
                        form.setData('note', event.target.value)
                    }
                />
            </Field>
        </FormDialog>
    );
}
