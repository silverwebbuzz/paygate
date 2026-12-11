import { Head, Link } from '@inertiajs/react';
import { History } from 'lucide-react';
import { AccountTable } from '@/components/pg/account-table';
import type { AccountRow } from '@/components/pg/account-form-dialog';
import { Panel } from '@/components/pg/data-table';
import { FigureGrid, FigureTile } from '@/components/pg/kpi-card';
import { PageHeader } from '@/components/pg/page-header';
import accountsRoutes from '@/routes/partner/accounts';

type Props = {
    accounts: AccountRow[];
};

export default function PartnerAccounts({ accounts }: Props) {
    // Switched-off accounts (last 7 days, UX-76) count only as Inactive,
    // the word Admin uses (client request 2026-12-11).
    const live = accounts.filter((a) => a.status === 'active');
    const inactive = accounts.length - live.length;
    const banks = live.filter((a) => a.is_bank_enabled).length;
    const upis = live.filter((a) => a.is_upi_enabled).length;

    return (
        <>
            <Head title="Bank & UPI Accounts" />

            <PageHeader
                title="Bank & UPI Accounts"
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
                <AccountTable
                    accounts={accounts}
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
                    empty="Active bank accounts and UPI IDs appear here once PayGate assigns them to you."
                />
            </Panel>
        </>
    );
}
