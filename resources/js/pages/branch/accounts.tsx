import { Head, Link } from '@inertiajs/react';
import { History, Plus } from 'lucide-react';
import { useState } from 'react';
import { AccountActions } from '@/components/pg/account-actions';
import { AccountFormDialog } from '@/components/pg/account-form-dialog';
import type { AccountRow } from '@/components/pg/account-form-dialog';
import { AccountTable } from '@/components/pg/account-table';
import { PgButton } from '@/components/pg/button';
import { Panel } from '@/components/pg/data-table';
import { FigureGrid, FigureTile } from '@/components/pg/kpi-card';
import { DailyStatementUpload } from '@/components/pg/daily-statement-upload';
import { PageHeader } from '@/components/pg/page-header';
import { PauseHelp } from '@/components/pg/pause-dialog';
import { useAutoRefresh } from '@/hooks/use-auto-refresh';
import accountsRoutes from '@/routes/branch/accounts';

type Props = {
    branch: {
        code: string;
        name: string;
        deposit_limit_type: string;
        deposit_topup_balance: number;
        deposit_min_amount: string | null;
        deposit_max_amount: string | null;
    };
    accounts: AccountRow[];
    can: { create: boolean; upload_statement: boolean };
};

export default function BranchAccounts({ branch, accounts, can }: Props) {
    const [editing, setEditing] = useState<AccountRow | 'new' | null>(null);

    const [uploading, setUploading] = useState<AccountRow | null>(null);

    // Live page: verification, status and today's usage update without a
    // reload. Paused while the add/edit form is open or the tab is hidden.
    useAutoRefresh(['accounts'], {
        paused: editing !== null || uploading !== null,
    });
    const count = (status: string) =>
        accounts.filter((account) => account.status === status).length;
    const countVerification = (verification: string) =>
        accounts.filter((account) => account.verification === verification)
            .length;
    const usedToday = accounts.reduce(
        (sum, account) => sum + account.used_today.amount,
        0,
    );

    return (
        <>
            <Head title="Bank & UPI Accounts" />

            <PageHeader
                title="Bank & UPI Accounts"
                description={`Accounts of ${branch.name} that customers pay into. Only verified, active accounts receive customers. Limits reset daily at 00:00 IST.`}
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
                    label={
                        branch.deposit_limit_type === 'topup'
                            ? 'Deposit allowance left'
                            : 'Received today'
                    }
                    color="blue"
                    amount={
                        branch.deposit_limit_type === 'topup'
                            ? branch.deposit_topup_balance
                            : usedToday
                    }
                />
                <FigureTile
                    label="Active"
                    color="green"
                    count={count('active')}
                />
                <FigureTile
                    label="Waiting for PayGate"
                    color="orange"
                    count={countVerification('pending')}
                />
                <FigureTile
                    label="Unverified"
                    color="blue"
                    count={countVerification('unverified')}
                />
            </FigureGrid>

            <PauseHelp />

            <Panel className="overflow-hidden">
                <AccountTable
                    accounts={accounts}
                    showBranch={false}
                    detailed
                    empty="Add the bank accounts and UPI IDs your customers should pay into. PayGate verifies each one first."
                    actions={(account) => (
                        <>
                            <AccountActions
                                account={account}
                                statusUrl={
                                    accountsRoutes.status(account.id).url
                                }
                                pauseUrl={accountsRoutes.pause(account.id).url}
                                onEdit={() => setEditing(account)}
                            />
                            {can.upload_statement &&
                                account.verification === 'verified' && (
                                    <PgButton
                                        className="h-7 text-xs"
                                        onClick={() => setUploading(account)}
                                    >
                                        Upload statement
                                    </PgButton>
                                )}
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

            {uploading && (
                <DailyStatementUpload
                    account={uploading}
                    onClose={() => setUploading(null)}
                />
            )}

            {editing !== null && (
                <AccountFormDialog
                    account={editing === 'new' ? undefined : editing}
                    url={
                        editing === 'new'
                            ? accountsRoutes.store().url
                            : accountsRoutes.update(editing.id).url
                    }
                    method={editing === 'new' ? 'post' : 'put'}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}
