import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { formatDateTime } from '@/lib/dates';
import { formatLimit, formatPaise } from '@/lib/money';
import { cn } from '@/lib/utils';
import { accountTypeLabel } from './account-form-dialog';
import type { AccountRow } from './account-form-dialog';
import { DataTable } from './data-table';
import type { Column } from './data-table';
import { EmptyState } from './empty-state';
import { SelectInput } from './field';
import { StatusBadge } from './status-badge';

export type AccountVerification = AccountRow['verification'];

export function AccountTable({
    accounts,
    showBranch,
    showVerification = true,
    showLimits = true,
    detailed = false,
    onVerification,
    onActive,
    actions,
    empty,
}: {
    accounts: AccountRow[];
    showBranch: boolean;
    showVerification?: boolean;
    /** Partners don't see deposit limits (client request 2026-11-14). */
    showLimits?: boolean;
    detailed?: boolean;
    onVerification?: (
        account: AccountRow,
        verification: AccountVerification,
    ) => void;
    onActive?: (account: AccountRow, active: boolean) => void;
    actions?: (account: AccountRow) => ReactNode;
    empty: ReactNode;
}) {
    const columns = detailed
        ? detailedColumns(
              showBranch,
              showVerification,
              onVerification,
              onActive,
              actions,
          ).filter((column) => showLimits || column.key !== 'limits')
        : compactColumns(showBranch, actions ?? (() => null));

    return (
        <DataTable
            columns={columns}
            rows={accounts}
            rowKey={(a) => a.id}
            empty={<EmptyState title="No accounts yet" description={empty} />}
        />
    );
}

function compactColumns(
    showBranch: boolean,
    actions: (account: AccountRow) => ReactNode,
): Column<AccountRow>[] {
    return [
        {
            key: 'account',
            header: 'Account',
            className: 'min-w-[180px]',
            cell: (a) => <div className="font-medium">{a.label}</div>,
        },
        {
            key: 'bank',
            header: 'Bank · Number · IFSC',
            className: 'whitespace-nowrap',
            cell: (a) =>
                hasBank(a) ? (
                    <div>
                        <div>
                            {a.bank_name}
                            {!a.is_bank_enabled && <DisabledTag />}
                        </div>
                        {a.holder && (
                            <div className="text-xs text-tx2">{a.holder}</div>
                        )}
                        <div className="font-mono text-xs text-tx3">
                            {a.account_number} · {a.ifsc}
                        </div>
                    </div>
                ) : (
                    <span className="text-tx3">—</span>
                ),
        },
        {
            key: 'upi',
            header: 'UPI',
            cell: (a) =>
                hasUpi(a) ? (
                    <div>
                        <div className="font-mono text-xs">
                            {a.upi_id}
                            {!a.is_upi_enabled && <DisabledTag />}
                        </div>
                        {a.upi_display_name && (
                            <div className="text-xs text-tx2">
                                {a.upi_display_name}
                            </div>
                        )}
                    </div>
                ) : (
                    <span className="text-tx3">—</span>
                ),
        },
        ...(showBranch
            ? [
                  {
                      key: 'branch',
                      header: 'Branch',
                      cell: (a: AccountRow) => (
                          <span className="rounded-md bg-sf2 px-2 py-0.5 text-xs">
                              {a.branch?.name}
                          </span>
                      ),
                  },
              ]
            : []),
        {
            key: 'per_txn',
            header: 'Per payment',
            cell: (a) => (
                <span className="text-xs whitespace-nowrap">
                    {a.min_amount === null && a.max_amount === null
                        ? 'Any amount'
                        : `${formatLimit(a.min_amount)} – ${formatLimit(a.max_amount)}`}
                </span>
            ),
        },
        {
            key: 'usage',
            header: 'Used today / daily limit',
            cell: (a) => <Usage account={a} />,
        },
        {
            key: 'methods',
            header: 'Methods',
            cell: (a) => (
                <div className="flex flex-wrap gap-1">
                    <Methods account={a} />
                </div>
            ),
        },
        {
            key: 'status',
            header: 'Status',
            cell: (a) => <StatusCell account={a} />,
        },
        {
            key: 'actions',
            header: '',
            align: 'right',
            cell: (a) => (
                <div className="flex justify-end gap-1.5">{actions(a)}</div>
            ),
        },
    ];
}

function detailedColumns(
    showBranch: boolean,
    showVerification: boolean,
    onVerification:
        | ((account: AccountRow, verification: AccountVerification) => void)
        | undefined,
    onActive: ((account: AccountRow, active: boolean) => void) | undefined,
    actions: ((account: AccountRow) => ReactNode) | undefined,
): Column<AccountRow>[] {
    const top = { valign: 'top' as const };

    return [
        {
            ...top,
            key: 'account',
            header: 'Account',
            className: 'min-w-[180px]',
            cell: (a) => (
                <div className="flex items-start gap-2.5">
                    <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand text-sm font-semibold text-white">
                        {(a.bank_name || a.label)
                            .trim()
                            .charAt(0)
                            .toUpperCase()}
                    </span>
                    <div className="min-w-0 font-semibold">{a.label}</div>
                </div>
            ),
        },
        ...(showBranch
            ? [
                  {
                      ...top,
                      key: 'branch',
                      header: 'Branch',
                      className: 'whitespace-nowrap',
                      cell: (a: AccountRow) => (
                          <div className="font-medium">{a.branch?.name}</div>
                      ),
                  },
              ]
            : []),
        {
            ...top,
            key: 'limits',
            header: 'Deposit limits',
            className: 'min-w-[148px]',
            cell: (a) => (
                <div className="space-y-1">
                    <Limit label="Minimum" value={formatLimit(a.min_amount)} />
                    <Limit label="Maximum" value={formatLimit(a.max_amount)} />
                    <Limit
                        label="Per day"
                        value={formatLimit(a.daily_amount_limit)}
                    />
                    <Limit
                        label="Count"
                        value={
                            a.daily_count_limit === null
                                ? 'Any'
                                : String(a.daily_count_limit)
                        }
                    />
                    <div className="pt-1 text-[11px] text-tx3">
                        Used today {formatPaise(a.used_today.amount, 0)} ·{' '}
                        {a.used_today.count} · {a.max_open_sessions} open
                    </div>
                </div>
            ),
        },
        {
            ...top,
            key: 'details',
            header: 'Bank/UPI details',
            className: 'min-w-[240px]',
            cell: (a) => (
                <div className="rounded-lg border border-ln2 bg-sf2 px-3 py-2">
                    {hasBank(a) && (
                        <div>
                            <div className="text-xs font-medium">
                                {a.bank_name}
                                {!a.is_bank_enabled && <DisabledTag />}
                            </div>
                            <div className="font-mono text-sm font-semibold tracking-wide">
                                {a.account_number}
                            </div>
                            <div className="mt-1.5 flex flex-wrap gap-1">
                                {a.holder && (
                                    <Mark
                                        label="Holder"
                                        value={a.holder}
                                        tone="ok"
                                    />
                                )}
                                {a.ifsc && (
                                    <Mark
                                        label="IFSC"
                                        value={a.ifsc}
                                        tone="in"
                                        mono
                                    />
                                )}
                            </div>
                        </div>
                    )}
                    {a.upi_id && (
                        <div
                            className={cn(
                                'flex flex-wrap items-center gap-1',
                                hasBank(a) && 'mt-2 border-t border-ln2 pt-2',
                            )}
                        >
                            <Mark
                                label="UPI"
                                value={a.upi_id}
                                tone="brand"
                                mono
                            />
                            {a.upi_display_name && (
                                <Mark
                                    label="UPI name"
                                    value={a.upi_display_name}
                                    tone="ok"
                                />
                            )}
                            {a.upi_code && (
                                <Mark
                                    label="UPI code"
                                    value={a.upi_code}
                                    tone="nt"
                                    mono
                                />
                            )}
                            {!a.is_upi_enabled && <DisabledTag />}
                        </div>
                    )}
                    <div className="mt-2 flex flex-wrap gap-1">
                        <Methods account={a} />
                    </div>
                </div>
            ),
        },
        ...(showVerification
            ? [
                  {
                      ...top,
                      key: 'verification',
                      header: 'Verification',
                      cell: (a: AccountRow) => (
                          <Verification account={a} onChange={onVerification} />
                      ),
                  },
              ]
            : []),
        {
            ...top,
            key: 'status',
            header: 'Status',
            cell: (a) => <StatusCell account={a} onActive={onActive} />,
        },
        ...(actions
            ? [
                  {
                      ...top,
                      key: 'actions',
                      header: '',
                      align: 'right' as const,
                      cell: (a: AccountRow) => (
                          <div className="flex min-w-[230px] flex-wrap justify-end gap-1.5">
                              {actions(a)}
                          </div>
                      ),
                  },
              ]
            : []),
    ];
}

/**
 * Bank or UPI details that were added but are switched off still show,
 * with a red "Disabled" tag (client request 2026-12-07). Nothing shows
 * when they were never added.
 */
function hasBank(account: AccountRow): boolean {
    return Boolean(account.bank_name || account.account_number);
}

function hasUpi(account: AccountRow): boolean {
    return Boolean(account.upi_id);
}

function DisabledTag() {
    return (
        <span className="ml-1.5 inline-block rounded-[5px] bg-er/10 px-1.5 py-px align-middle text-[11px] font-semibold text-er">
            Disabled
        </span>
    );
}

/**
 * Partner page (UX-76): an account switched off in the last 7 days, red
 * "Inactive" (the same word Admin and the branch see, client request
 * 2026-12-11) with the time, so a slip for it can be checked.
 */
function InactiveSince({ at }: { at: string }) {
    return (
        <div>
            <span className="inline-flex items-center gap-1.5 rounded-[5px] bg-er/10 px-2 py-0.5 text-xs font-semibold text-er">
                <span className="size-1.5 rounded-full bg-er" />
                Inactive
            </span>
            <div className="mt-1 text-[11px] whitespace-nowrap text-tx3">
                Since {formatDateTime(at)}
            </div>
        </div>
    );
}

const VERIFICATION_OPTIONS = [
    ['verified', 'Verified'],
    ['pending', 'Pending'],
    ['unverified', 'Unverified'],
] as const;

function StatusCell({
    account,
    onActive,
}: {
    account: AccountRow;
    onActive?: (account: AccountRow, active: boolean) => void;
}) {
    return (
        <div className="flex flex-col items-start gap-1">
            {onActive && account.can.update ? (
                <StatusSwitch account={account} onActive={onActive} />
            ) : (
                <>
                    {account.inactive_since ? (
                        <InactiveSince at={account.inactive_since} />
                    ) : (
                        <StatusBadge status={account.status} />
                    )}
                    {account.verification === 'unverified' &&
                        account.rejected_reason && (
                            <div className="max-w-[180px] text-[11px] text-er">
                                {account.rejected_reason}
                            </div>
                        )}
                </>
            )}
            <PausedTag until={account.paused_until} />
        </div>
    );
}

function StatusSwitch({
    account,
    onActive,
}: {
    account: AccountRow;
    onActive: (account: AccountRow, active: boolean) => void;
}) {
    const active = account.status === 'active';
    const locked = !active && account.verification !== 'verified';

    return (
        <button
            type="button"
            role="switch"
            aria-checked={active}
            aria-label={`${account.label} is ${active ? 'active' : 'inactive'}`}
            disabled={locked}
            title={
                locked
                    ? 'Verify the account before making it active.'
                    : undefined
            }
            onClick={() => onActive(account, !active)}
            className={cn(
                'inline-flex items-center gap-2 text-xs font-medium',
                locked ? 'cursor-not-allowed opacity-60' : 'cursor-pointer',
            )}
        >
            <span
                className={cn(
                    'relative h-5 w-9 flex-none rounded-full transition-colors',
                    active ? 'bg-ac' : 'bg-ln',
                )}
            >
                <span
                    className={cn(
                        'absolute top-0.5 size-4 rounded-full bg-white shadow transition-[left]',
                        active ? 'left-[18px]' : 'left-0.5',
                    )}
                />
            </span>
            {active ? 'Active' : <span className="text-er">Inactive</span>}
        </button>
    );
}

/**
 * Orange "Paused – 7:42 left" tag (UX-73). Counts down every second and
 * disappears when the pause ends (the account then takes customers again).
 */
export function PausedTag({ until }: { until: string | null }) {
    const left = useSecondsLeft(until);

    if (left <= 0) {
        return null;
    }

    const minutes = Math.floor(left / 60);
    const seconds = String(left % 60).padStart(2, '0');

    return (
        <span
            className="inline-block rounded-[5px] bg-wnb px-1.5 py-px text-[11px] font-semibold whitespace-nowrap text-wn"
            title="Customers are not sent to this account until the time ends. Manual Entry still works."
        >
            Paused – {minutes}:{seconds} left
        </span>
    );
}

function useSecondsLeft(until: string | null): number {
    const end = until ? new Date(until).getTime() : 0;
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        if (!end) return;
        const timer = setInterval(() => setNow(Date.now()), 1000);

        return () => clearInterval(timer);
    }, [end]);

    return end ? Math.max(0, Math.ceil((end - now) / 1000)) : 0;
}

function Verification({
    account,
    onChange,
}: {
    account: AccountRow;
    onChange?: (account: AccountRow, verification: AccountVerification) => void;
}) {
    if (onChange && account.can.set_verification) {
        return (
            <SelectInput
                aria-label={`Verification for ${account.label}`}
                className="h-8 w-[140px] text-xs"
                value={account.verification}
                onChange={(event) =>
                    onChange(account, event.target.value as AccountVerification)
                }
            >
                {VERIFICATION_OPTIONS.map(([value, label]) => (
                    <option key={value} value={value}>
                        {label}
                    </option>
                ))}
            </SelectInput>
        );
    }

    return <StatusBadge status={account.verification} />;
}

function Mark({
    label,
    value,
    tone,
    mono = false,
}: {
    label: string;
    value: string;
    tone: 'in' | 'brand' | 'ok' | 'nt';
    mono?: boolean;
}) {
    const toneClass = {
        in: 'bg-inb text-in',
        brand: 'bg-acs text-ac',
        ok: 'bg-okb text-ok',
        nt: 'bg-sf text-tx2',
    }[tone];

    return (
        <span
            className={cn(
                'inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[11px] font-semibold',
                toneClass,
            )}
        >
            <span className="tracking-wide uppercase opacity-80">{label}</span>
            <span className={cn('font-medium text-tx', mono && 'font-mono')}>
                {value}
            </span>
        </span>
    );
}

function Limit({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex items-baseline justify-between gap-3 text-xs">
            <span className="text-tx3">{label}</span>
            <span className="font-semibold tabular-nums">{value}</span>
        </div>
    );
}

function Usage({ account }: { account: AccountRow }) {
    const limit = account.daily_amount_limit;
    const used = account.used_today.amount;

    if (limit === null) {
        return (
            <div className="text-xs">
                <b className="font-semibold">{formatPaise(used, 0)}</b>
                <span className="text-tx3"> · no daily limit</span>
            </div>
        );
    }

    const percent = Math.min(100, Math.round((used / limit) * 100));

    return (
        <div className="w-[150px] text-xs">
            <div className="flex justify-between">
                <b className="font-semibold">{formatPaise(used, 0)}</b>
                <span className="text-tx3">{formatPaise(limit, 0)}</span>
            </div>
            <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-sf2">
                <div
                    className={cn(
                        'h-full rounded-full',
                        percent >= 100
                            ? 'bg-er'
                            : percent > 75
                              ? 'bg-wn'
                              : 'bg-ok',
                    )}
                    style={{ width: `${percent}%` }}
                />
            </div>
            <div className="mt-0.5 text-[11px] text-tx3">
                {percent >= 100
                    ? 'Limit reached · resets 00:00 IST'
                    : `${formatPaise(limit - used, 0)} remaining`}
            </div>
        </div>
    );
}

/** Same colours as the Type boxes in the add form: Bank blue, UPI green, Both purple. */
const TYPE_TAG: Record<AccountRow['account_type'], string> = {
    bank: 'border-in bg-inb text-in',
    upi: 'border-ok bg-okb text-ok',
    both: 'border-pu bg-pub text-pu',
};

/**
 * The account's type (UX-81), then only the methods that type has: an
 * "Only Bank" account shows no crossed-out UPI.
 */
function Methods({ account: a }: { account: AccountRow }) {
    const bank = a.account_type !== 'upi';
    const upi = a.account_type !== 'bank';

    return (
        <>
            <span
                className={cn(
                    'rounded-[5px] border px-1.5 py-px text-[11px] font-semibold',
                    TYPE_TAG[a.account_type],
                )}
            >
                {accountTypeLabel(a.account_type)}
            </span>
            {bank && <Method on={a.is_bank_enabled}>Bank</Method>}
            {upi && <Method on={a.is_upi_enabled}>UPI</Method>}
            {upi && <Method on={a.is_qr_enabled}>QR</Method>}
        </>
    );
}

function Method({ on, children }: { on: boolean; children: ReactNode }) {
    return (
        <span
            className={cn(
                'rounded-[5px] border border-ln px-1.5 py-px text-[11px]',
                on
                    ? 'border-ln bg-sf font-medium text-tx'
                    : 'text-tx3 line-through opacity-60',
            )}
        >
            {children}
        </span>
    );
}
