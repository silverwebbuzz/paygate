import { Head, useForm } from '@inertiajs/react';
import { Check, Clock, ShieldCheck, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { formatDateTime } from '@/lib/dates';
import { formatPaise } from '@/lib/money';
import { cn } from '@/lib/utils';
import withdraw from '@/routes/pay/withdraw';

type Props = {
    token: string;
    partner: { name: string };
    support: { phone: string | null };
    pages: { title: string; url: string }[];
    link: {
        reference: string;
        customer_name: string;
        amount: number;
        /** open · submitted · paid · failed · returned · expired · cancelled */
        state: string;
        expires_at: string;
        opened_at: string | null;
        sent_at: string | null;
        paid_at: string | null;
    };
    server_time: string;
};

/**
 * Withdrawal link (offline partners, client request 2026-12-02): the
 * customer enters the bank account or UPI ID to be paid to. Same look as
 * the payment page.
 */
export default function Withdraw(props: Props) {
    const { partner, link } = props;

    return (
        <div
            data-portal="partner"
            className="flex min-h-screen justify-center bg-[#f3f4f7] sm:py-8"
        >
            <Head title={`Withdrawal from ${partner.name}`} />
            <div className="flex w-full max-w-[420px] flex-col overflow-hidden bg-white text-[14px] text-[#0F172A] sm:rounded-[28px] sm:border sm:border-[#E4E7EC] sm:shadow-[0_30px_80px_rgba(15,23,42,.14)]">
                <header className="flex items-center gap-3 border-b border-[#EEF0F3] px-5 py-3.5">
                    <ShieldCheck className="size-7 flex-none text-[#047857]" />
                    <div className="min-w-0 flex-1">
                        <div className="text-[15px] font-semibold">
                            {partner.name}
                        </div>
                        <div className="text-xs text-[#64748B]">
                            Withdrawal · enter where to receive your money
                        </div>
                    </div>
                </header>

                {link.state === 'open' && <AmountCard {...props} />}

                <main className="flex flex-1 flex-col gap-3 px-5 py-4">
                    {link.state === 'open' && <DetailsForm {...props} />}
                    {link.state === 'submitted' && (
                        <Result
                            tone="pending"
                            title="Details received"
                            body={`Your withdrawal of ${formatPaise(link.amount)} is being paid. This usually takes a short time. You don’t need to keep this page open.`}
                            rows={[
                                ['Amount', formatPaise(link.amount)],
                                ['Reference', link.reference],
                                ['Sent on', formatDateTime(link.sent_at)],
                            ]}
                        />
                    )}
                    {link.state === 'paid' && (
                        <Result
                            tone="success"
                            title="Withdrawal paid"
                            body={`${formatPaise(link.amount)} has been sent to your account.`}
                            rows={[
                                ['Amount', formatPaise(link.amount)],
                                ['Reference', link.reference],
                                ['Paid on', formatDateTime(link.paid_at)],
                            ]}
                        />
                    )}
                    {['failed', 'returned', 'rejected'].includes(
                        link.state,
                    ) && (
                        <Result
                            tone="failed"
                            title="Withdrawal could not be paid"
                            body={`Please contact ${partner.name} with the reference below.`}
                            rows={[
                                ['Amount', formatPaise(link.amount)],
                                ['Reference', link.reference],
                            ]}
                        />
                    )}
                    {link.state === 'expired' && (
                        <Result
                            tone="expired"
                            title="Link expired"
                            body={`This link is no longer open. Ask ${partner.name} for a new link.`}
                            rows={[
                                ['Amount', formatPaise(link.amount)],
                                ['Reference', link.reference],
                            ]}
                        />
                    )}
                    {link.state === 'cancelled' && (
                        <Result
                            tone="expired"
                            title="Link cancelled"
                            body={`${partner.name} cancelled this link. Ask them for a new one if needed.`}
                            rows={[
                                ['Amount', formatPaise(link.amount)],
                                ['Reference', link.reference],
                            ]}
                        />
                    )}
                </main>

                <footer className="flex flex-col gap-1.5 border-t border-[#EEF0F3] px-5 py-3 text-[11.5px] text-[#64748B]">
                    <div className="flex justify-between">
                        <span className="font-mono">{link.reference}</span>
                        <span>
                            Secured by <b className="text-[#0F172A]">PayGate</b>
                        </span>
                    </div>
                    {(props.support.phone || props.pages.length > 0) && (
                        <div className="flex flex-wrap justify-between gap-x-3 gap-y-1">
                            <span>
                                {props.support.phone && 'Help: '}
                                {props.support.phone && (
                                    <a
                                        href={`tel:${props.support.phone}`}
                                        className="underline"
                                    >
                                        {props.support.phone}
                                    </a>
                                )}
                            </span>
                            <span className="flex gap-2">
                                {props.pages.map((page) => (
                                    <a
                                        key={page.url}
                                        href={page.url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="underline"
                                    >
                                        {page.title}
                                    </a>
                                ))}
                            </span>
                        </div>
                    )}
                </footer>
            </div>
        </div>
    );
}

/** Amount and the time left, by the server's clock; reloads at zero. */
function AmountCard({ link, server_time }: Props) {
    const [offset] = useState(
        () => new Date(server_time).getTime() - Date.now(),
    );
    const deadline = new Date(link.expires_at).getTime();
    const [now, setNow] = useState(() => Date.now() + offset);

    useEffect(() => {
        const timer = setInterval(() => {
            const current = Date.now() + offset;
            setNow(current);
            if (current >= deadline) {
                clearInterval(timer);
                window.location.reload();
            }
        }, 1000);

        return () => clearInterval(timer);
    }, [deadline, offset]);

    const left = Math.max(0, Math.floor((deadline - now) / 1000));
    const urgent = left < 120;

    return (
        <div className="mx-5 mt-4 rounded-[14px] border border-[#EEF0F3] bg-[#F8FAFC] px-4 py-3">
            <div className="text-xs text-[#64748B]">You will receive</div>
            <div className="mt-0.5 text-[30px] leading-tight font-bold tracking-[-.02em]">
                {formatPaise(link.amount)}
            </div>
            <div className="mt-1.5 flex items-center justify-between text-xs text-[#475569]">
                <span>{link.customer_name}</span>
                <span
                    className={cn(
                        'inline-flex items-center gap-1 font-semibold',
                        urgent ? 'text-[#B91C1C]' : 'text-ac',
                    )}
                >
                    <Clock className="size-3.5" />
                    {Math.floor(left / 60)}:{String(left % 60).padStart(2, '0')}
                </span>
            </div>
        </div>
    );
}

function DetailsForm({ token }: Props) {
    const form = useForm({
        type: 'bank' as 'bank' | 'upi',
        name: '',
        account_number: '',
        account_number_confirmation: '',
        ifsc: '',
        bank_name: '',
        upi_id: '',
    });
    const errors = form.errors as Partial<Record<string, string>>;
    const { data, setData } = form;

    return (
        <form
            className="flex flex-col gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                form.post(withdraw.submit(token).url, { preserveScroll: true });
            }}
        >
            <div className="text-[13px] font-semibold">
                Where should we send the money?
            </div>
            <div className="grid grid-cols-2 gap-2">
                {(
                    [
                        ['bank', 'Bank account'],
                        ['upi', 'UPI ID'],
                    ] as const
                ).map(([value, label]) => (
                    <button
                        key={value}
                        type="button"
                        onClick={() => setData('type', value)}
                        className={cn(
                            'h-11 rounded-xl border text-[13.5px] font-semibold',
                            data.type === value
                                ? 'border-ac bg-[#EEF2FF] text-ac'
                                : 'border-[#E4E7EC] text-[#475569]',
                        )}
                    >
                        {label}
                    </button>
                ))}
            </div>

            <Input
                label="Account holder name"
                value={data.name}
                error={errors.name}
                onChange={(value) => setData('name', value)}
                autoComplete="name"
            />
            {data.type === 'bank' ? (
                <>
                    <Input
                        label="Account number"
                        value={data.account_number}
                        error={errors.account_number}
                        inputMode="numeric"
                        onChange={(value) =>
                            setData('account_number', value.replace(/\D/g, ''))
                        }
                    />
                    <Input
                        label="Account number again"
                        value={data.account_number_confirmation}
                        error={errors.account_number_confirmation}
                        inputMode="numeric"
                        onChange={(value) =>
                            setData(
                                'account_number_confirmation',
                                value.replace(/\D/g, ''),
                            )
                        }
                    />
                    <Input
                        label="IFSC code"
                        value={data.ifsc}
                        error={errors.ifsc}
                        className="font-mono uppercase"
                        onChange={(value) =>
                            setData('ifsc', value.toUpperCase().trim())
                        }
                    />
                    <Input
                        label="Bank name (optional)"
                        value={data.bank_name}
                        error={errors.bank_name}
                        onChange={(value) => setData('bank_name', value)}
                    />
                </>
            ) : (
                <Input
                    label="UPI ID"
                    value={data.upi_id}
                    error={errors.upi_id}
                    placeholder="name@bank"
                    onChange={(value) => setData('upi_id', value.trim())}
                />
            )}

            {(errors.link || errors.type) && (
                <div className="rounded-xl border border-[#FECACA] bg-[#FEF2F2] px-3 py-2.5 text-[12.5px] text-[#B91C1C]">
                    {errors.link ?? errors.type}
                </div>
            )}

            <div className="rounded-xl bg-[#F8FAFC] px-3 py-2.5 text-[12.5px] leading-relaxed text-[#475569]">
                Check the details carefully. Money sent to a wrong account can’t
                be taken back. You can send the details only once.
            </div>

            <button
                type="submit"
                disabled={form.processing}
                className="grid h-12 w-full place-items-center rounded-xl bg-brand text-[15px] font-semibold text-white disabled:opacity-60"
            >
                {form.processing ? 'Sending…' : 'Send details'}
            </button>
        </form>
    );
}

function Input({
    label,
    value,
    error,
    onChange,
    className,
    ...rest
}: {
    label: string;
    value: string;
    error?: string;
    onChange: (value: string) => void;
    className?: string;
    inputMode?: 'numeric' | 'text';
    placeholder?: string;
    autoComplete?: string;
}) {
    return (
        <label className="flex flex-col gap-1">
            <span className="text-xs font-medium text-[#475569]">{label}</span>
            <input
                value={value}
                onChange={(event) => onChange(event.target.value)}
                className={cn(
                    'h-11 rounded-xl border px-3 text-[14px] outline-none focus:border-ac',
                    error ? 'border-[#B91C1C]' : 'border-[#E4E7EC]',
                    className,
                )}
                {...rest}
            />
            {error && <span className="text-xs text-[#B91C1C]">{error}</span>}
        </label>
    );
}

const TONES = {
    pending: {
        style: 'bg-[#F5F3FF] text-[#6D28D9] ring-[#DDD6FE]',
        icon: <Clock className="size-7" />,
    },
    success: {
        style: 'bg-[#ECFDF5] text-[#047857] ring-[#A7F3D0]',
        icon: <Check className="size-7" />,
    },
    failed: {
        style: 'bg-[#FEF2F2] text-[#B91C1C] ring-[#FECACA]',
        icon: <X className="size-7" />,
    },
    expired: {
        style: 'bg-[#FFFBEB] text-[#B45309] ring-[#FDE68A]',
        icon: <Clock className="size-7" />,
    },
};

function Result({
    tone,
    title,
    body,
    rows,
}: {
    tone: keyof typeof TONES;
    title: string;
    body: ReactNode;
    rows: [string, string][];
}) {
    return (
        <div className="flex flex-col items-center gap-3 py-4 text-center">
            <div
                className={cn(
                    'grid size-16 place-items-center rounded-full ring-[3px]',
                    TONES[tone].style,
                )}
            >
                {TONES[tone].icon}
            </div>
            <div className="text-lg font-semibold">{title}</div>
            <p className="text-[13px] leading-relaxed text-[#475569]">{body}</p>
            <div className="mt-1 w-full overflow-hidden rounded-[14px] border border-[#EEF0F3] text-left">
                {rows.map(([label, value]) => (
                    <div
                        key={label}
                        className="flex justify-between gap-3 border-b border-[#EEF0F3] px-3.5 py-2.5 text-[13px] last:border-b-0"
                    >
                        <span className="text-[#64748B]">{label}</span>
                        <span className="font-medium break-all">{value}</span>
                    </div>
                ))}
            </div>
        </div>
    );
}
