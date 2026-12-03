import { router, useForm } from '@inertiajs/react';
import { Check, Copy, Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { PgButton } from '@/components/pg/button';
import { Panel, ViewDetails } from '@/components/pg/data-table';
import { EmptyState } from '@/components/pg/empty-state';
import { Field, SelectInput, TextInput } from '@/components/pg/field';
import { FormDialog } from '@/components/pg/form-dialog';
import { LiveIndicator } from '@/components/pg/page-header';
import { PaymentHubHeader } from '@/components/pg/payment-hub';
import {
    OlderOpenBanner,
    PeriodFilter,
    periodQuery,
} from '@/components/pg/period-filter';
import type { OlderOpen, PeriodValue } from '@/components/pg/period-filter';
import { StatusBadge } from '@/components/pg/status-badge';
import { TransactionDrawer } from '@/components/pg/transaction-drawer';
import type { TxnDetail, TxnRow } from '@/components/pg/transaction-drawer';
import { TxnFilters } from '@/components/pg/txn-filters';
import type { TxnFilterValues } from '@/components/pg/txn-filters';
import { useClipboard } from '@/hooks/use-clipboard';
import { formatDateTime, formatRelative } from '@/lib/dates';
import { formatPaise } from '@/lib/money';
import type { HubProps } from '@/lib/payment-hub';
import { TONE_CLASSES } from '@/lib/status';
import { cn } from '@/lib/utils';
import adminPayouts from '@/routes/admin/payouts';
import branchPayouts from '@/routes/branch/payouts';
import type { UserType } from '@/types';
import { cleanUtr } from '@/lib/utr';

type Tab = 'to_pay' | 'paying' | 'paid' | 'failed';

type PayTo = {
    type: 'bank' | 'upi';
    name: string;
    account_number: string | null;
    ifsc: string | null;
    bank_name: string | null;
    upi_id: string | null;
};

type Row = TxnRow & { pay_to: PayTo | null };

type Props = {
    portal: UserType;
    hub: HubProps;
    tab: Tab;
    tabs: Record<Tab, { count: number; amount: number }>;
    items: {
        data: Row[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: TxnFilterValues & { search: string };
    partners: { id: string; code: string; name: string }[];
    branch_options: { id: string; code: string; name: string }[];
    /** Every tab: Paid / Failed by decision time, the rest by creation time. */
    period: PeriodValue;
    /** Open payouts of this tab created before the period (banner). */
    older?: OlderOpen;
    reasons: Record<string, string>;
    /** Loaded when Admin opens "Move" (?move=<id>). */
    move_options?: MoveOption[];
    selected: string | null;
    detail?: TxnDetail | null;
};

const TAB_INFO: Record<
    Tab,
    { label: string; icon: string; tone: keyof typeof TONE_CLASSES }
> = {
    to_pay: { label: 'To pay', icon: '◷', tone: 'wn' },
    paying: { label: 'Being paid', icon: '→', tone: 'in' },
    paid: { label: 'Paid today', icon: '✓', tone: 'ok' },
    failed: { label: 'Failed today', icon: '✕', tone: 'er' },
};

type Dialog = null | { kind: 'complete' | 'fail' | 'reassign'; payout: Row };

/** A branch in the Move dialog; blockers say why it can't take the payout. */
type MoveOption = {
    id: string;
    code: string;
    name: string;
    mapped: boolean;
    blockers: string[];
};

/**
 * Manual Payout: the branch pays each customer from its bank, then records
 * the transfer UTR (or that it couldn't pay). Admin sees all branches and
 * can move a waiting payout.
 */
export default function Payouts(props: Props) {
    const { portal, tab, tabs, items, filters, period } = props;
    const routes = portal === 'admin' ? adminPayouts : branchPayouts;
    const [search, setSearch] = useState(filters.search);
    const [openId, setOpenId] = useState<string | null>(props.selected);
    const [dialog, setDialog] = useState<Dialog>(null);
    const open = items.data.find((row) => row.id === openId) ?? null;

    const visit = (
        next: Record<string, string | string[] | null | undefined>,
    ) =>
        router.get(
            routes.index({
                query: Object.fromEntries(
                    Object.entries({
                        tab,
                        ...filters,
                        ...('range' in next ? {} : periodQuery(period)),
                        search,
                        ...next,
                    }).filter(([, v]) => (Array.isArray(v) ? v.length > 0 : v)),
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

    useEffect(() => {
        if (tab !== 'to_pay' && tab !== 'paying') return;
        const timer = setInterval(
            () => router.reload({ only: ['items', 'tabs', 'hub'] }),
            20000,
        );

        return () => clearInterval(timer);
    }, [tab]);

    const openPayout = (id: string) => {
        setOpenId(id);
        router.reload({ only: ['detail', 'selected'], data: { txn: id } });
    };

    const actions = (payout: Row) =>
        payout.can.process &&
        ['assigned', 'processing'].includes(payout.status) && (
            <div
                className="flex flex-wrap gap-1.5"
                onClick={(event) => event.stopPropagation()}
            >
                {/* Once money has left the bank it can't move or fail. */}
                {portal === 'admin' && !payout.paid_amount && (
                    <PgButton
                        className="h-7 text-xs"
                        onClick={() => {
                            setDialog({ kind: 'reassign', payout });
                            router.reload({
                                only: ['move_options'],
                                data: { move: payout.id },
                            });
                        }}
                    >
                        Move
                    </PgButton>
                )}
                {!payout.paid_amount && (
                    <PgButton
                        variant="danger"
                        className="h-7 text-xs"
                        onClick={() => setDialog({ kind: 'fail', payout })}
                    >
                        Can’t pay
                    </PgButton>
                )}
                {payout.status === 'assigned' && (
                    <PgButton
                        className="h-7 text-xs"
                        onClick={() =>
                            router.post(
                                routes.start(payout.id).url,
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        Start
                    </PgButton>
                )}
                <PgButton
                    variant="primary"
                    className="h-7 text-xs"
                    onClick={() => setDialog({ kind: 'complete', payout })}
                >
                    {(payout.paid_amount ?? 0) > 0
                        ? 'Record next transfer'
                        : 'Record transfer'}
                </PgButton>
            </div>
        );

    return (
        <>
            <PaymentHubHeader
                hub={props.hub}
                view="queue"
                live={tab === 'to_pay' || tab === 'paying'}
                description="Pay each customer from your bank, then record the transfer: UTR, date and proof. You may pay in parts (record each transfer); it completes when they add up. If you can’t pay, mark it so the partner can retry."
                eyebrow={
                    (tab === 'to_pay' || tab === 'paying') && (
                        <LiveIndicator>
                            Live · refreshes every 20 s
                        </LiveIndicator>
                    )
                }
            />

            <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
                {(Object.keys(TAB_INFO) as Tab[]).map((key) => (
                    <button
                        key={key}
                        type="button"
                        onClick={() => visit({ tab: key })}
                        className={cn(
                            'flex flex-col gap-1 rounded-[10px] border bg-sf px-3.5 py-3 text-left',
                            key === tab
                                ? 'border-ac shadow-[0_0_0_3px_var(--color-acs)]'
                                : 'border-ln hover:border-ac',
                        )}
                    >
                        <span className="flex items-center gap-1.5 text-xs text-tx2">
                            <span
                                className={cn(
                                    'grid size-5 place-items-center rounded text-[10px]',
                                    TONE_CLASSES[TAB_INFO[key].tone],
                                )}
                            >
                                {TAB_INFO[key].icon}
                            </span>
                            {period.range === 'today'
                                ? TAB_INFO[key].label
                                : TAB_INFO[key].label.replace(' today', '')}
                        </span>
                        <span className="text-lg font-semibold">
                            {tabs[key].count}
                        </span>
                        <span className="text-xs text-tx3">
                            {formatPaise(tabs[key].amount, 0)}
                        </span>
                    </button>
                ))}
            </div>

            <Panel className="px-3 py-2.5">
                <PeriodFilter period={period} onChange={visit} />
                <p className="mt-1.5 text-[11.5px] text-tx3">
                    The period applies to Paid and Failed by decision time, and
                    to the other tabs by creation time.
                </p>
                <div className="mt-2 empty:hidden">
                    <OlderOpenBanner
                        older={props.older}
                        noun={['payout', 'payouts']}
                        onShow={visit}
                    />
                </div>
            </Panel>

            <Panel className="flex flex-wrap items-center gap-2 px-3 py-2.5">
                <label className="flex h-[30px] w-[300px] items-center gap-2 rounded-[7px] border border-ln px-2.5 text-tx3 focus-within:border-ac">
                    <Search className="size-3.5" />
                    <input
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Payout id, order id, UTR or customer"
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
                    {items.total}{' '}
                    {tab === 'to_pay'
                        ? 'waiting · newest first'
                        : '· newest first'}
                </span>
            </Panel>

            {items.data.length === 0 ? (
                <Panel>
                    <EmptyState
                        title={
                            tab === 'to_pay'
                                ? 'Nothing to pay right now'
                                : 'Nothing here'
                        }
                        description={
                            tab === 'to_pay'
                                ? 'New withdrawals appear here as soon as partners request them.'
                                : undefined
                        }
                    />
                </Panel>
            ) : (
                <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    {items.data.map((payout) => (
                        <div
                            key={payout.id}
                            className="flex flex-col gap-3 rounded-[12px] border border-ln bg-sf p-4 hover:border-ac"
                        >
                            <div className="flex items-start gap-2.5">
                                <div className="min-w-0 flex-1">
                                    <div className="truncate font-medium">
                                        {payout.partner?.name}
                                    </div>
                                    <div className="truncate text-xs text-tx3">
                                        {portal === 'admin' &&
                                            `${payout.branch?.name ?? '—'} · `}
                                        <span className="font-mono">
                                            {payout.reference}
                                        </span>{' '}
                                        · {formatDateTime(payout.created_at)} (
                                        {formatRelative(payout.created_at)})
                                    </div>
                                </div>
                                <div className="flex flex-col items-end gap-1">
                                    <StatusBadge status={payout.status} />
                                    <ViewDetails
                                        onClick={() => openPayout(payout.id)}
                                    />
                                </div>
                            </div>
                            <div className="text-[24px] font-semibold tracking-[-.02em]">
                                {formatPaise(payout.amount)}
                            </div>
                            {payout.pay_to ? (
                                <div
                                    className="overflow-hidden rounded-lg border border-ln"
                                    onClick={(event) => event.stopPropagation()}
                                >
                                    <CopyLine
                                        label="Pay to"
                                        value={payout.pay_to.name}
                                    />
                                    {payout.pay_to.type === 'bank' ? (
                                        <>
                                            <CopyLine
                                                label="Account number"
                                                value={
                                                    payout.pay_to
                                                        .account_number ?? ''
                                                }
                                                mono
                                            />
                                            <CopyLine
                                                label="IFSC"
                                                value={payout.pay_to.ifsc ?? ''}
                                                mono
                                            />
                                            {payout.pay_to.bank_name && (
                                                <CopyLine
                                                    label="Bank"
                                                    value={
                                                        payout.pay_to.bank_name
                                                    }
                                                    copy={false}
                                                />
                                            )}
                                        </>
                                    ) : (
                                        <CopyLine
                                            label="UPI ID"
                                            value={payout.pay_to.upi_id ?? ''}
                                            mono
                                        />
                                    )}
                                    <CopyLine
                                        label="Amount"
                                        value={formatPaise(payout.amount)}
                                        copyValue={(
                                            payout.amount / 100
                                        ).toFixed(2)}
                                    />
                                </div>
                            ) : (
                                <div className="text-xs text-tx3">
                                    {payout.beneficiary?.name} ·{' '}
                                    <span className="font-mono">
                                        {payout.beneficiary?.masked}
                                    </span>
                                    {payout.bank_utr && (
                                        <div>
                                            UTR{' '}
                                            <span className="font-mono">
                                                {payout.bank_utr}
                                            </span>
                                            {(payout.payments?.length ?? 0) >
                                                1 &&
                                                ` + ${(payout.payments?.length ?? 1) - 1} more transfer(s)`}{' '}
                                            ·{' '}
                                            {formatDateTime(payout.decided_at)}
                                        </div>
                                    )}
                                    {payout.status === 'failed' && (
                                        <div className="text-er">
                                            {payout.reason_code?.replaceAll(
                                                '_',
                                                ' ',
                                            )}
                                            {payout.note && ` — ${payout.note}`}
                                        </div>
                                    )}
                                </div>
                            )}
                            {payout.status === 'processing' &&
                                (payout.paid_amount ?? 0) > 0 && (
                                    <div className="rounded-md bg-inb px-2.5 py-1.5 text-xs text-in">
                                        Paid{' '}
                                        <b>
                                            {formatPaise(
                                                payout.paid_amount ?? 0,
                                            )}
                                        </b>{' '}
                                        in {payout.payments?.length ?? 0}{' '}
                                        transfer(s) ·{' '}
                                        <b>
                                            {formatPaise(
                                                payout.amount -
                                                    (payout.paid_amount ?? 0),
                                            )}
                                        </b>{' '}
                                        left to pay
                                    </div>
                                )}
                            <div className="flex items-center justify-between gap-2 border-t border-ln2 pt-3">
                                <span className="text-xs font-medium text-ac">
                                    History ›
                                </span>
                                {actions(payout)}
                            </div>
                        </div>
                    ))}
                </div>
            )}

            {(items.prev_page_url || items.next_page_url) && (
                <div className="flex justify-end gap-2">
                    {items.prev_page_url && (
                        <PgButton
                            onClick={() => router.visit(items.prev_page_url!)}
                        >
                            ‹ Previous
                        </PgButton>
                    )}
                    {items.next_page_url && (
                        <PgButton
                            onClick={() => router.visit(items.next_page_url!)}
                        >
                            Next ›
                        </PgButton>
                    )}
                </div>
            )}

            {open && (
                <TransactionDrawer
                    txn={open}
                    detail={
                        props.detail && props.detail.id === open.id
                            ? props.detail
                            : null
                    }
                    portal={portal}
                    onClose={() => setOpenId(null)}
                    actions={actions(open)}
                />
            )}

            {dialog?.kind === 'complete' && (
                <CompleteDialog
                    payout={dialog.payout}
                    url={routes.complete(dialog.payout.id).url}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog?.kind === 'fail' && (
                <FailDialog
                    payout={dialog.payout}
                    reasons={props.reasons}
                    url={routes.fail(dialog.payout.id).url}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog?.kind === 'reassign' && (
                <ReassignDialog
                    payout={dialog.payout}
                    options={props.move_options}
                    url={adminPayouts.reassign(dialog.payout.id).url}
                    onClose={() => setDialog(null)}
                />
            )}
        </>
    );
}

function CopyLine({
    label,
    value,
    copyValue,
    mono,
    copy = true,
}: {
    label: string;
    value: string;
    copyValue?: string;
    mono?: boolean;
    copy?: boolean;
}) {
    const [copied, doCopy] = useClipboard();
    const target = copyValue ?? value;

    return (
        <div className="flex items-center gap-2 border-b border-ln2 px-3 py-1.5 last:border-b-0">
            <div className="min-w-0 flex-1">
                <div className="text-[11px] text-tx3">{label}</div>
                <div
                    className={cn(
                        'truncate text-[13px] font-medium',
                        mono && 'font-mono',
                    )}
                >
                    {value}
                </div>
            </div>
            {copy && (
                <button
                    type="button"
                    onClick={() => doCopy(target)}
                    className="grid size-7 place-items-center rounded-md border border-ln text-tx3 hover:text-tx"
                    title={`Copy ${label.toLowerCase()}`}
                >
                    {copied === target ? (
                        <Check className="size-3.5 text-ok" />
                    ) : (
                        <Copy className="size-3.5" />
                    )}
                </button>
            )}
        </div>
    );
}

/** Today's date and time in India, for a datetime-local input. */
function nowIndia(): string {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Kolkata',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(new Date());
    const get = (type: string) =>
        parts.find((part) => part.type === type)?.value ?? '';

    return `${get('year')}-${get('month')}-${get('day')}T${get('hour')}:${get('minute')}`;
}

/**
 * Record one bank transfer: all of the payout, or a part of it (the rest
 * can follow hours or days later). Each needs its UTR, date and proof.
 */
function CompleteDialog({
    payout,
    url,
    onClose,
}: {
    payout: Row;
    url: string;
    onClose: () => void;
}) {
    const paid = payout.paid_amount ?? 0;
    const left = payout.amount - paid;
    const form = useForm<{
        amount: string;
        bank_utr: string;
        paid_at: string;
        proof: File | null;
        note: string;
    }>({
        amount: (left / 100).toFixed(2).replace(/\.00$/, ''),
        bank_utr: '',
        paid_at: nowIndia(),
        proof: null,
        note: '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <FormDialog
            open
            width={500}
            onOpenChange={(open) => !open && onClose()}
            title={
                paid > 0
                    ? `Record another transfer for ${payout.reference}`
                    : `Record the transfer for ${payout.reference}`
            }
            description={`To ${payout.pay_to?.name ?? payout.beneficiary?.name}. Only after the money has left your bank. Paid in parts? Record each transfer as you send it; the payout is complete when they add up to ${formatPaise(payout.amount)}.`}
            submitLabel={form.processing ? 'Saving…' : 'Record transfer'}
            processing={form.processing}
            onSubmit={() =>
                form.post(url, {
                    forceFormData: true,
                    preserveScroll: true,
                    onSuccess: onClose,
                })
            }
        >
            {paid > 0 && (
                <div className="rounded-lg bg-sf2 px-3 py-2 text-[12.5px]">
                    Already paid <b>{formatPaise(paid)}</b> in{' '}
                    {payout.payments?.length ?? 0} transfer(s) ·{' '}
                    <b>{formatPaise(left)}</b> left
                </div>
            )}
            {(errors.status || errors.commission) && (
                <p className="text-xs text-er">
                    {errors.status ?? errors.commission}
                </p>
            )}
            <Field
                label="Amount sent in this transfer (₹)"
                required
                error={errors.amount}
                hint={`Up to ${formatPaise(left)}. Lower it if you are paying in parts.`}
            >
                <TextInput
                    inputMode="decimal"
                    required
                    value={form.data.amount}
                    onChange={(event) =>
                        form.setData('amount', event.target.value)
                    }
                />
            </Field>
            <Field
                label="Transfer UTR (from your bank)"
                required
                error={errors.bank_utr}
            >
                <TextInput
                    autoCapitalize="characters"
                    autoFocus
                    required
                    className="font-mono"
                    value={form.data.bank_utr}
                    onChange={(event) =>
                        form.setData('bank_utr', cleanUtr(event.target.value))
                    }
                />
            </Field>
            <Field label="When it was sent" required error={errors.paid_at}>
                <TextInput
                    type="datetime-local"
                    required
                    value={form.data.paid_at}
                    onChange={(event) =>
                        form.setData('paid_at', event.target.value)
                    }
                />
            </Field>
            <Field
                label="Proof of the transfer (image or PDF)"
                required
                error={errors.proof}
                hint="The partner sees this proof, so crop out anything that isn’t the transfer."
            >
                <input
                    type="file"
                    required
                    accept=".jpg,.jpeg,.png,.webp,.pdf"
                    onChange={(event) =>
                        form.setData('proof', event.target.files?.[0] ?? null)
                    }
                    className="text-[13px] file:mr-3 file:h-8 file:rounded-[7px] file:border file:border-ln file:bg-sf file:px-3 file:text-[13px] file:font-medium"
                />
            </Field>
            <Field label="Note (optional)" error={errors.note}>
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

function FailDialog({
    payout,
    reasons,
    url,
    onClose,
}: {
    payout: Row;
    reasons: Record<string, string>;
    url: string;
    onClose: () => void;
}) {
    const form = useForm({ reason_code: '', note: '' });
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <FormDialog
            open
            onOpenChange={(open) => !open && onClose()}
            title={`Can’t pay ${payout.reference}?`}
            description="The payout fails, the partner’s balance hold is released and the partner is told, so they can send a new request."
            submitLabel="Mark failed"
            processing={form.processing}
            onSubmit={() =>
                form.post(url, { preserveScroll: true, onSuccess: onClose })
            }
        >
            <Field label="Reason" error={errors.reason_code ?? errors.status}>
                <SelectInput
                    required
                    value={form.data.reason_code}
                    onChange={(event) =>
                        form.setData('reason_code', event.target.value)
                    }
                >
                    <option value="">Choose…</option>
                    {Object.entries(reasons).map(([code, label]) => (
                        <option key={code} value={code}>
                            {label}
                        </option>
                    ))}
                </SelectInput>
            </Field>
            <Field
                label={
                    form.data.reason_code === 'other'
                        ? 'Details (required)'
                        : 'Details (optional)'
                }
                error={errors.note}
            >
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

function ReassignDialog({
    payout,
    options,
    url,
    onClose,
}: {
    payout: Row;
    options?: MoveOption[];
    url: string;
    onClose: () => void;
}) {
    const form = useForm({ branch_id: '', reason: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const ready = options?.filter((branch) => branch.blockers.length === 0);
    const blocked = options?.filter((branch) => branch.blockers.length > 0);

    return (
        <FormDialog
            open
            onOpenChange={(open) => !open && onClose()}
            title={`Move ${payout.reference} to another branch?`}
            description={`Now with ${payout.branch?.name}. You can move it to any active branch, even one not mapped to ${payout.partner?.name}. Daily limits and amount ranges are skipped. The hold moves with it and the payout waits in the new branch's "To pay" list.`}
            submitLabel="Move payout"
            processing={form.processing}
            onSubmit={() =>
                form.post(url, { preserveScroll: true, onSuccess: onClose })
            }
        >
            <Field label="Branch" error={errors.branch_id ?? errors.status}>
                <SelectInput
                    required
                    value={form.data.branch_id}
                    disabled={!options}
                    onChange={(event) =>
                        form.setData('branch_id', event.target.value)
                    }
                >
                    <option value="">
                        {!options
                            ? 'Loading…'
                            : ready && ready.length > 0
                              ? 'Choose…'
                              : 'No branch can take it now'}
                    </option>
                    {ready?.map((branch) => (
                        <option key={branch.id} value={branch.id}>
                            {branch.name}
                            {branch.mapped ? '' : ' (not mapped)'}
                        </option>
                    ))}
                    {blocked && blocked.length > 0 && (
                        <optgroup label="Can't take it now">
                            {blocked.map((branch) => (
                                <option key={branch.id} value="" disabled>
                                    {branch.name}
                                </option>
                            ))}
                        </optgroup>
                    )}
                </SelectInput>
            </Field>
            {blocked && blocked.length > 0 && (
                <div className="rounded-md bg-sf2 px-3 py-2 text-xs text-tx2">
                    <p className="mb-1 font-medium text-tx">
                        Can't take it now:
                    </p>
                    <ul className="list-disc space-y-0.5 pl-4">
                        {blocked.map((branch) => (
                            <li key={branch.id}>
                                <b>{branch.name}</b>:{' '}
                                {branch.blockers.join('; ')}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            <Field label="Reason (kept in the audit log)" error={errors.reason}>
                <TextInput
                    required
                    value={form.data.reason}
                    onChange={(event) =>
                        form.setData('reason', event.target.value)
                    }
                />
            </Field>
        </FormDialog>
    );
}
