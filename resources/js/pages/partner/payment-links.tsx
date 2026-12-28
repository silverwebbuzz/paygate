import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Check, Copy, Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { PgButton } from '@/components/pg/button';
import { ConfirmDialog } from '@/components/pg/confirm-dialog';
import { DataTable, Panel } from '@/components/pg/data-table';
import { EmptyState } from '@/components/pg/empty-state';
import { Field, TextInput } from '@/components/pg/field';
import { ViewTabs } from '@/components/pg/filter-bar';
import { LiveIndicator, PageHeader } from '@/components/pg/page-header';
import { Segmented } from '@/components/pg/segmented';
import { StatusBadge } from '@/components/pg/status-badge';
import { useAutoRefresh } from '@/hooks/use-auto-refresh';
import { formatDateTime } from '@/lib/dates';
import { formatLimit, formatPaise } from '@/lib/money';
import paymentLinks from '@/routes/partner/payment-links';

type Direction = 'payin' | 'payout';

type LinkRow = {
    id: string;
    reference: string;
    customer_name: string;
    customer_mobile: string | null;
    amount: number;
    /** open · submitted · paid · expired · cancelled · rejected · failed · returned… */
    state: string;
    /** Only while the customer can still use it. */
    url: string | null;
    transaction: string | null;
    expires_at: string | null;
    created_at: string;
    created_by: string | null;
};

type Props = {
    direction: Direction;
    filters: { search: string; state: string | null };
    links: {
        data: LinkRow[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    tabs: Direction[];
    limits: Record<
        Direction,
        { min: number | null; max: number | null; enabled: boolean }
    >;
    link_minutes: number;
    pay_minutes: number;
    can: Record<Direction, boolean>;
};

type Created = {
    reference: string;
    url: string | null;
    customer_name: string;
    amount: number;
};

const NAMES: Record<Direction, string> = {
    payin: 'Deposit',
    payout: 'Withdrawal',
};

/** How each state shows (StatusBadge colour key and the words). */
const STATES: Record<string, [string, string]> = {
    open: ['awaiting_payment', 'Not used yet'],
    submitted: ['payment_submitted', 'In progress'],
    paid: ['success', 'Paid'],
    expired: ['expired', 'Expired'],
    cancelled: ['cancelled', 'Cancelled'],
    rejected: ['rejected', 'Declined'],
    failed: ['failed', 'Failed'],
    returned: ['returned', 'Returned'],
};

/**
 * Payment Links (offline partners, client request 2026-12-02): make a
 * deposit or withdrawal link for a customer, copy it and send it yourself
 * (WhatsApp, SMS…). "My links" shows what happened to each one.
 */
export default function PaymentLinks(props: Props) {
    const { direction, filters, links, tabs } = props;
    const flashLink =
        (usePage().flash as { created_link?: Created }).created_link ?? null;
    const [search, setSearch] = useState(filters.search);
    const [cancelling, setCancelling] = useState<LinkRow | null>(null);
    const [processing, setProcessing] = useState(false);

    // The new link's box stays on screen: later refreshes carry no flash
    // data and must not clear it.
    const [created, setCreated] = useState(flashLink);
    useEffect(() => {
        if (flashLink) setCreated(flashLink);
    }, [flashLink]);

    // "My links" shows a payment as soon as it happens (client request
    // 2026-12-28).
    useAutoRefresh(['links']);

    const visit = (next: Partial<Props['filters'] & { direction: string }>) =>
        router.get(
            paymentLinks.index({
                query: Object.fromEntries(
                    Object.entries({
                        direction,
                        ...filters,
                        search,
                        ...next,
                    }).filter(([, v]) => v),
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

    return (
        <>
            <Head title="Payment Links" />
            <PageHeader
                title="Payment Links"
                eyebrow={
                    <LiveIndicator>Live · refreshes every 5 s</LiveIndicator>
                }
                description="Make a link for your customer, copy it and send it to them (WhatsApp, SMS…). The customer opens it and pays, or enters where to receive a withdrawal."
                actions={
                    tabs.length > 1 ? (
                        <Segmented
                            options={tabs.map((tab) => ({
                                value: tab,
                                label: NAMES[tab],
                            }))}
                            value={direction}
                            onChange={(value) =>
                                visit({
                                    direction: value,
                                    search: '',
                                    state: null,
                                })
                            }
                        />
                    ) : undefined
                }
            />

            {created && <CreatedLink link={created} />}

            <NewLinkForm key={direction} {...props} />

            <Panel className="overflow-hidden">
                <div className="flex items-center justify-between border-b border-ln2 px-3.5 pt-3 pb-1 text-[13.5px] font-semibold">
                    My {NAMES[direction].toLowerCase()} links
                </div>
                <ViewTabs
                    views={[
                        { key: 'all', label: 'All' },
                        { key: 'open', label: 'Not used yet' },
                        { key: 'submitted', label: 'In progress' },
                        { key: 'paid', label: 'Paid' },
                        { key: 'expired', label: 'Expired' },
                        { key: 'cancelled', label: 'Cancelled' },
                    ]}
                    active={filters.state ?? 'all'}
                    onChange={(key) =>
                        visit({ state: key === 'all' ? null : key })
                    }
                />
                <div className="flex items-center gap-2 border-b border-ln2 px-3 py-2.5">
                    <label className="flex h-[30px] w-[300px] items-center gap-2 rounded-[7px] border border-ln px-2.5 text-tx3 focus-within:border-ac">
                        <Search className="size-3.5" />
                        <input
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Customer name, mobile or link ID"
                            className="w-full bg-transparent text-[12.5px] text-tx outline-none placeholder:text-tx3"
                        />
                    </label>
                    <div className="flex-1" />
                    <span className="text-xs text-tx3">
                        {links.total} links
                    </span>
                </div>
                <DataTable
                    columns={[
                        {
                            key: 'created',
                            header: 'Made on',
                            cell: (l: LinkRow) => (
                                <div className="text-xs whitespace-nowrap">
                                    {formatDateTime(l.created_at)}
                                    {l.created_by && (
                                        <div className="text-[11px] text-tx3">
                                            by {l.created_by}
                                        </div>
                                    )}
                                </div>
                            ),
                        },
                        {
                            key: 'customer',
                            header: 'Customer',
                            cell: (l: LinkRow) => (
                                <div>
                                    <div className="font-medium">
                                        {l.customer_name}
                                    </div>
                                    {l.customer_mobile && (
                                        <div className="font-mono text-[11px] text-tx3">
                                            {l.customer_mobile}
                                        </div>
                                    )}
                                </div>
                            ),
                        },
                        {
                            key: 'amount',
                            header: 'Amount',
                            align: 'right',
                            cell: (l: LinkRow) => (
                                <span className="font-medium">
                                    {formatPaise(l.amount)}
                                </span>
                            ),
                        },
                        {
                            key: 'state',
                            header: 'Status',
                            cell: (l: LinkRow) => {
                                const [status, label] = STATES[l.state] ?? [
                                    l.state,
                                    l.state,
                                ];

                                return (
                                    <div>
                                        <StatusBadge
                                            status={status}
                                            label={label}
                                        />
                                        {l.state === 'open' && l.expires_at && (
                                            <div className="mt-0.5 text-[11px] text-tx3">
                                                Open till{' '}
                                                {formatDateTime(l.expires_at)}
                                            </div>
                                        )}
                                    </div>
                                );
                            },
                        },
                        {
                            key: 'ref',
                            header: 'Link ID',
                            cell: (l: LinkRow) => (
                                <div className="font-mono text-xs">
                                    {l.reference}
                                    {l.transaction && (
                                        <div className="text-[11px] text-tx3">
                                            {l.transaction}
                                        </div>
                                    )}
                                </div>
                            ),
                        },
                        {
                            key: 'actions',
                            header: '',
                            align: 'right',
                            cell: (l: LinkRow) =>
                                l.url ? (
                                    <div className="flex justify-end gap-1.5">
                                        <CopyButton value={l.url} />
                                        {props.can[direction] && (
                                            <PgButton
                                                onClick={() => setCancelling(l)}
                                            >
                                                Cancel
                                            </PgButton>
                                        )}
                                    </div>
                                ) : null,
                        },
                    ]}
                    rows={links.data}
                    rowKey={(l) => l.id}
                    empty={
                        <EmptyState
                            title="No links yet"
                            description="Links you make appear here."
                        />
                    }
                />
                {(links.prev_page_url || links.next_page_url) && (
                    <div className="flex justify-end gap-2 px-3 py-2.5 text-xs">
                        {links.prev_page_url && (
                            <Link
                                href={links.prev_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                Newer
                            </Link>
                        )}
                        {links.next_page_url && (
                            <Link
                                href={links.next_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                Older
                            </Link>
                        )}
                    </div>
                )}
            </Panel>

            <ConfirmDialog
                open={cancelling !== null}
                onOpenChange={(open) => !open && setCancelling(null)}
                title="Cancel this link?"
                description={
                    cancelling
                        ? `${cancelling.customer_name} · ${formatPaise(cancelling.amount)}. The customer can’t use this link any more.`
                        : undefined
                }
                confirmLabel="Cancel link"
                tone="danger"
                processing={processing}
                onConfirm={() => {
                    if (!cancelling) return;
                    router.post(
                        paymentLinks.cancel(cancelling.id).url,
                        {},
                        {
                            preserveScroll: true,
                            onStart: () => setProcessing(true),
                            onFinish: () => {
                                setProcessing(false);
                                setCancelling(null);
                            },
                        },
                    );
                }}
            />
        </>
    );
}

function NewLinkForm({
    direction,
    limits,
    can,
    link_minutes,
    pay_minutes,
}: Props) {
    const form = useForm({
        direction,
        customer_name: '',
        customer_mobile: '',
        amount: '',
    });
    const errors = form.errors as Partial<Record<string, string>>;
    const limit = limits[direction];

    if (!can[direction]) {
        return (
            <Panel className="mb-4 px-4 py-3 text-[13px] text-tx2">
                {limit.enabled
                    ? `You don’t have permission to make ${NAMES[direction].toLowerCase()} links.`
                    : `${NAMES[direction]}s are not enabled for your account. Contact the admin.`}
            </Panel>
        );
    }

    return (
        <Panel className="mb-4 px-4 py-3.5">
            <div className="mb-2.5 text-[13.5px] font-semibold">
                New {NAMES[direction].toLowerCase()} link
            </div>
            <form
                className="grid items-start gap-3 sm:grid-cols-[1fr_1fr_1fr_auto]"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(paymentLinks.store().url, {
                        preserveScroll: true,
                        onSuccess: () => form.reset(),
                    });
                }}
            >
                <Field
                    label="Customer name"
                    required
                    error={errors.customer_name}
                >
                    <TextInput
                        required
                        maxLength={255}
                        value={form.data.customer_name}
                        invalid={!!errors.customer_name}
                        onChange={(event) =>
                            form.setData('customer_name', event.target.value)
                        }
                    />
                </Field>
                <Field
                    label="Mobile number"
                    hint="Optional."
                    error={errors.customer_mobile}
                >
                    <TextInput
                        inputMode="tel"
                        maxLength={20}
                        value={form.data.customer_mobile}
                        invalid={!!errors.customer_mobile}
                        onChange={(event) =>
                            form.setData('customer_mobile', event.target.value)
                        }
                    />
                </Field>
                <Field
                    label="Amount"
                    required
                    hint={`${formatLimit(limit.min)} to ${formatLimit(limit.max)}`}
                    error={errors.amount}
                >
                    <div className="relative">
                        <span className="absolute top-1/2 left-3 -translate-y-1/2 text-sm text-tx3">
                            ₹
                        </span>
                        <TextInput
                            required
                            inputMode="decimal"
                            pattern="\d{1,9}(\.\d{1,2})?"
                            className="pl-7"
                            value={form.data.amount}
                            invalid={!!errors.amount}
                            onChange={(event) =>
                                form.setData(
                                    'amount',
                                    event.target.value.replace(/[,₹\s]/g, ''),
                                )
                            }
                        />
                    </div>
                </Field>
                <PgButton
                    type="submit"
                    variant="primary"
                    disabled={form.processing}
                    className="mt-[22px] h-9"
                >
                    Make link
                </PgButton>
            </form>
            <p className="mt-2 text-xs text-tx3">
                The link stays open for {link_minutes} minutes. Once the
                customer opens it, they have {pay_minutes} minutes
                {direction === 'payin'
                    ? ' to pay'
                    : ' to enter their bank or UPI details'}
                . Each link can be used once.
            </p>
        </Panel>
    );
}

/** The link just made, ready to copy. */
function CreatedLink({ link }: { link: Created }) {
    return (
        <Panel className="mb-4 flex flex-wrap items-center gap-3 border-ok/40 bg-okb/40 px-4 py-3">
            <div className="min-w-0 flex-1">
                <div className="text-[13px] font-semibold">
                    Link ready for {link.customer_name} ·{' '}
                    {formatPaise(link.amount)}
                </div>
                <div className="truncate font-mono text-xs text-tx2">
                    {link.url}
                </div>
            </div>
            {link.url && <CopyButton value={link.url} primary />}
        </Panel>
    );
}

function CopyButton({ value, primary }: { value: string; primary?: boolean }) {
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(value);
        } catch {
            // Older browsers or a page not on https: copy the old way.
            const area = document.createElement('textarea');
            area.value = value;
            document.body.appendChild(area);
            area.select();
            document.execCommand('copy');
            area.remove();
        }
        setCopied(true);
        setTimeout(() => setCopied(false), 2000);
    };

    return (
        <PgButton variant={primary ? 'primary' : 'secondary'} onClick={copy}>
            {copied ? (
                <Check className="size-3.5" />
            ) : (
                <Copy className="size-3.5" />
            )}
            {copied ? 'Copied' : 'Copy link'}
        </PgButton>
    );
}
