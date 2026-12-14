<?php

namespace App\Domain\Reporting;

use App\Domain\Transaction\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The boxes of the Chargebacks / Payout returns pages: the cases of the
 * listed deposits / payouts by status, not every deposit / payout
 * (client request 2026-12-14).
 */
class ReversalCaseFigures
{
    /**
     * Count and amount per status. A return still waiting counts at the
     * payout amount until the branch confirms how much came back.
     *
     * @param  Builder<Transaction>  $transactions
     * @param  'chargeback'|'return'  $kind
     * @return array<string, array{count: int, amount: int}>
     */
    public static function for(Builder $transactions, string $kind): array
    {
        $table = $kind === 'chargeback' ? 'chargebacks' : 'payout_returns';
        $rows = DB::table("{$table} as c")
            ->join('transactions as t', 't.id', '=', 'c.transaction_id')
            ->whereIn('c.transaction_id', $transactions->select('transactions.id'))
            ->groupBy('c.status')
            ->selectRaw('c.status, COUNT(*) AS total, COALESCE(SUM(COALESCE(c.amount, t.amount)), 0) AS amount')
            ->get()
            ->keyBy('status');

        return collect(['requested', 'approved', 'rejected'])->mapWithKeys(fn (string $status) => [$status => [
            'count' => (int) ($rows[$status]->total ?? 0),
            'amount' => (int) ($rows[$status]->amount ?? 0),
        ]])->all();
    }
}
