import {
    ArrowDownLeft,
    ArrowUpRight,
    Building2,
    Check,
    CheckCheck,
    Code2,
    FileText,
    KeyRound,
    Landmark,
    Link2,
    MessageCircleQuestion,
    QrCode,
    ShieldCheck,
    Smartphone,
    Store,
    Webhook,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';

/**
 * Small drawn pictures for the public home page: mini app mockups in the brand
 * colours. Drawn in code so they stay sharp and need no image files. Every
 * name, number and reference in them is made up.
 */

const GRAD = 'bg-linear-135 from-[#e0287d] via-[#8e2479] to-[#3e1264]';

/** The soft pink panel each picture sits on. */
export function ArtFrame({
    children,
    className = '',
}: {
    children: ReactNode;
    className?: string;
}) {
    return (
        <div
            aria-hidden
            className={`relative flex h-44 items-center justify-center overflow-hidden rounded-xl bg-linear-to-br from-[#fff3f9] via-[#fbeef8] to-[#f1e6fb] ${className}`}
        >
            <div className="pointer-events-none absolute inset-0 bg-[radial-gradient(#8e247922_1px,transparent_1px)] bg-size-[14px_14px]" />
            <div className="relative w-full px-5">{children}</div>
        </div>
    );
}

function Card({
    children,
    className = '',
}: {
    children: ReactNode;
    className?: string;
}) {
    return (
        <div
            className={`rounded-xl bg-white shadow-lg shadow-[#3e1264]/10 ${className}`}
        >
            {children}
        </div>
    );
}

function Pill({
    children,
    tone = 'green',
}: {
    children: ReactNode;
    tone?: 'green' | 'pink' | 'amber';
}) {
    const tones = {
        green: 'bg-[#e8f7ee] text-[#15803d]',
        pink: 'bg-[#fbeef8] text-[#b0246e]',
        amber: 'bg-[#fff4de] text-[#b45309]',
    };

    return (
        <span
            className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${tones[tone]}`}
        >
            {children}
        </span>
    );
}

function Bar({ w, className = '' }: { w: string; className?: string }) {
    return (
        <span
            className={`block h-1.5 rounded-full bg-[#ecdff2] ${className}`}
            style={{ width: w }}
        />
    );
}

/* ---------------- Features ---------------- */

export function PayInArt() {
    return (
        <div className="flex items-center justify-center gap-4">
            <div className="w-[104px] rounded-[18px] border-[5px] border-[#2a1840] bg-white p-2.5 shadow-xl shadow-[#3e1264]/20">
                <div className="mx-auto mb-2 h-1 w-6 rounded-full bg-[#2a1840]/20" />
                <div className="text-[8px] text-[#7a6b8c]">Pay</div>
                <div className="text-[15px] font-semibold tracking-tight">
                    ₹1,200
                </div>
                <div className="mt-2 grid gap-1">
                    <div className="flex items-center gap-1 rounded-md border border-[#e0287d] bg-[#fff5fa] px-1.5 py-1 text-[8px] font-medium">
                        <QrCode className="size-2.5 text-[#e0287d]" /> UPI &amp;
                        QR
                    </div>
                    <div className="flex items-center gap-1 rounded-md border border-[#efe4f3] px-1.5 py-1 text-[8px]">
                        <Landmark className="size-2.5 text-[#9d8fb0]" /> Bank
                    </div>
                </div>
                <div
                    className={`mt-2 rounded-md py-1 text-center text-[8px] font-semibold text-white ${GRAD}`}
                >
                    Pay now
                </div>
            </div>
            <Card className="flex items-center gap-2 px-3 py-2.5">
                <span className="grid size-7 place-items-center rounded-full bg-[#e8f7ee]">
                    <Check className="size-4 text-[#16a34a]" />
                </span>
                <div>
                    <div className="text-[11px] font-semibold">Paid</div>
                    <div className="text-[9px] text-[#7a6b8c]">ORDER-1042</div>
                </div>
            </Card>
        </div>
    );
}

export function PayOutArt() {
    const rows = [
        { to: 'Bank ••4821', amt: '₹5,000', tone: 'green', label: 'Paid' },
        { to: 'Bank ••1937', amt: '₹2,350', tone: 'amber', label: 'Sending' },
        { to: 'Bank ••6604', amt: '₹980', tone: 'green', label: 'Paid' },
    ] as const;

    return (
        <Card className="mx-auto max-w-[260px] p-3">
            <div className="mb-2 flex items-center justify-between">
                <span className="text-[11px] font-semibold">Payouts</span>
                <ArrowUpRight className="size-3.5 text-[#e0287d]" />
            </div>
            <div className="grid gap-1.5">
                {rows.map((row) => (
                    <div
                        key={row.to}
                        className="flex items-center gap-2 rounded-lg bg-[#faf6fc] px-2 py-1.5"
                    >
                        <Landmark className="size-3.5 shrink-0 text-[#8e2479]" />
                        <span className="text-[10px] text-[#5b4d6e]">
                            {row.to}
                        </span>
                        <span className="ml-auto text-[10px] font-semibold">
                            {row.amt}
                        </span>
                        <Pill tone={row.tone}>{row.label}</Pill>
                    </div>
                ))}
            </div>
        </Card>
    );
}

export function PaymentLinkArt() {
    return (
        <div className="mx-auto grid max-w-[250px] gap-2">
            <div className="max-w-[80%] rounded-2xl rounded-bl-sm bg-white px-3 py-2 text-[10px] text-[#5b4d6e] shadow-md shadow-[#3e1264]/10">
                Hi! Here is your payment link 👇
            </div>
            <div className="ml-auto w-[85%] rounded-2xl rounded-br-sm bg-[#dcf8c6] p-2 shadow-md shadow-[#3e1264]/10">
                <div className="rounded-xl bg-white p-2.5">
                    <div className="flex items-center gap-1.5 text-[9px] text-[#7a6b8c]">
                        <Link2 className="size-3 text-[#e0287d]" /> Payment link
                    </div>
                    <div className="mt-0.5 text-[14px] font-semibold tracking-tight">
                        ₹750.00
                    </div>
                    <div
                        className={`mt-1.5 rounded-md py-1 text-center text-[9px] font-semibold text-white ${GRAD}`}
                    >
                        Pay now
                    </div>
                </div>
                <div className="mt-1 flex items-center justify-end gap-1 text-[8px] text-[#5b7a5b]">
                    10:42 <CheckCheck className="size-3 text-[#3b82f6]" />
                </div>
            </div>
        </div>
    );
}

export function RoutingArt() {
    const accounts = [
        { label: 'Bank A', use: '62%' },
        { label: 'UPI B', use: '35%' },
        { label: 'Bank C', use: '18%' },
    ];

    return (
        <div className="mx-auto flex max-w-[270px] items-center gap-2">
            <Card className="shrink-0 px-2.5 py-2 text-center">
                <ArrowDownLeft className="mx-auto size-4 text-[#e0287d]" />
                <div className="mt-0.5 text-[9px] font-semibold">Payment</div>
            </Card>
            <svg viewBox="0 0 40 90" className="h-24 w-8 shrink-0">
                {[12, 45, 78].map((y) => (
                    <path
                        key={y}
                        d={`M0 45 C 20 45, 20 ${y}, 40 ${y}`}
                        fill="none"
                        stroke="#e0287d"
                        strokeWidth="1.6"
                        strokeDasharray="3 3"
                    />
                ))}
            </svg>
            <div className="grid flex-1 gap-1.5">
                {accounts.map((acc) => (
                    <Card key={acc.label} className="px-2.5 py-1.5">
                        <div className="flex items-center justify-between text-[9px]">
                            <span className="font-semibold">{acc.label}</span>
                            <span className="text-[#7a6b8c]">limit used</span>
                        </div>
                        <div className="mt-1 h-1.5 rounded-full bg-[#f1e6fb]">
                            <div
                                className={`h-1.5 rounded-full ${GRAD}`}
                                style={{ width: acc.use }}
                            />
                        </div>
                    </Card>
                ))}
            </div>
        </div>
    );
}

export function UtrArt() {
    return (
        <div className="mx-auto grid max-w-[260px] gap-2">
            <Card className="flex items-center gap-2 px-3 py-2">
                <FileText className="size-4 shrink-0 text-[#8e2479]" />
                <div className="min-w-0">
                    <div className="text-[9px] text-[#7a6b8c]">
                        Bank statement
                    </div>
                    <div className="font-mono text-[10px] font-semibold">
                        UTR 412987650321
                    </div>
                </div>
                <span className="ml-auto text-[10px] font-semibold">
                    ₹1,200
                </span>
            </Card>
            <div className="flex items-center justify-center gap-1.5">
                <span className="h-px w-10 bg-[#e0287d]/40" />
                <span
                    className={`flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[9px] font-semibold text-white ${GRAD}`}
                >
                    <Check className="size-3" /> Matched
                </span>
                <span className="h-px w-10 bg-[#e0287d]/40" />
            </div>
            <Card className="flex items-center gap-2 px-3 py-2">
                <Smartphone className="size-4 shrink-0 text-[#8e2479]" />
                <div className="min-w-0">
                    <div className="text-[9px] text-[#7a6b8c]">Payment</div>
                    <div className="font-mono text-[10px] font-semibold">
                        UTR 412987650321
                    </div>
                </div>
                <span className="ml-auto text-[10px] font-semibold">
                    ₹1,200
                </span>
            </Card>
        </div>
    );
}

export function ReportsArt() {
    const bars = [40, 62, 48, 75, 58, 88, 70];

    return (
        <Card className="mx-auto max-w-[250px] p-3">
            <div className="flex items-end justify-between">
                <div>
                    <div className="text-[9px] text-[#7a6b8c]">
                        Settled this week
                    </div>
                    <div className="text-[15px] font-semibold tracking-tight">
                        ₹4,82,500
                    </div>
                </div>
                <Pill>+12%</Pill>
            </div>
            <div className="mt-3 flex h-16 items-end gap-1.5">
                {bars.map((h, i) => (
                    <div
                        key={i}
                        className={`flex-1 rounded-t-sm ${i === bars.length - 2 ? GRAD : 'bg-[#ecdff2]'}`}
                        style={{ height: `${h}%` }}
                    />
                ))}
            </div>
        </Card>
    );
}

/* ---------------- Portals ---------------- */

export function AdminArt() {
    const tiles = [
        { label: 'Total', value: '1,284', color: 'text-[#1d1230]' },
        { label: 'Success', value: '1,201', color: 'text-[#16a34a]' },
        { label: 'Pending', value: '61', color: 'text-[#d97706]' },
    ];

    return (
        <Card className="mx-auto max-w-[270px] p-3">
            <div className="mb-2 flex items-center gap-1.5">
                <ShieldCheck className="size-3.5 text-[#e0287d]" />
                <span className="text-[10px] font-semibold">
                    Live dashboard
                </span>
                <span className="ml-auto size-1.5 animate-pulse rounded-full bg-[#16a34a]" />
            </div>
            <div className="grid grid-cols-3 gap-1.5">
                {tiles.map((tile) => (
                    <div
                        key={tile.label}
                        className="rounded-lg bg-[#faf6fc] px-2 py-1.5"
                    >
                        <div className="text-[8px] text-[#7a6b8c]">
                            {tile.label}
                        </div>
                        <div
                            className={`text-[12px] font-semibold ${tile.color}`}
                        >
                            {tile.value}
                        </div>
                    </div>
                ))}
            </div>
            <svg viewBox="0 0 200 40" className="mt-2 h-10 w-full">
                <defs>
                    <linearGradient id="home-admin-line" x1="0" x2="1">
                        <stop offset="0" stopColor="#e0287d" />
                        <stop offset="1" stopColor="#3e1264" />
                    </linearGradient>
                </defs>
                <path
                    d="M0 32 L25 26 L50 29 L75 18 L100 22 L125 12 L150 16 L175 6 L200 9"
                    fill="none"
                    stroke="url(#home-admin-line)"
                    strokeWidth="2.5"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                />
            </svg>
        </Card>
    );
}

export function PartnerArt() {
    return (
        <div className="mx-auto grid max-w-[250px] gap-2">
            <div
                className={`rounded-xl p-3 text-white shadow-lg shadow-[#8e2479]/25 ${GRAD}`}
            >
                <div className="text-[9px] opacity-80">Available balance</div>
                <div className="text-[17px] font-semibold tracking-tight">
                    ₹2,40,150
                </div>
            </div>
            <Card className="flex items-center gap-2 px-3 py-2">
                <KeyRound className="size-3.5 shrink-0 text-[#8e2479]" />
                <span className="font-mono text-[10px] text-[#5b4d6e]">
                    pk_live_••••••••3f9a
                </span>
                <Pill tone="pink">API</Pill>
            </Card>
        </div>
    );
}

export function BranchArt() {
    const accounts = [
        { name: 'Bank ••4821', on: true },
        { name: 'UPI ••ok@upi', on: true },
        { name: 'Bank ••7730', on: false },
    ];

    return (
        <Card className="mx-auto max-w-[250px] p-3">
            <div className="mb-2 flex items-center gap-1.5">
                <Building2 className="size-3.5 text-[#e0287d]" />
                <span className="text-[10px] font-semibold">Accounts</span>
            </div>
            <div className="grid gap-1.5">
                {accounts.map((acc) => (
                    <div
                        key={acc.name}
                        className="flex items-center justify-between rounded-lg bg-[#faf6fc] px-2 py-1.5"
                    >
                        <span className="text-[10px] text-[#5b4d6e]">
                            {acc.name}
                        </span>
                        <span
                            className={`flex h-3.5 w-6 items-center rounded-full p-0.5 ${acc.on ? `${GRAD} justify-end` : 'justify-start bg-[#ddd2e5]'}`}
                        >
                            <span className="size-2.5 rounded-full bg-white" />
                        </span>
                    </div>
                ))}
            </div>
        </Card>
    );
}

/* ---------------- How it works ---------------- */

export function CreateArt() {
    return (
        <Card className="mx-auto max-w-[250px] overflow-hidden">
            <div className="flex items-center gap-1.5 border-b border-[#f1e6fb] px-3 py-1.5">
                <Code2 className="size-3.5 text-[#e0287d]" />
                <span className="text-[10px] font-semibold">
                    POST /v1/payins
                </span>
            </div>
            <div className="grid gap-1.5 px-3 py-2.5">
                <Bar w="70%" />
                <Bar w="50%" className="bg-[#f6d3e6]" />
                <Bar w="60%" />
            </div>
            <div className="flex items-center gap-1.5 border-t border-[#f1e6fb] bg-[#faf6fc] px-3 py-1.5 text-[9px] text-[#7a6b8c]">
                <Link2 className="size-3 text-[#8e2479]" /> or share a payment
                link
            </div>
        </Card>
    );
}

export function CustomerPaysArt() {
    return (
        <div className="flex items-center justify-center gap-3">
            <div className="w-[96px] rounded-[16px] border-[5px] border-[#2a1840] bg-white p-2 shadow-xl shadow-[#3e1264]/20">
                <div className="mx-auto grid size-14 place-items-center rounded-lg bg-[#faf6fc]">
                    <QrCode className="size-10 text-[#2a1840]" />
                </div>
                <div className="mt-1.5 text-center text-[11px] font-semibold">
                    ₹1,200
                </div>
                <div
                    className={`mt-1 rounded-md py-0.5 text-center text-[8px] font-semibold text-white ${GRAD}`}
                >
                    Scan &amp; pay
                </div>
            </div>
        </div>
    );
}

export function ConfirmedArt() {
    return (
        <div className="mx-auto grid max-w-[240px] gap-2">
            <Card className="flex items-center gap-2 px-3 py-2">
                <span className="grid size-6 place-items-center rounded-full bg-[#e8f7ee]">
                    <Check className="size-3.5 text-[#16a34a]" />
                </span>
                <span className="text-[10px] font-semibold">
                    Payment confirmed
                </span>
                <span className="ml-auto text-[9px] text-[#7a6b8c]">now</span>
            </Card>
            <Card className="flex items-center gap-2 px-3 py-2">
                <Webhook className="size-4 text-[#8e2479]" />
                <span className="text-[10px] text-[#5b4d6e]">Webhook sent</span>
                <span className="ml-auto">
                    <Pill>200 OK</Pill>
                </span>
            </Card>
        </div>
    );
}

/* ---------------- Reports ---------------- */

type ReportRow = { name: string; amount: string; commission: string };

/** A small report table: one row per partner or branch, with a total. */
function ReportTable({
    icon: Icon,
    title,
    party,
    rows,
    total,
}: {
    icon: LucideIcon;
    title: string;
    party: string;
    rows: ReportRow[];
    total: Omit<ReportRow, 'name'>;
}) {
    const columns = 'grid grid-cols-[1.2fr_1fr_1fr] gap-2 px-2';

    return (
        <Card className="mx-auto max-w-[360px] p-3">
            <div className="mb-2 flex items-center gap-1.5">
                <Icon className="size-3.5 text-[#e0287d]" />
                <span className="text-[11px] font-semibold">{title}</span>
                <span className="ml-auto">
                    <Pill tone="pink">This month</Pill>
                </span>
            </div>
            <div className={`${columns} pb-1 text-[9px] text-[#7a6b8c]`}>
                <span>{party}</span>
                <span className="text-right">Amount</span>
                <span className="text-right">Commission</span>
            </div>
            <div className="grid gap-1">
                {rows.map((row) => (
                    <div
                        key={row.name}
                        className={`${columns} rounded-lg bg-[#faf6fc] py-1.5 text-[10px]`}
                    >
                        <span className="truncate text-[#5b4d6e]">
                            {row.name}
                        </span>
                        <span className="text-right font-semibold">
                            {row.amount}
                        </span>
                        <span className="text-right text-[#5b4d6e]">
                            {row.commission}
                        </span>
                    </div>
                ))}
            </div>
            <div
                className={`${columns} mt-1.5 rounded-lg py-1.5 text-[10px] font-semibold text-white ${GRAD}`}
            >
                <span>Total</span>
                <span className="text-right">{total.amount}</span>
                <span className="text-right">{total.commission}</span>
            </div>
            <p className="mt-2 text-center text-[9px] text-[#9d8fb0] italic">
                These are testing figures only.
            </p>
        </Card>
    );
}

export function PartnerReportArt() {
    return (
        <ReportTable
            icon={Store}
            title="Partner Deposit Report"
            party="Partner"
            rows={[
                {
                    name: 'Partner A',
                    amount: '₹2,40,000',
                    commission: '₹4,800',
                },
                {
                    name: 'Partner B',
                    amount: '₹1,50,000',
                    commission: '₹3,000',
                },
                { name: 'Partner C', amount: '₹90,000', commission: '₹1,800' },
            ]}
            total={{ amount: '₹4,80,000', commission: '₹9,600' }}
        />
    );
}

export function BranchReportArt() {
    return (
        <ReportTable
            icon={Building2}
            title="Branch Deposit Report"
            party="Branch"
            rows={[
                { name: 'Branch 1', amount: '₹2,00,000', commission: '₹2,000' },
                { name: 'Branch 2', amount: '₹1,60,000', commission: '₹1,600' },
                { name: 'Branch 3', amount: '₹1,20,000', commission: '₹1,200' },
            ]}
            total={{ amount: '₹4,80,000', commission: '₹4,800' }}
        />
    );
}

/* ---------------- FAQ ---------------- */

export function HelpArt() {
    return (
        <div aria-hidden className="relative mx-auto w-full max-w-[320px]">
            <div
                className={`absolute -inset-4 rounded-[36px] opacity-20 blur-2xl ${GRAD}`}
            />
            <div className="relative grid gap-3 rounded-3xl bg-white p-5 shadow-2xl shadow-[#3e1264]/15">
                <div className="flex items-center gap-2">
                    <span
                        className={`grid size-9 place-items-center rounded-xl text-white ${GRAD}`}
                    >
                        <MessageCircleQuestion className="size-5" />
                    </span>
                    <span className="text-[14px] font-semibold">
                        We are here to help
                    </span>
                </div>
                <div className="max-w-[85%] rounded-2xl rounded-bl-sm bg-[#faf6fc] px-3 py-2 text-[12px] text-[#5b4d6e]">
                    Can I test before going live?
                </div>
                <div
                    className={`ml-auto max-w-[85%] rounded-2xl rounded-br-sm px-3 py-2 text-[12px] text-white ${GRAD}`}
                >
                    Yes! Use the sandbox with test keys. No real money.
                </div>
                <div className="flex items-center gap-1.5 text-[11px] text-[#16a34a]">
                    <Check className="size-3.5" /> Answered
                </div>
            </div>
        </div>
    );
}

/* ---------------- Payment links (offline partners) ---------------- */

/** An offline partner makes a link, then sees it in "My links". */
export function PaymentLinksArt() {
    const links = [
        { name: 'Ravi K.', amount: '₹1,500', label: 'Paid', tone: 'green' },
        {
            name: 'Neha S.',
            amount: '₹800',
            label: 'Not used yet',
            tone: 'pink',
        },
        { name: 'Amit P.', amount: '₹2,000', label: 'Expired', tone: 'amber' },
    ] as const;

    return (
        <div aria-hidden className="relative mx-auto w-full max-w-[460px]">
            <div
                className={`absolute -inset-6 rounded-[40px] opacity-20 blur-3xl ${GRAD}`}
            />
            <Card className="relative p-5">
                <div className="flex items-center gap-2">
                    <Link2 className="size-4 text-[#e0287d]" />
                    <span className="text-[13px] font-semibold">
                        Payment Links
                    </span>
                </div>
                <div className="mt-3 inline-flex rounded-lg bg-[#faf6fc] p-1 text-[11px] font-semibold">
                    <span className="rounded-md bg-white px-3 py-1 text-[#b0246e] shadow-sm">
                        Deposit
                    </span>
                    <span className="px-3 py-1 text-[#7a6b8c]">Withdrawal</span>
                </div>
                <div className="mt-3 grid gap-2 sm:grid-cols-3">
                    {[
                        ['Customer name', 'Ravi K.'],
                        ['Mobile (optional)', '98•••••210'],
                        ['Amount', '₹1,500'],
                    ].map(([label, value]) => (
                        <div key={label}>
                            <div className="text-[9px] text-[#7a6b8c]">
                                {label}
                            </div>
                            <div className="mt-0.5 rounded-md border border-[#efe4f3] px-2 py-1.5 text-[11px] font-medium">
                                {value}
                            </div>
                        </div>
                    ))}
                </div>
                <div className="mt-3 flex items-center gap-2 rounded-lg border border-dashed border-[#e0287d]/50 bg-[#fff5fa] px-3 py-2">
                    <Link2 className="size-3.5 shrink-0 text-[#e0287d]" />
                    <span className="truncate font-mono text-[10px] text-[#5b4d6e]">
                        Link PL7X2K9Q ready to share
                    </span>
                    <span
                        className={`ml-auto shrink-0 rounded-md px-2.5 py-1 text-[10px] font-semibold text-white ${GRAD}`}
                    >
                        Copy link
                    </span>
                </div>

                <div className="mt-4 text-[11px] font-semibold">My links</div>
                <div className="mt-1.5 grid gap-1.5">
                    {links.map((link) => (
                        <div
                            key={link.name}
                            className="flex items-center gap-2 rounded-lg bg-[#faf6fc] px-3 py-1.5 text-[11px]"
                        >
                            <span className="text-[#5b4d6e]">{link.name}</span>
                            <span className="ml-auto font-semibold">
                                {link.amount}
                            </span>
                            <Pill tone={link.tone}>{link.label}</Pill>
                        </div>
                    ))}
                </div>
            </Card>
        </div>
    );
}

/* ---------------- Security ---------------- */

/** The two-step login box, with a "verified" note. */
export function SecurityArt() {
    return (
        <div aria-hidden className="relative mx-auto w-full max-w-[340px]">
            <div
                className={`absolute -inset-6 rounded-[40px] opacity-20 blur-3xl ${GRAD}`}
            />
            <Card className="relative p-6 text-center">
                <span
                    className={`mx-auto grid size-12 place-items-center rounded-2xl text-white shadow-lg shadow-[#e0287d]/30 ${GRAD}`}
                >
                    <ShieldCheck className="size-6" />
                </span>
                <div className="mt-3 text-[14px] font-semibold">
                    Two-step login
                </div>
                <div className="mt-1 text-[11px] text-[#7a6b8c]">
                    Enter the 6-digit code from your app
                </div>
                <div className="mt-4 flex justify-center gap-1.5">
                    {['4', '8', '2', '9', '1', '6'].map((digit, i) => (
                        <span
                            key={i}
                            className="grid h-10 w-8 place-items-center rounded-lg border border-[#e0287d]/40 bg-[#fff5fa] text-[15px] font-semibold"
                        >
                            {digit}
                        </span>
                    ))}
                </div>
                <div className="mt-4 flex items-center justify-center gap-1.5 text-[11px] font-semibold text-[#16a34a]">
                    <Check className="size-3.5" /> Verified
                </div>
            </Card>
            <Card className="absolute -right-3 -bottom-6 flex items-center gap-2 px-3 py-2 sm:-right-8">
                <KeyRound className="size-4 text-[#8e2479]" />
                <span className="text-[10px] text-[#5b4d6e]">
                    Bank details stored encrypted
                </span>
            </Card>
        </div>
    );
}
