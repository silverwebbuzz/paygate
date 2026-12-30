<?php

namespace App\Http\Shared\Files;

use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Enums\UserType;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Payout\Models\PayoutPayment;
use App\Domain\Platform\Models\StoredFile;
use App\Domain\Reconciliation\Models\DailyStatement;
use App\Domain\Reconciliation\Models\StatementImport;
use App\Domain\Reporting\Models\ReportExport;
use App\Domain\Reporting\ReportCatalog;
use App\Domain\Transaction\Models\Chargeback;
use App\Domain\Transaction\Models\PayoutReturn;
use App\Domain\Transaction\Models\Transaction;
use App\Http\Controller;
use App\Http\Shared\Reconciliation\ReconciliationScope;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a private file after checking the viewer may see what it belongs
 * to. Payment proofs: Admin and the branch only; chargeback notices and
 * payout-return proofs: the partner too (client request 2026-12-11), a
 * chargeback's only once approved, as the partner sees it; statement files: Admin and the branch (downloaded, never shown
 * inline). Never cached.
 */
class FileController extends Controller
{
    public function show(Request $request, StoredFile $file): Response
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $owner = $file->attachable;

        $allowed = match (true) {
            $owner instanceof Transaction => $file->purpose === 'payment_proof'
                && $viewer->type !== UserType::Partner
                && $viewer->can('view', $owner),
            // The bank's chargeback notice: Admin, the branch that raised it
            // and, once approved, the partner.
            $owner instanceof Chargeback => $file->purpose === 'chargeback_proof'
                && ($viewer->type !== UserType::Partner || $owner->status === 'approved')
                && $viewer->can('view', $owner->transaction),
            // The branch's proof of a payout transfer: everyone who sees the
            // payout, the partner too (it shows the transfer, not who made it).
            $owner instanceof PayoutPayment => $file->purpose === 'payout_proof'
                && $viewer->can('view', $owner->transaction),
            // The bank's proof that a payout came back: Admin, the branch and
            // the partner (who raised the return).
            $owner instanceof PayoutReturn => $file->purpose === 'return_proof'
                && $viewer->can('view', $owner->transaction),
            // Imported bank statements: the branch's statement users and Admin.
            $owner instanceof StatementImport => $file->purpose === 'statement'
                && $viewer->can('statements.view')
                && ReconciliationScope::allows($viewer, $owner->branch_id),
            // Daily Statements (UX-87): the same people; partners never.
            $owner instanceof DailyStatement => $file->purpose === 'statement'
                && $viewer->can('statements.view')
                && ReconciliationScope::allows($viewer, $owner->branch_id),
            // Report exports: only the person who exported, while their role
            // still has that report.
            $owner instanceof ReportExport => $file->purpose === 'export'
                && $owner->user_id === $viewer->id
                && isset(app(ReportCatalog::class)->forUser($viewer)[$owner->report]),
            default => false,
        };

        abort_unless($allowed, 404);

        $contents = $file->contents();
        abort_if($contents === null, 404);

        AuditLog::record('file.viewed', $owner, [], ['file_id' => $file->id, 'purpose' => $file->purpose], $viewer);

        // Shown in the browser: proofs, and a daily statement that is a PDF.
        $inline = in_array($file->purpose, ['payment_proof', 'chargeback_proof', 'return_proof', 'payout_proof'], true)
            || ($owner instanceof DailyStatement && $file->mime === 'application/pdf');

        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $file->original_name ?? 'file') ?? 'file';

        return response($contents, 200, [
            'Content-Type' => $file->mime,
            'Content-Disposition' => ($inline && $request->query('download') === null ? 'inline' : 'attachment').'; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            // A PDF needs the browser's own viewer (object-src); nothing else may load.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'".($file->mime === 'application/pdf' ? "; object-src 'self'" : ''),
        ]);
    }
}
