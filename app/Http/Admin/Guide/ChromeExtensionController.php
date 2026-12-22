<?php

namespace App\Http\Admin\Guide;

use App\Http\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * Guide › Chrome Extension (Super admin and Admin roles only, client
 * request 2026-12-22): download the statement Chrome extension (UX-82) to
 * give to branches by hand.
 *
 * The zip is resources/extension/a27pay-statement-helper.zip (not public).
 * To publish a new version, replace that one file and deploy: the page
 * reads the version from the manifest.json inside the zip.
 */
class ChromeExtensionController extends Controller
{
    public const FILE = 'extension/a27pay-statement-helper.zip';

    public function show(Request $request): Response
    {
        $this->authorizeMainAdmin($request);

        return Inertia::render('admin/chrome-extension', [
            'extension' => self::info(),
        ]);
    }

    public function download(Request $request): BinaryFileResponse
    {
        $this->authorizeMainAdmin($request);

        $info = self::info();
        abort_if($info === null, 404);

        $name = 'a27pay-statement-helper'.($info['version'] !== null ? '-v'.$info['version'] : '').'.zip';

        return response()->download(resource_path(self::FILE), $name, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The zip's version and date (from its manifest.json), or null when
     * there is no zip.
     *
     * @return array{version: ?string, updated_on: ?string, size_kb: int}|null
     */
    public static function info(): ?array
    {
        $path = resource_path(self::FILE);

        if (! is_file($path)) {
            return null;
        }

        $version = null;
        $updated = null;

        if (class_exists(ZipArchive::class)) {
            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::RDONLY) === true) {
                $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
                $version = is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : null;
                $stat = $zip->statName('manifest.json');
                // A zip keeps local time without a zone: show the day only.
                $updated = $stat !== false ? date('Y-m-d', $stat['mtime']) : null;
                $zip->close();
            }
        }

        return [
            'version' => $version,
            'updated_on' => $updated,
            'size_kb' => (int) ceil(((int) filesize($path)) / 1024),
        ];
    }

    private function authorizeMainAdmin(Request $request): void
    {
        abort_unless($request->user()?->isMainAdmin() === true, 403);
    }
}
