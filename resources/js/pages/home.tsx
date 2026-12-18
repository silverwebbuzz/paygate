import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    BadgeCheck,
    Banknote,
    Building2,
    CalendarRange,
    Check,
    CheckCircle2,
    ChevronDown,
    Code2,
    Eye,
    Download,
    FileSpreadsheet,
    Fingerprint,
    History,
    KeyRound,
    Landmark,
    Link2,
    LockKeyhole,
    Menu,
    Percent,
    QrCode,
    Route as RouteIcon,
    ShieldCheck,
    Store,
    Timer,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import { useState } from 'react';
import {
    AdminArt,
    ArtFrame,
    BranchArt,
    BranchReportArt,
    ConfirmedArt,
    CreateArt,
    CustomerPaysArt,
    HelpArt,
    PartnerArt,
    PartnerReportArt,
    PayInArt,
    PaymentLinkArt,
    PaymentLinksArt,
    PayOutArt,
    ReportsArt,
    RoutingArt,
    SecurityArt,
    UtrArt,
} from '@/components/home/illustrations';

/**
 * Public home page at "/" (a27pay.com). One page, light only, brand gradient.
 * The only way in is the Login button, which opens /login. A signed-in user
 * sees "Go to dashboard" instead.
 */

const GRADIENT = 'bg-linear-135 from-[#e0287d] via-[#8e2479] to-[#3e1264]';

const NAV = [
    { href: '#features', label: 'Features' },
    { href: '#payment-links', label: 'Payment links' },
    { href: '#how', label: 'How it works' },
    { href: '#reports', label: 'Reports' },
    { href: '#security', label: 'Security' },
    { href: '#developers', label: 'Developers' },
    { href: '#faq', label: 'FAQ' },
];

const FEATURES = [
    {
        icon: Wallet,
        title: 'Pay-in',
        art: PayInArt,
        text: 'Customers pay by UPI & QR code or by bank transfer on a clean checkout page. Every payment is matched to its order.',
    },
    {
        icon: Banknote,
        title: 'Pay-out',
        art: PayOutArt,
        text: 'Send withdrawals to your customers’ bank accounts and track each one until it is paid.',
    },
    {
        icon: Link2,
        title: 'Payment links',
        art: PaymentLinkArt,
        text: 'No website? Create a payment link for any amount and share it on WhatsApp or any chat app.',
    },
    {
        icon: RouteIcon,
        title: 'Smart account routing',
        art: RoutingArt,
        text: 'Payments are spread across your active bank and UPI accounts automatically, within each account’s limits.',
    },
    {
        icon: FileSpreadsheet,
        title: 'UTR matching',
        art: UtrArt,
        text: 'Upload bank statements and payments are matched by UTR. Nothing is missed, nothing is counted twice.',
    },
    {
        icon: Landmark,
        title: 'Settlements & reports',
        art: ReportsArt,
        text: 'Clear balances, settlements and reports for every partner and branch. Export when you need it.',
    },
];

const PORTALS = [
    {
        icon: ShieldCheck,
        title: 'Admin',
        art: AdminArt,
        text: 'See everything live. Manage partners, branches, accounts, limits and settlements from one place.',
    },
    {
        icon: Store,
        title: 'Partners',
        art: PartnerArt,
        text: 'Your merchants see their own pay-ins, pay-outs, balance and reports. API keys and webhooks included.',
    },
    {
        icon: Building2,
        title: 'Branches',
        art: BranchArt,
        text: 'Branch teams handle their bank and UPI accounts, confirm payments and process payouts.',
    },
];

const STEPS = [
    {
        n: '01',
        title: 'Create the payment',
        art: CreateArt,
        text: 'Your website or app calls our API, or you make a payment link for a fixed amount.',
    },
    {
        n: '02',
        title: 'Customer pays',
        art: CustomerPaysArt,
        text: 'They open the checkout and pay by UPI & QR code or by bank transfer.',
    },
    {
        n: '03',
        title: 'You get confirmed',
        art: ConfirmedArt,
        text: 'We confirm the payment, send a signed webhook to your system and update your dashboard.',
    },
];

/** What the Admin Reports page offers (App\Domain\Reporting\ReportCatalog). */
const REPORTS = [
    {
        icon: Store,
        title: 'Partner reports',
        art: PartnerReportArt,
        text: 'See how much each partner collects and withdraws, and what they pay in fees.',
        points: [
            'Deposits and withdrawals for each partner',
            'Fee rate and total fees charged',
            'Current balance of every partner',
        ],
    },
    {
        icon: Building2,
        title: 'Branch reports',
        art: BranchReportArt,
        text: 'Compare your branches and see the money each one handles and earns.',
        points: [
            'Deposits received and payouts paid by each branch',
            'Commission rate and commission earned',
            'Current position of every branch',
        ],
    },
];

const REPORT_EXTRAS = [
    {
        icon: Percent,
        title: 'Commission report',
        text: 'Daily volume, fees and commission.',
    },
    {
        icon: Landmark,
        title: 'Settlement report',
        text: 'What was due and what was paid.',
    },
    {
        icon: CalendarRange,
        title: 'Any date range',
        text: 'Today, this month or your own dates.',
    },
    {
        icon: Download,
        title: 'Excel and CSV',
        text: 'Download any report as a file.',
    },
];

const LINK_POINTS = [
    'Deposit link: customer name, mobile (optional) and amount, then copy and share',
    'Withdrawal link: the customer adds their bank account or UPI ID to get paid',
    'Each link works once and closes after a set time',
    'See every link in My links: Not used yet, In progress, Paid, Expired or Cancelled',
    'Cancel a link that is not used yet',
];

const SECURITY = [
    {
        icon: Fingerprint,
        title: 'Two-step login',
        text: 'Login can ask for a 6-digit code from an authenticator app, not just a password.',
    },
    {
        icon: Users,
        title: 'Roles & permissions',
        text: 'Each person gets only the pages and actions their role allows.',
    },
    {
        icon: Eye,
        title: 'Own data only',
        text: 'A partner sees only their own data, and a branch only its own.',
    },
    {
        icon: LockKeyhole,
        title: 'Encrypted bank details',
        text: 'Account numbers, UPI IDs and API secrets are stored encrypted.',
    },
    {
        icon: BadgeCheck,
        title: 'Signed API calls',
        text: 'Every API request and webhook is signed, so it can’t be faked or changed.',
    },
    {
        icon: ShieldCheck,
        title: 'IP allow-list',
        text: 'API calls are accepted only from the server addresses a partner adds.',
    },
    {
        icon: Timer,
        title: 'Links that expire',
        text: 'Payment pages close after a set time, and each link works only once.',
    },
    {
        icon: History,
        title: 'Full activity log',
        text: 'Every important change is recorded: who did it, when and what changed.',
    },
];

const API_POINTS = [
    { icon: KeyRound, text: 'Secret API keys, separate for sandbox and live' },
    { icon: BadgeCheck, text: 'Signed requests and signed webhooks' },
    { icon: ShieldCheck, text: 'IP allow-list for API access' },
    { icon: Code2, text: 'Status check and balance calls' },
];

const FAQS = [
    {
        q: 'Which payment methods are supported?',
        a: 'Two ways: UPI & QR code, and bank transfer. All in Indian rupees.',
    },
    {
        q: 'Do I need a website?',
        a: 'No. You can create a payment link and share it on WhatsApp or any chat app.',
    },
    {
        q: 'How do I connect my website or app?',
        a: 'Use our REST API to create pay-ins and pay-outs, check their status and get your balance. We send signed webhooks when a status changes.',
    },
    {
        q: 'Can I test before going live?',
        a: 'Yes. You get a sandbox with test keys, so you can try everything without real money.',
    },
    {
        q: 'Can I see reports for each partner and branch?',
        a: 'Yes. Admins can open reports for every partner and branch, choose the dates, and download them in Excel or CSV.',
    },
    {
        q: 'How do I get an account?',
        a: 'Accounts are created by our team. Please contact us, and we will set you up and share your login.',
    },
];

export default function Home() {
    const { auth } = usePage<{ auth: { user: unknown } }>().props;
    const signedIn = Boolean(auth?.user);
    const [menuOpen, setMenuOpen] = useState(false);

    const loginHref = signedIn ? '/dashboard' : '/login';
    const loginLabel = signedIn ? 'Go to dashboard' : 'Login';

    return (
        <>
            <Head title="Online payments made simple" />

            <div className="min-h-svh bg-white font-display text-[#1d1230] antialiased">
                {/* ---------- Hero (with nav) ---------- */}
                <div className="relative overflow-hidden bg-linear-to-br from-[#fff5fa] via-[#fbeef8] to-[#efe3fb]">
                    <div
                        aria-hidden
                        className="pointer-events-none absolute inset-0 bg-[radial-gradient(#8e247930_1px,transparent_1px)] mask-[linear-gradient(90deg,transparent_35%,black)] bg-size-[18px_18px]"
                    />

                    <header className="relative z-10 mx-auto flex h-20 w-full max-w-[1180px] items-center justify-between px-4 sm:px-6">
                        <a href="#top" aria-label="A27Pay home">
                            <Logo />
                        </a>

                        <nav className="hidden items-center gap-6 text-[15px] text-[#3d2f52] lg:flex xl:gap-8">
                            {NAV.map((item) => (
                                <a
                                    key={item.href}
                                    href={item.href}
                                    className="transition-colors hover:text-[#e0287d]"
                                >
                                    {item.label}
                                </a>
                            ))}
                        </nav>

                        <div className="flex items-center gap-3">
                            <LoginButton
                                href={loginHref}
                                label={loginLabel}
                                className="hidden sm:inline-flex"
                            />
                            <button
                                type="button"
                                aria-label={
                                    menuOpen ? 'Close menu' : 'Open menu'
                                }
                                onClick={() => setMenuOpen((open) => !open)}
                                className="grid size-10 place-items-center rounded-lg text-[#3d2f52] lg:hidden"
                            >
                                {menuOpen ? (
                                    <X className="size-6" />
                                ) : (
                                    <Menu className="size-6" />
                                )}
                            </button>
                        </div>
                    </header>

                    {menuOpen && (
                        <div className="relative z-10 mx-4 mb-4 rounded-2xl bg-white p-4 shadow-xl shadow-[#3e1264]/10 lg:hidden">
                            {NAV.map((item) => (
                                <a
                                    key={item.href}
                                    href={item.href}
                                    onClick={() => setMenuOpen(false)}
                                    className="block rounded-lg px-3 py-3 text-[15px] hover:bg-[#fbeef8]"
                                >
                                    {item.label}
                                </a>
                            ))}
                            <LoginButton
                                href={loginHref}
                                label={loginLabel}
                                className="mt-2 flex w-full sm:hidden"
                            />
                        </div>
                    )}

                    <section
                        id="top"
                        className="relative mx-auto grid w-full max-w-[1180px] items-center gap-12 px-4 pt-8 pb-20 sm:px-6 lg:min-h-[600px] lg:grid-cols-[1.1fr_.9fr] lg:pt-4"
                    >
                        <div>
                            <Tag>Payment gateway for India</Tag>
                            <h1 className="mt-6 text-[clamp(40px,6vw,76px)] leading-[1.04] font-semibold tracking-[-.045em]">
                                Online payments,{' '}
                                <span className="bg-linear-to-r from-[#e0287d] to-[#6a1c8f] bg-clip-text text-transparent">
                                    made simple.
                                </span>
                            </h1>
                            <p className="mt-6 max-w-[500px] text-[18px] leading-relaxed text-[#5b4d6e]">
                                Accept UPI & QR code and bank transfer payments,
                                send payouts, and track every rupee across your
                                partners and branches in one place.
                            </p>
                            <div className="mt-9 flex flex-wrap items-center gap-6">
                                <LoginButton
                                    href={loginHref}
                                    label={loginLabel}
                                    big
                                />
                                <a
                                    href="#features"
                                    className="text-[15px] font-semibold text-[#3d2f52] hover:text-[#e0287d]"
                                >
                                    See features ↓
                                </a>
                            </div>
                            <div className="mt-12 flex flex-wrap items-center gap-x-8 gap-y-3 text-[14px] font-semibold text-[#7a6b8c]">
                                <span className="flex items-center gap-2">
                                    <QrCode className="size-4" /> UPI &amp; QR
                                    code
                                </span>
                                <span className="flex items-center gap-2">
                                    <Landmark className="size-4" /> Bank
                                    transfer
                                </span>
                            </div>
                        </div>

                        <HeroArt />
                    </section>
                </div>

                {/* ---------- Features ---------- */}
                <section
                    id="features"
                    className="mx-auto w-full max-w-[1180px] scroll-mt-6 px-4 py-24 sm:px-6"
                >
                    <SectionHead
                        tag="Features"
                        title="Everything you need to collect and send money"
                        text="One platform for pay-ins, pay-outs and the bookkeeping behind them."
                    />
                    <div className="mt-14 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                        {FEATURES.map(
                            ({ icon: Icon, art: Art, title, text }) => (
                                <div
                                    key={title}
                                    className="rounded-2xl border border-[#efe4f3] bg-white p-3 pb-7 transition-shadow hover:shadow-xl hover:shadow-[#8e2479]/10"
                                >
                                    <ArtFrame>
                                        <Art />
                                    </ArtFrame>
                                    <h3 className="mt-6 flex items-center gap-2.5 px-4 text-[19px] font-semibold tracking-tight">
                                        <span
                                            className={`grid size-8 place-items-center rounded-lg text-white ${GRADIENT}`}
                                        >
                                            <Icon className="size-4" />
                                        </span>
                                        {title}
                                    </h3>
                                    <p className="mt-2 px-4 text-[15px] leading-relaxed text-[#5b4d6e]">
                                        {text}
                                    </p>
                                </div>
                            ),
                        )}
                    </div>
                </section>

                {/* ---------- Payment links (offline partners) ---------- */}
                <section
                    id="payment-links"
                    className="mx-auto w-full max-w-[1180px] scroll-mt-6 px-4 pb-24 sm:px-6"
                >
                    <div className="grid items-center gap-12 rounded-3xl bg-linear-to-br from-[#fff3f9] via-[#fbeef8] to-[#f1e6fb] px-6 py-14 sm:px-12 lg:grid-cols-2">
                        <div>
                            <Tag>For partners without a website</Tag>
                            <h2 className="mt-5 text-[clamp(30px,4vw,44px)] leading-tight font-semibold tracking-[-.03em]">
                                No website? Collect and pay with a link
                            </h2>
                            <p className="mt-5 max-w-[500px] text-[17px] leading-relaxed text-[#5b4d6e]">
                                Offline partners make a payment link in their
                                portal and share it on WhatsApp or any chat app.
                                No API and no coding needed.
                            </p>
                            <ul className="mt-7 grid gap-3 text-[15px] text-[#3d2f52]">
                                {LINK_POINTS.map((point) => (
                                    <li
                                        key={point}
                                        className="flex items-start gap-2.5"
                                    >
                                        <Check className="mt-1 size-4 shrink-0 text-[#16a34a]" />
                                        {point}
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <PaymentLinksArt />
                    </div>
                </section>

                {/* ---------- Portals ---------- */}
                <section className="bg-[#faf6fc]">
                    <div className="mx-auto w-full max-w-[1180px] px-4 py-24 sm:px-6">
                        <SectionHead
                            tag="Built for teams"
                            title="One login, the right view for everyone"
                            text="Each person signs in once and lands in their own portal, seeing only what they need."
                        />
                        <div className="mt-14 grid gap-5 md:grid-cols-3">
                            {PORTALS.map(
                                ({ icon: Icon, art: Art, title, text }) => (
                                    <div
                                        key={title}
                                        className="rounded-2xl bg-white p-3 pb-7 shadow-sm shadow-[#3e1264]/5"
                                    >
                                        <ArtFrame>
                                            <Art />
                                        </ArtFrame>
                                        <h3 className="mt-6 flex items-center gap-2.5 px-4 text-[19px] font-semibold tracking-tight">
                                            <Icon className="size-6 text-[#e0287d]" />
                                            {title}
                                        </h3>
                                        <p className="mt-2 px-4 text-[15px] leading-relaxed text-[#5b4d6e]">
                                            {text}
                                        </p>
                                    </div>
                                ),
                            )}
                        </div>
                    </div>
                </section>

                {/* ---------- How it works ---------- */}
                <section
                    id="how"
                    className="mx-auto w-full max-w-[1180px] scroll-mt-6 px-4 py-24 sm:px-6"
                >
                    <SectionHead
                        tag="How it works"
                        title="From order to confirmation"
                    />
                    <div className="mt-14 grid gap-10 md:grid-cols-3">
                        {STEPS.map((step) => (
                            <div key={step.n}>
                                <ArtFrame className="mb-6">
                                    <step.art />
                                </ArtFrame>
                                <span className="bg-linear-to-r from-[#e0287d] to-[#6a1c8f] bg-clip-text text-[40px] font-semibold tracking-tight text-transparent">
                                    {step.n}
                                </span>
                                <h3 className="mt-2 text-[19px] font-semibold tracking-tight">
                                    {step.title}
                                </h3>
                                <p className="mt-2 text-[15px] leading-relaxed text-[#5b4d6e]">
                                    {step.text}
                                </p>
                            </div>
                        ))}
                    </div>
                </section>

                {/* ---------- Reports ---------- */}
                <section id="reports" className="scroll-mt-6 bg-[#faf6fc]">
                    <div className="mx-auto w-full max-w-[1180px] px-4 py-24 sm:px-6">
                        <SectionHead
                            tag="Reports"
                            title="Know how every partner and branch is doing"
                            text="Admins get clear reports on deposits, withdrawals, commission and balances, without any manual work."
                        />
                        <div className="mt-14 grid gap-5 lg:grid-cols-2">
                            {REPORTS.map(
                                ({
                                    icon: Icon,
                                    art: Art,
                                    title,
                                    text,
                                    points,
                                }) => (
                                    <div
                                        key={title}
                                        className="rounded-2xl bg-white p-3 pb-7 shadow-sm shadow-[#3e1264]/5"
                                    >
                                        <ArtFrame className="h-60">
                                            <Art />
                                        </ArtFrame>
                                        <h3 className="mt-6 flex items-center gap-2.5 px-4 text-[19px] font-semibold tracking-tight">
                                            <Icon className="size-6 text-[#e0287d]" />
                                            {title}
                                        </h3>
                                        <p className="mt-2 px-4 text-[15px] leading-relaxed text-[#5b4d6e]">
                                            {text}
                                        </p>
                                        <ul className="mt-4 grid gap-2.5 px-4 text-[15px] text-[#3d2f52]">
                                            {points.map((point) => (
                                                <li
                                                    key={point}
                                                    className="flex items-start gap-2.5"
                                                >
                                                    <Check className="mt-1 size-4 shrink-0 text-[#16a34a]" />
                                                    {point}
                                                </li>
                                            ))}
                                        </ul>
                                    </div>
                                ),
                            )}
                        </div>
                        <div className="mt-5 grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
                            {REPORT_EXTRAS.map(
                                ({ icon: Icon, title, text }) => (
                                    <div
                                        key={title}
                                        className="rounded-2xl bg-white p-6 shadow-sm shadow-[#3e1264]/5"
                                    >
                                        <span
                                            className={`grid size-9 place-items-center rounded-lg text-white ${GRADIENT}`}
                                        >
                                            <Icon className="size-4.5" />
                                        </span>
                                        <h3 className="mt-4 text-[16px] font-semibold tracking-tight">
                                            {title}
                                        </h3>
                                        <p className="mt-1 text-[14px] leading-relaxed text-[#5b4d6e]">
                                            {text}
                                        </p>
                                    </div>
                                ),
                            )}
                        </div>
                    </div>
                </section>

                {/* ---------- Security ---------- */}
                <section
                    id="security"
                    className="mx-auto w-full max-w-[1180px] scroll-mt-6 px-4 py-24 sm:px-6"
                >
                    <div className="grid items-center gap-14 lg:grid-cols-[.8fr_1.2fr]">
                        <div>
                            <Tag>Security</Tag>
                            <h2 className="mt-5 text-[clamp(30px,4vw,44px)] leading-tight font-semibold tracking-[-.03em]">
                                Your money and data, kept safe
                            </h2>
                            <p className="mt-5 max-w-[440px] text-[17px] leading-relaxed text-[#5b4d6e]">
                                Security is built into every step, from login to
                                the last payout.
                            </p>
                            <div className="mt-12 mb-6">
                                <SecurityArt />
                            </div>
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            {SECURITY.map(({ icon: Icon, title, text }) => (
                                <div
                                    key={title}
                                    className="rounded-2xl border border-[#efe4f3] bg-white p-5 transition-shadow hover:shadow-xl hover:shadow-[#8e2479]/10"
                                >
                                    <span
                                        className={`grid size-9 place-items-center rounded-lg text-white ${GRADIENT}`}
                                    >
                                        <Icon className="size-4.5" />
                                    </span>
                                    <h3 className="mt-3 text-[16px] font-semibold tracking-tight">
                                        {title}
                                    </h3>
                                    <p className="mt-1 text-[14px] leading-relaxed text-[#5b4d6e]">
                                        {text}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </div>
                </section>

                {/* ---------- Developers ---------- */}
                <section
                    id="developers"
                    className="scroll-mt-6 bg-[#1d1230] text-white"
                >
                    <div className="mx-auto grid w-full max-w-[1180px] items-center gap-12 px-4 py-24 sm:px-6 lg:grid-cols-2">
                        <div>
                            <Tag dark>Developers</Tag>
                            <h2 className="mt-5 text-[clamp(30px,4vw,44px)] leading-tight font-semibold tracking-[-.03em]">
                                Connect A27Pay to your website or app
                            </h2>
                            <p className="mt-5 max-w-[480px] text-[17px] leading-relaxed text-[#cfc3dc]">
                                A simple REST API for pay-ins, pay-outs, status
                                checks and balance, with signed webhooks. Build
                                and test on the sandbox first, then switch to
                                live keys.
                            </p>
                            <ul className="mt-8 grid gap-3 text-[15px] text-[#e9e0f2]">
                                {API_POINTS.map(({ icon: Icon, text }) => (
                                    <li
                                        key={text}
                                        className="flex items-center gap-3"
                                    >
                                        <Icon className="size-5 shrink-0 text-[#f0509b]" />
                                        {text}
                                    </li>
                                ))}
                            </ul>
                        </div>

                        <div className="min-w-0 overflow-hidden rounded-2xl border border-white/10 bg-[#140b22] shadow-2xl shadow-black/40">
                            <div className="flex items-center gap-2 border-b border-white/10 px-5 py-3.5">
                                <span className="size-3 rounded-full bg-[#ff5f57]" />
                                <span className="size-3 rounded-full bg-[#febc2e]" />
                                <span className="size-3 rounded-full bg-[#28c840]" />
                                <span className="ml-3 text-[13px] text-[#9d8fb0]">
                                    Create a pay-in
                                </span>
                            </div>
                            <pre className="overflow-x-auto p-5 font-mono text-[13px] leading-relaxed text-[#e9e0f2]">
                                <code>
                                    <span className="text-[#f0509b]">POST</span>{' '}
                                    /v1/payins{'\n\n'}
                                    {'{\n'}
                                    {'  '}
                                    <span className="text-[#b07ae0]">
                                        "order_id"
                                    </span>
                                    :{' '}
                                    <span className="text-[#7ee0a8]">
                                        "ORDER-4829"
                                    </span>
                                    ,{'\n'}
                                    {'  '}
                                    <span className="text-[#b07ae0]">
                                        "amount"
                                    </span>
                                    :{' '}
                                    <span className="text-[#7ee0a8]">
                                        "2500.00"
                                    </span>
                                    ,{'\n'}
                                    {'  '}
                                    <span className="text-[#b07ae0]">
                                        "currency"
                                    </span>
                                    :{' '}
                                    <span className="text-[#7ee0a8]">
                                        "INR"
                                    </span>
                                    {'\n'}
                                    {'}'}
                                </code>
                            </pre>
                            <p className="border-t border-white/10 px-5 py-3 text-[12px] text-[#9d8fb0]">
                                Example only. Full API docs are shared with your
                                account.
                            </p>
                        </div>
                    </div>
                </section>

                {/* ---------- FAQ ---------- */}
                <section
                    id="faq"
                    className="mx-auto w-full max-w-[1180px] scroll-mt-6 px-4 py-24 sm:px-6"
                >
                    <SectionHead tag="FAQ" title="Common questions" />
                    <div className="mt-12 grid items-center gap-12 lg:grid-cols-[.8fr_1.2fr]">
                        <HelpArt />
                        <div className="divide-y divide-[#efe4f3] border-y border-[#efe4f3]">
                            {FAQS.map((item) => (
                                <details key={item.q} className="group py-5">
                                    <summary className="flex cursor-pointer list-none items-center justify-between gap-4 text-[17px] font-semibold [&::-webkit-details-marker]:hidden">
                                        {item.q}
                                        <ChevronDown className="size-5 shrink-0 text-[#8e2479] transition-transform group-open:rotate-180" />
                                    </summary>
                                    <p className="mt-3 text-[15px] leading-relaxed text-[#5b4d6e]">
                                        {item.a}
                                    </p>
                                </details>
                            ))}
                        </div>
                    </div>
                </section>

                {/* ---------- Closing call to action ---------- */}
                <section className="px-4 pb-24 sm:px-6">
                    <div
                        className={`mx-auto flex w-full max-w-[1180px] flex-col items-center rounded-3xl px-6 py-16 text-center text-white ${GRADIENT}`}
                    >
                        <h2 className="max-w-[640px] text-[clamp(28px,4vw,42px)] leading-tight font-semibold tracking-[-.03em]">
                            Ready to manage your payments?
                        </h2>
                        <p className="mt-4 max-w-[520px] text-[17px] text-white/80">
                            Sign in to your A27Pay account to see your
                            dashboard.
                        </p>
                        <Link
                            href={loginHref}
                            className="mt-8 inline-flex items-center gap-3 rounded-xl bg-white px-7 py-4 text-[15px] font-semibold text-[#8e2479] shadow-lg shadow-black/20 transition-transform hover:-translate-y-0.5"
                        >
                            {loginLabel} <ArrowRight className="size-4" />
                        </Link>
                    </div>
                </section>

                {/* ---------- Footer ---------- */}
                <footer className="border-t border-[#efe4f3]">
                    <div className="mx-auto flex w-full max-w-[1180px] flex-col items-center justify-between gap-6 px-4 py-10 text-[14px] text-[#7a6b8c] sm:flex-row sm:px-6">
                        <Logo />
                        <nav className="flex flex-wrap justify-center gap-6">
                            {NAV.map((item) => (
                                <a
                                    key={item.href}
                                    href={item.href}
                                    className="hover:text-[#e0287d]"
                                >
                                    {item.label}
                                </a>
                            ))}
                        </nav>
                        <span>© {new Date().getFullYear()} A27Pay</span>
                    </div>
                </footer>
            </div>
        </>
    );
}

function Logo() {
    return (
        <span className="flex items-center gap-2.5">
            <span
                className={`grid size-10 place-items-center rounded-[11px] text-[18px] font-bold text-white shadow-lg shadow-[#e0287d]/25 ${GRADIENT}`}
            >
                A
            </span>
            <span className="bg-linear-to-r from-[#e0287d] to-[#3e1264] bg-clip-text text-[22px] font-semibold tracking-tight text-transparent">
                A27Pay
            </span>
        </span>
    );
}

function LoginButton({
    href,
    label,
    big = false,
    className = 'inline-flex',
}: {
    href: string;
    label: string;
    big?: boolean;
    className?: string;
}) {
    return (
        <Link
            href={href}
            className={`${className} items-center justify-center gap-2.5 rounded-xl font-semibold text-white shadow-lg shadow-[#e0287d]/25 transition-[filter,transform] hover:-translate-y-0.5 hover:brightness-110 ${GRADIENT} ${big ? 'px-7 py-4 text-[16px]' : 'px-5 py-2.5 text-[15px]'}`}
        >
            {label} <ArrowRight className="size-4" />
        </Link>
    );
}

function Tag({
    children,
    dark = false,
}: {
    children: React.ReactNode;
    dark?: boolean;
}) {
    return (
        <span
            className={`flex items-center gap-3 text-[12px] font-bold tracking-[.18em] uppercase ${dark ? 'text-[#f0509b]' : 'text-[#c4246f]'}`}
        >
            <span className="h-0.5 w-7 bg-current" />
            {children}
        </span>
    );
}

function SectionHead({
    tag,
    title,
    text,
}: {
    tag: string;
    title: string;
    text?: string;
}) {
    return (
        <div className="flex flex-col items-center text-center">
            <Tag>{tag}</Tag>
            <h2 className="mt-5 max-w-[720px] text-[clamp(30px,4vw,46px)] leading-tight font-semibold tracking-[-.03em]">
                {title}
            </h2>
            {text && (
                <p className="mt-4 max-w-[560px] text-[17px] leading-relaxed text-[#5b4d6e]">
                    {text}
                </p>
            )}
        </div>
    );
}

/** The hero picture: a checkout card with a "payment received" note on top. */
function HeroArt() {
    return (
        <div className="relative mx-auto w-full max-w-[440px]" aria-hidden>
            <div
                className={`absolute -inset-6 rounded-[40px] opacity-25 blur-3xl ${GRADIENT}`}
            />

            <div className="relative rotate-[-4deg] rounded-3xl bg-white p-6 shadow-2xl shadow-[#3e1264]/20">
                <div className="flex items-center justify-between">
                    <Logo />
                    <span className="rounded-full bg-[#fbeef8] px-3 py-1 text-[12px] font-semibold text-[#8e2479]">
                        Secure checkout
                    </span>
                </div>
                <div className="mt-6 text-[13px] text-[#7a6b8c]">
                    Amount to pay
                </div>
                <div className="mt-1 text-[38px] font-semibold tracking-tight">
                    ₹2,500.00
                </div>
                <div className="mt-1 text-[13px] text-[#7a6b8c]">
                    Order ORDER-4829
                </div>

                <div className="mt-6 grid gap-2.5">
                    {[
                        {
                            icon: QrCode,
                            label: 'UPI & QR code',
                            active: true,
                        },
                        {
                            icon: Landmark,
                            label: 'Bank transfer',
                            active: false,
                        },
                    ].map(({ icon: Icon, label, active }) => (
                        <div
                            key={label}
                            className={`flex items-center gap-3 rounded-xl border px-4 py-3 text-[14px] font-medium ${active ? 'border-[#e0287d] bg-[#fff5fa]' : 'border-[#efe4f3]'}`}
                        >
                            <Icon
                                className={`size-5 ${active ? 'text-[#e0287d]' : 'text-[#9d8fb0]'}`}
                            />
                            {label}
                            {active && (
                                <span className="ml-auto size-2.5 rounded-full bg-[#e0287d]" />
                            )}
                        </div>
                    ))}
                </div>

                <div
                    className={`mt-5 rounded-xl py-3.5 text-center text-[15px] font-semibold text-white ${GRADIENT}`}
                >
                    Pay ₹2,500.00
                </div>
            </div>

            <div className="absolute -right-2 -bottom-8 flex items-center gap-3 rounded-2xl bg-white px-5 py-4 shadow-xl shadow-[#3e1264]/15 sm:-right-8">
                <CheckCircle2 className="size-9 text-[#16a34a]" />
                <div>
                    <div className="text-[15px] font-semibold">
                        Payment received
                    </div>
                    <div className="text-[13px] text-[#7a6b8c]">
                        UTR matched · just now
                    </div>
                </div>
            </div>
        </div>
    );
}
