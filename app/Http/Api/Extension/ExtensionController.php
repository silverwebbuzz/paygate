<?php

namespace App\Http\Api\Extension;

use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\Reconciliation\Actions\ReceiveExtensionLines;
use App\Domain\Reconciliation\Models\ExtensionLine;
use App\Domain\Reconciliation\Models\ExtensionToken;
use App\Http\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The statement Chrome extension's API (UX-82), on the API host under
 * /extension/v1. The token (AuthenticateExtension) says which branch.
 *
 * - hello: the branch and its accounts, to show "Connected to …" and let
 *   the person pick the account of the statement page.
 * - lines: the table read from the page; new lines wait in the branch's
 *   "to check" list (ReceiveExtensionLines). Nothing is approved here.
 */
class ExtensionController extends Controller
{
    public function hello(Request $request): JsonResponse
    {
        $token = $this->token($request);

        return response()->json([
            'branch' => $token->branch->name,
            'expires_at' => $token->expires_at->toIso8601String(),
            'waiting' => ExtensionLine::query()->where(['branch_id' => $token->branch_id, 'status' => 'pending'])->count(),
            'accounts' => ReceiveExtensionLines::accounts($token->branch_id)->orderBy('label')->get()
                ->map(fn (PaymentAccount $account) => [
                    'id' => $account->id,
                    'label' => $account->label,
                    'number' => $account->maskedAccountNumber(),
                ])->values(),
        ]);
    }

    public function lines(Request $request, ReceiveExtensionLines $receive): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'uuid'],
            // What the branch chose in the extension: credits only or debits only.
            'bring' => ['nullable', 'in:credit,debit'],
            'page_host' => ['nullable', 'string', 'max:255'],
            'page_numbers' => ['array', 'max:100'],
            'page_numbers.*' => ['string', 'max:40'],
            'rows' => ['required', 'array', 'min:2', 'max:'.ReceiveExtensionLines::MAX_ROWS],
            'rows.*' => ['array', 'max:40'],
            'rows.*.*' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var list<list<mixed>> $rows */
        $rows = array_map(fn (array $row) => array_values($row), $data['rows']);
        $result = $receive->handle($this->token($request), $data['account_id'], $rows, array_values($data['page_numbers'] ?? []), $data['page_host'] ?? null, $data['bring'] ?? 'credit');

        return response()->json([
            ...$result,
            'waiting' => ExtensionLine::query()->where(['branch_id' => $this->token($request)->branch_id, 'status' => 'pending'])->count(),
        ]);
    }

    private function token(Request $request): ExtensionToken
    {
        /** @var ExtensionToken */
        return $request->attributes->get('extension_token');
    }
}
