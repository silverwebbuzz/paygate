<?php

namespace App\Http\Admin\Guide;

use App\Http\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Guide › Deposit Cases (Admin only, client request 2026-12-01): when a
 * deposit is approved automatically, one flow chart per case, with a
 * ready-made PDF. It explains fraud risks, so only the main admins (Super
 * admin and Admin roles) may open any of it (2026-12-01).
 *
 * The page and its PDF are files in resources/documents (not public), made
 * together by Document/build-deposit-cases.py: change them there.
 */
class DepositCasesController extends Controller
{
    public function show(Request $request): Response
    {
        $this->authorizeMainAdmin($request);

        return Inertia::render('admin/deposit-cases');
    }

    /**
     * The document itself, shown inside the page. It has no scripts and
     * loads nothing from anywhere.
     */
    public function preview(Request $request): HttpResponse
    {
        $this->authorizeMainAdmin($request);

        return response((string) file_get_contents(resource_path('documents/deposit-cases.html')), 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; font-src data:; frame-ancestors 'self'; base-uri 'none'",
        ]);
    }

    public function download(Request $request): BinaryFileResponse
    {
        $this->authorizeMainAdmin($request);

        return response()->download(resource_path('documents/deposit-cases.pdf'), 'Deposit-Cases.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function authorizeMainAdmin(Request $request): void
    {
        abort_unless($request->user()?->isMainAdmin() === true, 403);
    }
}
