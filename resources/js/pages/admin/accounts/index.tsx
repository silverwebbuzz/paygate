import { Head, Link, router } from '@inertiajs/react';
import { History, Plus, Search, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { AccountActions } from '@/components/pg/account-actions';
import {
    AccountFormDialog,
    accountTypeLabel,
} from '@/components/pg/account-form-dialog';
import type { AccountRow } from '@/components/pg/account-form-dialog';
import { AccountTable } from '@/components/pg/account-table';
import type { AccountVerification } from '@/components/pg/account-table';
import { PgButton } from '@/components/pg/button';
import { Panel } from '@/components/pg/data-table';
import { KeyValues } from '@/components/pg/drawer';
import { TextInput } from '@/components/pg/field';
import { ViewTabs } from '@/components/pg/filter-bar';
import { FormDialog } from '@/components/pg/form-dialog';
import { FigureGrid, FigureTile } from '@/components/pg/kpi-card';
import { MultiSelect } from '@/components/pg/multi-select';
import { PageHeader } from '@/components/pg/page-header';
import { PauseHelp } from '@/components/pg/pause-dialog';
import { formatLimit } from '@/lib/money';
import accountsRoutes from '@/routes/admin/accounts';

type Branch = { id: string; code: string; name: string };

type Props = {
    accounts: { data: AccountRow[]; total: number };
    filters: { status: string | null; branches: string[]; search: string };
    counts: Record<string, number>;
    branches: Branch[];
    reveal?: {
        id: string;
        account_number: string | null;
        upi_id: string | null;
    } | null;
    can: { create: boolean; verify: boolean };
};

const TABS = [
    ['all', 'All'],
    ['pending', 'Pending'],
    ['verified', 'Verified'],
    ['unverified', 'Unverified'],
    ['active', 'Active'],
    ['inactive', 'Inactive'],
] as const;

export default function AdminAccounts({
    accounts,
    filters,
    counts,
    branches,
    reveal,
    can,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [editing, setEditing] = useState<AccountRow | 'new' | null>(null);
    const [reviewing, setReviewing] = useState<AccountRow | null>(null);
    const deleted = filters.status === 'deleted';

    // Live page: new branch accounts and their usage show up without a
    // reload. Paused while a form or review is open or the tab is hidden.
    useEffect(() => {
        if (editing || reviewing) return;
        const timer = setInterval(() => {
            if (document.visibilityState === 'visible') {
                router.reload({ only: ['accounts', 'counts'] });
            }
        }, 5000);

        return () => clearInterval(timer);
    }, [editing, reviewing]);

    const visit = (next: Partial<Props['filters']>) => {
        const query = Object.fromEntries(
            Object.entries({ ...filters, search, ...next }).filter(
                ([, value]) =>
                    value !== null &&
                    value !== '' &&
                    !(Array.isArray(value) && value.length === 0),
            ),
        );
        router.get(
            accountsRoutes.index({ query }).url,
            {},
            { preserveState: true, replace: true },
        );
    };

    useEffect(() => {
        // Search starts at 3 characters; fewer (or empty) shows all again.
        const term = search.trim().length >= 3 ? search : '';
        if (term === filters.search) return;
        const timer = setTimeout(() => visit({ search: term }), 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    return (
        <>
            <Head title="Bank & UPI Accounts" />

            <PageHeader
                title="Bank & UPI Accounts"
                description="Collection accounts of every branch. Set verification to verified, pending or unverified. Switch an account on only after it is verified. Only an active, verified account receives customers."
                actions={
                    <>
                        <Link
                            href={accountsRoutes.logs.index().url}
                            className="inline-flex h-8 items-center gap-1.5 rounded-[7px] border border-ln bg-sf px-3 text-[13px] font-medium"
                        >
                            <History className="size-3.5" /> Account log
                        </Link>
                        {can.create && (
                            <PgButton
                                variant="primary"
                                onClick={() => setEditing('new')}
                            >
                                <Plus className="size-4" /> Add account
                            </PgButton>
                        )}
                    </>
                }
            />

            <FigureGrid>
                <FigureTile
                    label="Active"
                    color="green"
                    count={counts.active ?? 0}
                />
                <FigureTile
                    label="Verified"
                    color="green"
                    count={counts.verified ?? 0}
                />
                <FigureTile
                    label="Pending"
                    color="orange"
                    count={counts.pending ?? 0}
                />
                <FigureTile
                    label="Unverified"
                    color="blue"
                    count={counts.unverified ?? 0}
                />
            </FigureGrid>

            {!deleted && <PauseHelp />}

            <Panel className="overflow-hidden">
                <div className="flex items-center border-b border-ln2">
                    <ViewTabs
                        className="min-w-0 flex-1 border-b-0"
                        views={TABS.map(([key, label]) => ({
                            key,
                            label,
                            count: counts[key] ?? 0,
                        }))}
                        active={filters.status ?? 'all'}
                        onChange={(key) =>
                            visit({ status: key === 'all' ? null : key })
                        }
                    />
                    {/* Deleted accounts are kept apart from every other view. */}
                    <button
                        type="button"
                        onClick={() =>
                            visit({ status: deleted ? null : 'deleted' })
                        }
                        className={
                            'mr-3 flex h-7 flex-none items-center gap-1.5 rounded-[7px] border px-2.5 text-[12.5px] font-medium ' +
                            (deleted
                                ? 'border-er bg-er text-white'
                                : 'border-er/40 bg-er/5 text-er hover:bg-er/10')
                        }
                    >
                        <Trash2 className="size-3.5" /> Deleted
                        <span
                            className={
                                'rounded-[5px] px-1.5 py-px text-[11px] ' +
                                (deleted ? 'bg-white/20' : 'bg-er/10')
                            }
                        >
                            {counts.deleted ?? 0}
                        </span>
                    </button>
                </div>
                <div className="flex flex-wrap items-center gap-2 border-b border-ln2 px-3 py-2.5">
                    <label className="flex h-[30px] w-[320px] items-center gap-2 rounded-[7px] border border-ln px-2.5 text-tx3 focus-within:border-ac">
                        <Search className="size-3.5" />
                        <input
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Type 3+ letters: name, bank, IFSC, UPI, branch, number"
                            className="w-full bg-transparent text-[12.5px] text-tx outline-none placeholder:text-tx3"
                        />
                    </label>
                    <MultiSelect
                        noun="branches"
                        items={branches}
                        selected={filters.branches}
                        onChange={(ids) => visit({ branches: ids })}
                        className="h-[30px] w-[220px] flex-none rounded-[7px] text-[12.5px]"
                    />
                    <div className="flex-1" />
                    <span className="text-xs text-tx3">
                        {accounts.total} accounts
                    </span>
                </div>
                <AccountTable
                    accounts={accounts.data}
                    showBranch
                    detailed
                    onVerification={(account, verification) =>
                        setVerification(account, verification)
                    }
                    onActive={(account, active) => setActive(account, active)}
                    empty={
                        deleted
                            ? 'No deleted accounts.'
                            : 'Branches add their accounts in the branch portal; you can also add one here.'
                    }
                    actions={(account) => (
                        <>
                            {account.can.verify && (
                                <PgButton
                                    variant="primary"
                                    className="h-7 text-xs"
                                    onClick={() => {
                                        setReviewing(account);
                                        router.reload({
                                            only: ['reveal'],
                                            data: { reveal: account.id },
                                        });
                                    }}
                                >
                                    Review
                                </PgButton>
                            )}
                            <AccountActions
                                account={account}
                                hideStatus
                                statusUrl={
                                    accountsRoutes.status(account.id).url
                                }
                                pauseUrl={accountsRoutes.pause(account.id).url}
                                deleteUrl={
                                    accountsRoutes.destroy(account.id).url
                                }
                                onEdit={() => setEditing(account)}
                            />
                            <Link
                                href={
                                    accountsRoutes.logs.index({
                                        query: { account: account.id },
                                    }).url
                                }
                                className="inline-flex h-7 items-center rounded-[7px] border border-ln bg-sf px-3 text-xs font-medium"
                            >
                                Log
                            </Link>
                        </>
                    )}
                />
            </Panel>

            {editing !== null && (
                <AccountFormDialog
                    account={editing === 'new' ? undefined : editing}
                    branches={editing === 'new' ? branches : undefined}
                    url={
                        editing === 'new'
                            ? accountsRoutes.store().url
                            : accountsRoutes.update(editing.id).url
                    }
                    method={editing === 'new' ? 'post' : 'put'}
                    onClose={() => setEditing(null)}
                />
            )}

            {reviewing && (
                <ReviewDialog
                    account={reviewing}
                    numbers={
                        reveal && reveal.id === reviewing.id ? reveal : null
                    }
                    onClose={() => setReviewing(null)}
                />
            )}
        </>
    );
}

function setVerification(
    account: AccountRow,
    verification: AccountVerification,
) {
    if (verification === account.verification) {
        return;
    }

    router.put(
        accountsRoutes.verification(account.id).url,
        { verification },
        { preserveScroll: true },
    );
}

function setActive(account: AccountRow, active: boolean) {
    router.put(
        accountsRoutes.status(account.id).url,
        { status: active ? 'active' : 'inactive' },
        { preserveScroll: true },
    );
}

function ReviewDialog({
    account,
    numbers,
    onClose,
}: {
    account: AccountRow;
    numbers: { account_number: string | null; upi_id: string | null } | null;
    onClose: () => void;
}) {
    const [rejecting, setRejecting] = useState(false);
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | undefined>();
    const [processing, setProcessing] = useState(false);

    const options = {
        preserveScroll: true,
        onStart: () => setProcessing(true),
        onFinish: () => setProcessing(false),
        onSuccess: onClose,
        onError: (errors: Record<string, string>) =>
            setError(Object.values(errors)[0]),
    };

    return (
        <FormDialog
            open
            width={560}
            onOpenChange={(open) => !open && onClose()}
            title={`Verify ${account.label}`}
            description={`${account.branch?.name}. Check these details against the branch's bank documents before approving.`}
            submitLabel={rejecting ? 'Reject account' : 'Approve'}
            processing={processing || (rejecting && reason.trim() === '')}
            onSubmit={() =>
                rejecting
                    ? router.post(
                          accountsRoutes.reject(account.id).url,
                          { reason },
                          options,
                      )
                    : router.post(
                          accountsRoutes.approve(account.id).url,
                          {},
                          options,
                      )
            }
        >
            <KeyValues
                items={[
                    {
                        label: 'Type',
                        value: accountTypeLabel(account.account_type),
                    },
                    {
                        label: 'Bank',
                        value: account.is_bank_enabled
                            ? account.bank_name
                            : null,
                    },
                    {
                        label: 'IFSC',
                        value: account.is_bank_enabled ? account.ifsc : null,
                        mono: true,
                    },
                    {
                        label: 'Account holder (bank)',
                        value: account.is_bank_enabled ? account.holder : null,
                    },
                    {
                        label: 'Account number',
                        value: account.is_bank_enabled
                            ? numbers
                                ? numbers.account_number
                                : 'Loading…'
                            : null,
                        mono: true,
                    },
                    {
                        label: 'UPI ID',
                        value: account.is_upi_enabled
                            ? numbers
                                ? numbers.upi_id
                                : 'Loading…'
                            : null,
                        mono: true,
                    },
                    {
                        label: 'UPI name',
                        value: account.is_upi_enabled
                            ? account.upi_display_name
                            : null,
                    },
                    {
                        label: 'Per payment',
                        value: `${formatLimit(account.min_amount)} – ${formatLimit(account.max_amount)}`,
                    },
                    {
                        label: 'Daily limit',
                        value: formatLimit(account.daily_amount_limit),
                    },
                ]}
            />
            <p className="text-xs text-tx3">
                Viewing the full numbers is recorded in the audit log.
            </p>
            <label className="flex items-center gap-2 text-[13px]">
                <input
                    type="checkbox"
                    className="size-4 accent-ac"
                    checked={rejecting}
                    onChange={(event) => setRejecting(event.target.checked)}
                />
                The details don’t match: reject this account
            </label>
            {rejecting && (
                <TextInput
                    autoFocus
                    placeholder="Reason, shown to the branch (e.g. IFSC doesn't match the passbook)"
                    value={reason}
                    onChange={(event) => setReason(event.target.value)}
                />
            )}
            {error && <p className="text-xs text-er">{error}</p>}
        </FormDialog>
    );
}
