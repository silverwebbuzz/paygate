import { Head, Link } from '@inertiajs/react';
import { History, Search } from 'lucide-react';
import { useState } from 'react';
import { AccountTable } from '@/components/pg/account-table';
import type { AccountRow } from '@/components/pg/account-form-dialog';
import { Panel } from '@/components/pg/data-table';
import { ViewTabs } from '@/components/pg/filter-bar';
import { FigureGrid, FigureTile } from '@/components/pg/kpi-card';
import { LiveIndicator, PageHeader } from '@/components/pg/page-header';
import { useAutoRefresh } from '@/hooks/use-auto-refresh';
import accountsRoutes from '@/routes/partner/accounts';

type Props = {
    accounts: AccountRow[];
};

type View = 'all' | 'active' | 'inactive';

/**
 * Search from 3 characters, any part of: account number, UPI ID, bank,
 * holder, UPI name, label or IFSC (client request 2026-12-11). Partners
 * get the full numbers, so the search runs on the page.
 */
function matches(account: AccountRow, term: string): boolean {
    const needle = term.toLowerCase().replace(/\s+/g, '');

    return [
        account.account_number,
        account.upi_id,
        account.bank_name,
        account.holder,
        account.upi_display_name,
        account.label,
        account.ifsc,
    ].some((value) =>
        (value ?? '').toLowerCase().replace(/\s+/g, '').includes(needle),
    );
}

export default function PartnerAccounts({ accounts }: Props) {
    // Switched-off accounts (last 7 days, UX-76) count only as Inactive,
    // the word Admin uses (client request 2026-12-11).
    const live = accounts.filter((a) => a.status === 'active');
    const inactive = accounts.length - live.length;
    const banks = live.filter((a) => a.is_bank_enabled).length;
    const upis = live.filter((a) => a.is_upi_enabled).length;

    useAutoRefresh(['accounts']);

    // Only Active / Inactive and a search: no dates (client request 2026-12-11).
    const [view, setView] = useState<View>('all');
    const [search, setSearch] = useState('');
    const term = search.trim();
    const shown = accounts.filter(
        (a) =>
            (view === 'all' ||
                (view === 'active') === (a.status === 'active')) &&
            (term.length < 3 || matches(a, term)),
    );

    return (
        <>
            <Head title="Bank & UPI Accounts" />

            <PageHeader
                title="Bank & UPI Accounts"
                eyebrow={
                    <LiveIndicator>Live · refreshes every 5 s</LiveIndicator>
                }
                description="Bank accounts and UPI IDs assigned to you. Inactive ones stay here for 7 days, so you can check a customer’s payment slip against the time they became inactive."
                actions={
                    <Link
                        href={accountsRoutes.logs.index().url}
                        className="inline-flex h-8 items-center gap-1.5 rounded-[7px] border border-ln bg-sf px-3 text-[13px] font-medium"
                    >
                        <History className="size-3.5" /> Account log
                    </Link>
                }
            />

            <FigureGrid>
                <FigureTile label="Active" color="green" count={live.length} />
                <FigureTile label="Inactive" color="red" count={inactive} />
                <FigureTile label="Bank accounts" color="blue" count={banks} />
                <FigureTile label="UPI IDs" color="blue" count={upis} />
            </FigureGrid>

            <Panel className="overflow-hidden">
                <ViewTabs
                    views={[
                        { key: 'all', label: 'All', count: accounts.length },
                        { key: 'active', label: 'Active', count: live.length },
                        { key: 'inactive', label: 'Inactive', count: inactive },
                    ]}
                    active={view}
                    onChange={(key) => setView(key as View)}
                />
                <div className="flex flex-wrap items-center gap-2 border-b border-ln2 px-3 py-2.5">
                    <label className="flex h-[30px] w-[320px] items-center gap-2 rounded-[7px] border border-ln px-2.5 text-tx3 focus-within:border-ac">
                        <Search className="size-3.5" />
                        <input
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Type 3+ letters: number, bank, UPI, name"
                            className="w-full bg-transparent text-[12.5px] text-tx outline-none placeholder:text-tx3"
                        />
                    </label>
                    <div className="flex-1" />
                    <span className="text-xs text-tx3">
                        {shown.length} accounts
                    </span>
                </div>
                <AccountTable
                    accounts={shown}
                    showBranch={false}
                    showVerification={false}
                    showLimits={false}
                    detailed
                    actions={(account) => (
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
                    )}
                    empty={
                        accounts.length === 0
                            ? 'Active bank accounts and UPI IDs appear here once PayGate assigns them to you.'
                            : 'No account fits this filter or search.'
                    }
                />
            </Panel>
        </>
    );
}
