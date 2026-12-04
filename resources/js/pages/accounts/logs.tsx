import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, ChevronRight, Download, Search, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Panel } from '@/components/pg/data-table';
import { EmptyState } from '@/components/pg/empty-state';
import { SelectInput } from '@/components/pg/field';
import { MultiSelect } from '@/components/pg/multi-select';
import { PageHeader } from '@/components/pg/page-header';
import { PeriodFilter, periodQuery } from '@/components/pg/period-filter';
import type { PeriodQuery, PeriodValue } from '@/components/pg/period-filter';
import { StatusBadge } from '@/components/pg/status-badge';
import { formatDateTime } from '@/lib/dates';
import { cn } from '@/lib/utils';
import adminAccounts from '@/routes/admin/accounts';
import branchAccounts from '@/routes/branch/accounts';
import partnerAccounts from '@/routes/partner/accounts';
import type { UserType } from '@/types';

type Row = {
    id: string;
    account_id: string;
    at: string;
    event: string;
    event_label: string;
    from: string | null;
    to: string | null;
    fields: string[];
    changes: { field: string; before: string | null; now: string }[];
    reason: string | null;
    ip: string | null;
    account: {
        id: string;
        label: string;
        holder: string | null;
        bank_name: string | null;
        account_number: string | null;
        upi_id: string | null;
        upi_name: string | null;
    } | null;
    branch: { code: string; name: string } | null;
    who: {
        name: string;
        username: string | null;
        role: string | null;
        portal: string | null;
    } | null;
};

type Filters = {
    event: string | null;
    branches: string[];
    account: string | null;
    search: string;
};

type Props = {
    portal: UserType;
    /** Every change of the accounts on this page, newest first. */
    logs: { data: Row[]; total: number };
    /** Accounts per page, most recently changed first. */
    accounts: {
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: Filters;
    period: PeriodValue;
    account: { id: string; label: string } | null;
    events: { value: string; label: string }[];
    branches: { id: string; code: string; name: string }[];
};

const EVENT_STATUS: Record<string, string> = {
    created: 'verification_pending',
    updated: 'pending_review',
    verified: 'verified',
    rejected: 'rejected',
    activated: 'active',
    deactivated: 'inactive',
    paused: 'paused',
    disabled: 'disabled',
    verification_changed: 'pending',
    revealed: 'pending_review',
};

const PORTAL_LABEL: Record<string, string> = {
    admin: 'PayGate',
    partner: 'Partner',
    branch: 'Branch',
};

const STATUS_WORD: Record<string, string> = {
    active: 'Active',
    inactive: 'Inactive',
    paused: 'Paused',
    disabled: 'Disabled',
    pending: 'Pending',
    verified: 'Verified',
    rejected: 'Rejected',
};

const word = (value: string) =>
    STATUS_WORD[value] ?? value.charAt(0).toUpperCase() + value.slice(1);

/** One account's changes on this page, newest first. */
type Group = {
    id: string;
    account: Row['account'];
    branch: Row['branch'];
    rows: Row[];
};

function groupByAccount(rows: Row[]): Group[] {
    const groups = new Map<string, Group>();

    for (const row of rows) {
        const group = groups.get(row.account_id) ?? {
            id: row.account_id,
            account: row.account,
            branch: row.branch,
            rows: [],
        };
        group.rows.push(row);
        groups.set(row.account_id, group);
    }

    return [...groups.values()];
}

/** "Old" and "New" details of an Added or Edited entry, side by side. */
function OldNew({ changes }: { changes: Row['changes'] }) {
    const card = (title: string, side: 'before' | 'now') => (
        <div className="flex-1 overflow-hidden rounded-lg border border-ln">
            <div className="border-b border-ln2 bg-sf2 px-3 py-1.5 text-center text-[12.5px] font-semibold">
                {title}
            </div>
            <dl className="divide-y divide-ln2 px-3 text-xs">
                {changes.map((change, index) => (
                    <div
                        key={`${change.field}-${index}`}
                        className="flex justify-between gap-3 py-1.5"
                    >
                        <dt className="text-tx2">{change.field}</dt>
                        <dd className="text-right font-medium break-all">
                            {side === 'before'
                                ? (change.before ?? '—')
                                : change.now}
                        </dd>
                    </div>
                ))}
            </dl>
        </div>
    );

    return (
        <div className="mt-2 flex flex-col gap-3 md:flex-row">
            {card('Old details', 'before')}
            {card('New details', 'now')}
        </div>
    );
}

function Entry({ row, partner }: { row: Row; partner: boolean }) {
    // Added and Edited show their details; other changes are one line.
    const details =
        (row.event === 'created' || row.event === 'updated') &&
        row.changes.length > 0;
    const who = row.who
        ? [
              row.who.name,
              row.who.username && `@${row.who.username}`,
              row.who.role,
              row.who.portal && PORTAL_LABEL[row.who.portal],
          ]
              .filter(Boolean)
              .join(' · ')
        : null;

    return (
        <div className="px-4 py-2.5">
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px]">
                <StatusBadge
                    status={EVENT_STATUS[row.event] ?? 'pending'}
                    label={row.event_label}
                />
                <span className="font-medium whitespace-nowrap">
                    {formatDateTime(row.at)}
                </span>
                {who && <span className="text-tx2">({who})</span>}
                {row.from && row.to && row.from !== row.to && (
                    <span className="text-tx2">
                        ({word(row.from)} → {word(row.to)})
                    </span>
                )}
                {!row.from && row.to && !details && (
                    <span className="text-tx2">(Now {word(row.to)})</span>
                )}
                {partner && row.event === 'updated' && row.to && (
                    <span className="text-tx2">
                        (Now {row.to === 'active' ? 'Active' : 'Inactive'})
                    </span>
                )}
            </div>
            {row.reason && (
                <div className="mt-1 text-xs text-tx2">
                    Reason: {row.reason}
                </div>
            )}
            {details && <OldNew changes={row.changes} />}
        </div>
    );
}

function AccountGroup({
    group,
    admin,
    partner,
    open,
    onToggle,
    onOnly,
}: {
    group: Group;
    admin: boolean;
    partner: boolean;
    open: boolean;
    onToggle: () => void;
    onOnly: (() => void) | null;
}) {
    const { account } = group;

    return (
        <div className="border-b border-ln2 last:border-0">
            <div className="flex items-start gap-3 px-3 py-2.5 hover:bg-sf2">
                <button
                    type="button"
                    onClick={onToggle}
                    aria-expanded={open}
                    className="flex flex-1 items-start gap-2 text-left"
                >
                    <ChevronRight
                        className={cn(
                            'mt-0.5 size-4 flex-none text-tx3 transition-transform',
                            open && 'rotate-90',
                        )}
                    />
                    <div className="min-w-0 flex-1">
                        <div className="font-semibold">
                            {account?.label ?? 'Deleted account'}
                        </div>
                        {account?.bank_name && (
                            <div className="text-xs text-tx3">
                                Bank:{' '}
                                {[
                                    account.holder,
                                    account.bank_name,
                                    account.account_number,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </div>
                        )}
                        {account?.upi_id && (
                            <div className="text-xs text-tx3">
                                UPI:{' '}
                                {[account.upi_name, account.upi_id]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </div>
                        )}
                    </div>
                    {admin && group.branch && (
                        <div className="text-[13px] whitespace-nowrap text-tx2">
                            {group.branch.name}
                        </div>
                    )}
                    <div className="text-right text-xs whitespace-nowrap text-tx3">
                        <div className="font-medium text-tx2">
                            {group.rows.length}{' '}
                            {group.rows.length === 1 ? 'change' : 'changes'}
                        </div>
                        <div>last {formatDateTime(group.rows[0].at)}</div>
                    </div>
                </button>
                {onOnly && (
                    <button
                        type="button"
                        onClick={onOnly}
                        className="h-[26px] rounded-[7px] border border-ln px-2 text-xs text-tx2 hover:text-tx"
                        title="Show only this account"
                    >
                        Only this
                    </button>
                )}
            </div>
            {open && (
                <div className="divide-y divide-ln2 border-t border-ln2 bg-bg/40">
                    {group.rows.map((row) => (
                        <Entry key={row.id} row={row} partner={partner} />
                    ))}
                </div>
            )}
        </div>
    );
}

export default function AccountLogs({
    portal,
    logs,
    accounts,
    filters,
    period,
    account,
    events,
    branches,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const admin = portal === 'admin';
    // A partner sees a short log: when, account, Active / Inactive or the
    // bank / UPI details changed. Not who or why (client request 2026-11-19).
    const partner = portal === 'partner';
    const accountsRoutes = admin
        ? adminAccounts
        : partner
          ? partnerAccounts
          : branchAccounts;

    const query = (next: Partial<Filters & PeriodQuery>) =>
        Object.fromEntries(
            Object.entries({
                ...filters,
                ...('range' in next ? {} : periodQuery(period)),
                search,
                ...next,
            }).filter(
                ([, value]) =>
                    value !== null &&
                    value !== '' &&
                    !(Array.isArray(value) && value.length === 0),
            ),
        ) as Record<string, string | string[]>;

    const visit = (next: Partial<Filters & PeriodQuery>) =>
        router.get(
            accountsRoutes.logs.index({ query: query(next) }).url,
            {},
            { preserveState: true, replace: true },
        );

    useEffect(() => {
        if (search === filters.search) return;
        const timer = setTimeout(() => visit({ search }), 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const groups = groupByAccount(logs.data);
    // One account's log (its "Log" link): open; else closed until clicked.
    const [open, setOpen] = useState<Record<string, boolean>>({});
    const isOpen = (id: string) => open[id] ?? filters.account !== null;

    return (
        <>
            <Head title="Account log" />
            <PageHeader
                title="Account log"
                description={
                    partner
                        ? 'When your Bank & UPI accounts turned active or inactive, and changes to their bank or UPI details.'
                        : admin
                          ? 'Every change to branch Bank & UPI accounts: added, edited, verified, rejected, activated, paused, disabled and full numbers viewed, by branch users and PayGate staff. Entries can’t be changed or deleted.'
                          : 'Every change to your Bank & UPI accounts: added, edited, verified, rejected, activated, turned off and full numbers viewed, by your users and PayGate staff. Entries can’t be changed or deleted.'
                }
                actions={
                    <>
                        <Link
                            href={accountsRoutes.index().url}
                            className="inline-flex h-8 items-center gap-1.5 rounded-[7px] border border-ln bg-sf px-3 text-[13px] font-medium"
                        >
                            <ArrowLeft className="size-3.5" /> Accounts
                        </Link>
                        <a
                            href={
                                accountsRoutes.logs.export({ query: query({}) })
                                    .url
                            }
                            className="inline-flex h-8 items-center gap-1.5 rounded-[7px] border border-ln bg-sf px-3 text-[13px] font-medium"
                        >
                            <Download className="size-3.5" /> Export CSV
                        </a>
                    </>
                }
            />
            <Panel className="overflow-hidden">
                <PeriodFilter
                    period={period}
                    onChange={visit}
                    className="border-b border-ln2 px-3 py-2.5"
                />
                <div className="flex flex-wrap items-center gap-2 border-b border-ln2 px-3 py-2.5">
                    <SelectInput
                        aria-label="Event"
                        className="h-[30px] w-[180px] text-[12.5px]"
                        value={filters.event ?? ''}
                        onChange={(event) =>
                            visit({ event: event.target.value || null })
                        }
                    >
                        <option value="">All events</option>
                        {events.map((event) => (
                            <option key={event.value} value={event.value}>
                                {event.label}
                            </option>
                        ))}
                    </SelectInput>
                    {admin && (
                        <MultiSelect
                            noun="branches"
                            items={branches}
                            selected={filters.branches}
                            onChange={(ids) => visit({ branches: ids })}
                            className="h-[30px] w-[200px] flex-none rounded-[7px] text-[12.5px]"
                        />
                    )}
                    <label className="flex h-[30px] w-[280px] items-center gap-2 rounded-[7px] border border-ln px-2.5 text-tx3 focus-within:border-ac">
                        <Search className="size-3.5" />
                        <input
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={
                                partner
                                    ? 'Label, name, bank or last 4'
                                    : 'Label, name, bank, last 4, person or reason'
                            }
                            className="w-full bg-transparent text-[12.5px] text-tx outline-none placeholder:text-tx3"
                        />
                    </label>
                    {account && (
                        <button
                            type="button"
                            onClick={() => visit({ account: null })}
                            className="flex h-[30px] items-center gap-1.5 rounded-[7px] border border-ac px-2.5 text-[12.5px] text-ac"
                        >
                            {account.label}
                            <X className="size-3.5" />
                        </button>
                    )}
                    <div className="flex-1" />
                    <span className="text-xs text-tx3">
                        {accounts.total.toLocaleString('en-IN')}{' '}
                        {accounts.total === 1 ? 'account' : 'accounts'} ·{' '}
                        {logs.total.toLocaleString('en-IN')} entries · newest
                        first
                    </span>
                </div>
                {groups.length === 0 ? (
                    <EmptyState title="No account changes in this period" />
                ) : (
                    groups.map((group) => (
                        <AccountGroup
                            key={group.id}
                            group={group}
                            admin={admin}
                            partner={partner}
                            open={isOpen(group.id)}
                            onToggle={() =>
                                setOpen({
                                    ...open,
                                    [group.id]: !isOpen(group.id),
                                })
                            }
                            onOnly={
                                filters.account === null && group.account
                                    ? () => visit({ account: group.id })
                                    : null
                            }
                        />
                    ))
                )}
                {(accounts.prev_page_url || accounts.next_page_url) && (
                    <div className="flex justify-end gap-2 px-3 py-2.5 text-xs">
                        {accounts.prev_page_url && (
                            <Link
                                href={accounts.prev_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                ‹ Newer accounts
                            </Link>
                        )}
                        {accounts.next_page_url && (
                            <Link
                                href={accounts.next_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                Older accounts ›
                            </Link>
                        )}
                    </div>
                )}
            </Panel>
        </>
    );
}
