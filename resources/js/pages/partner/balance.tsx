import { Head } from '@inertiajs/react';
import { Panel } from '@/components/pg/data-table';
import { FigureGrid, FigureTile } from '@/components/pg/kpi-card';
import { LiveIndicator, PageHeader } from '@/components/pg/page-header';
import { useAutoRefresh } from '@/hooks/use-auto-refresh';
import { formatLimit } from '@/lib/money';

type Props = {
    balance: {
        balance: number;
        reserved: number;
        available: number;
        max_payout: number;
    };
    limits: { min: number | null; max: number | null; daily: number | null };
    payouts_enabled: boolean;
};

/**
 * Partner portal: what can be withdrawn (the same figures as GET /v1/balance).
 */
export default function Balance({ balance, limits, payouts_enabled }: Props) {
    useAutoRefresh(['balance', 'limits', 'payouts_enabled']);

    return (
        <>
            <Head title="Balance" />
            <PageHeader
                title="Balance"
                eyebrow={
                    <LiveIndicator>Live · refreshes every 5 s</LiveIndicator>
                }
                description="Money PayGate holds for you from your customers’ deposits (after fees), less payouts. Settled amounts are paid to you outside PayGate."
            />

            <FigureGrid>
                <FigureTile
                    label="Balance"
                    color="blue"
                    amount={balance.balance}
                />
                <FigureTile
                    label="Available"
                    color="green"
                    amount={balance.available}
                />
                <FigureTile
                    label="Held for payouts in progress"
                    color="orange"
                    amount={balance.reserved}
                />
                <FigureTile
                    label="Largest single payout now"
                    color="blue"
                    amount={balance.max_payout}
                />
            </FigureGrid>

            <Panel className="flex flex-col gap-2 p-5 text-[13px] leading-relaxed text-tx2">
                <div className="text-sm font-semibold text-tx">
                    How payouts use your balance
                </div>
                {!payouts_enabled && (
                    <p className="text-er">
                        Payouts are not enabled for your account. Contact
                        PayGate to enable them.
                    </p>
                )}
                <p>
                    Each payout goes to the next of your branches in turn. Your
                    balance is not checked; your daily withdrawal limit is. Over
                    the limit, the API answers{' '}
                    <code className="rounded bg-sf2 px-1 font-mono text-[12px]">
                        daily_limit_reached
                    </code>
                    .
                </p>
                <p>
                    Your payout limits: {formatLimit(limits.min)} to{' '}
                    {formatLimit(limits.max)} per payout
                    {limits.daily !== null
                        ? `, ${formatLimit(limits.daily)} per day`
                        : ', no daily limit'}
                    .
                </p>
            </Panel>
        </>
    );
}
