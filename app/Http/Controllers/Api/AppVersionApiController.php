<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Public app-release information for the MauzoSheet Android app.
 *
 * Source of truth in production is the manifest deployed by the release
 * pipeline at public/downloads/mauzosheet-update.json (same file the old
 * static updater polls). config/app_update.php provides local-dev values
 * when no manifest has been published yet. Publishing a new manifest is a
 * boss-only operation; the APK files themselves are deployed by CI/server
 * tooling, never uploaded through this endpoint.
 */
class AppVersionApiController extends Controller
{
    private string $manifestFile = 'downloads/mauzosheet-update.json';

    /* ─────────────────────────────────────────────────────
     | GET /api/app/version
     ───────────────────────────────────────────────────── */
    public function show(Request $request)
    {
        $cfg = config('app_update', []);
        $manifest = $this->readManifest();

        $version = (string) ($manifest['version'] ?? $cfg['latest_version'] ?? '');
        $build = (int) ($manifest['build_number'] ?? $manifest['version_code'] ?? $cfg['latest_build'] ?? 0);
        $minBuild = (int) ($manifest['min_supported_build'] ?? $cfg['min_supported_build'] ?? 1);

        $android = is_array($manifest['android'] ?? null) ? $manifest['android'] : [];
        $arm64 = $android['arm64'] ?? $manifest['download_url'] ?? url('/download/mauzosheet-arm64.apk');
        $arm32 = $android['arm32'] ?? url('/download/mauzosheet-arm32.apk');

        $notesSw = $manifest['notes_sw'] ?? $manifest['notes'] ?? ($cfg['notes_sw'] ?? '');
        $notesEn = $manifest['notes_en'] ?? ($cfg['notes_en'] ?? $notesSw);

        $sha256 = (string) ($manifest['sha256'] ?? $cfg['apk_sha256'] ?? '');
        $apkSize = $manifest['apk_size'] ?? ($cfg['apk_size'] ?? '');
        if ($sha256 === '' || $apkSize === '') {
            $apkPath = public_path('downloads/mauzosheet-arm64.apk');
            if (is_file($apkPath)) {
                if ($apkSize === '') $apkSize = filesize($apkPath);
                if ($sha256 === '') $sha256 = hash_file('sha256', $apkPath) ?: '';
            }
        }

        $clientBuild = $request->filled('build') ? (int) $request->input('build') : null;
        $mandatory = (bool) ($manifest['mandatory'] ?? $cfg['mandatory'] ?? false);
        if ($clientBuild !== null && $minBuild > 0 && $clientBuild < $minBuild) {
            $mandatory = true;
        }

        $data = [
            'latest_version' => $version,
            'latest_build_number' => $build,
            'minimum_supported_build' => $minBuild,
            'apk_url' => $arm64,
            'arm64_url' => $arm64,
            'arm32_url' => $arm32,
            'apk_size' => $apkSize === '' ? null : (int) $apkSize,
            'sha256' => $sha256 !== '' ? $sha256 : null,
            'release_notes' => [
                'sw' => $notesSw,
                'en' => $notesEn,
            ],
            'release_date' => $manifest['release_date'] ?? ($cfg['release_date'] ?: null),
            'mandatory' => $mandatory,
            'update_available' => $clientBuild !== null ? ($build > $clientBuild) : null,
        ];

        return response()->json([
            'success' => true,
            // Top-level aliases keep the legacy static-manifest parser (and
            // any already-installed build) working against this endpoint.
            'version' => $version,
            'build_number' => $build,
            'notes' => $notesSw,
            'download_url' => $arm64,
            'mandatory' => $mandatory,
            'data' => $data,
        ]);
    }

    /* ─────────────────────────────────────────────────────
     | POST /api/app/version/publish  (boss only)
     | Writes the release manifest atomically. APK binaries are
     | deployed separately by the release pipeline.
     ───────────────────────────────────────────────────── */
    public function publish(Request $request)
    {
        $user = $request->user();
        $role = strtolower((string) ($user->role ?? ''));
        if (!$user || !in_array($role, ['boss', 'admin'], true)) {
            return response()->json(['success' => false, 'message' => 'Huna ruhusa ya kuchapisha sasisho.'], 403);
        }

        $v = Validator::make($request->all(), [
            'version' => ['required', 'string', 'regex:/^\d+\.\d+\.\d+$/'],
            'build_number' => ['required', 'integer', 'min:1'],
            'min_supported_build' => ['nullable', 'integer', 'min:1'],
            'mandatory' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'notes_sw' => ['nullable', 'string', 'max:2000'],
            'notes_en' => ['nullable', 'string', 'max:2000'],
            'arm64_url' => ['nullable', 'string', 'max:500', 'regex:#^(https?://|/download/)#'],
            'arm32_url' => ['nullable', 'string', 'max:500', 'regex:#^(https?://|/download/)#'],
            'sha256' => ['nullable', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
            'release_date' => ['nullable', 'date'],
        ]);
        if ($v->fails()) {
            return response()->json([
                'success' => false,
                'message' => $v->errors()->first(),
                'errors' => $v->errors(),
            ], 422);
        }

        $existing = $this->readManifest();
        $existingBuild = (int) ($existing['build_number'] ?? 0);
        if ($existingBuild > 0 && (int) $request->build_number < $existingBuild) {
            return response()->json([
                'success' => false,
                'message' => 'Build number haiwezi kupungua ukilinganisha na toleo lililochapishwa.',
            ], 422);
        }

        $manifest = [
            'version' => $request->version,
            'build_number' => (int) $request->build_number,
            'min_supported_build' => (int) ($request->min_supported_build ?? $existing['min_supported_build'] ?? 1),
            'mandatory' => (bool) $request->boolean('mandatory', false),
            'notes' => $request->notes_sw ?? $request->notes ?? 'Toleo jipya la MauzoSheet linapatikana.',
            'notes_en' => $request->notes_en ?? $request->notes ?? 'A new MauzoSheet release is available.',
            'sha256' => $request->sha256 ? strtolower($request->sha256) : null,
            'release_date' => $request->release_date ?? now()->toDateString(),
            'android' => [
                'arm64' => $request->arm64_url ?? $existing['android']['arm64'] ?? url('/download/mauzosheet-arm64.apk'),
                'arm32' => $request->arm32_url ?? $existing['android']['arm32'] ?? url('/download/mauzosheet-arm32.apk'),
            ],
        ];

        $path = public_path($this->manifestFile);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $tmp = $path . '.tmp-' . getmypid();
        if (file_put_contents($tmp, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
            return response()->json(['success' => false, 'message' => 'Imeshindikana kuhifadhi manifest.'], 500);
        }
        rename($tmp, $path);

        try {
            $service = app(\App\Services\NotificationService::class);
            $mandatory = (bool) $manifest['mandatory'];
            $service->send(
                null,
                null,
                ['broadcast', 'admin'],
                'app.update_available',
                $mandatory ? 'Sasisho la lazima' : 'Toleo jipya la programu',
                "MauzoSheet {$manifest['version']} (build {$manifest['build_number']}) "
                    . ($mandatory ? 'ni lazima kusasisha programu sasa.' : 'linapatikana.'),
                [
                    'route' => '/home/app-update',
                    'version' => $manifest['version'],
                    'build_number' => $manifest['build_number'],
                    'mandatory' => $mandatory ? '1' : '0',
                ],
                $service->actorRef($user),
                $mandatory ? 'critical' : 'important'
            );
        } catch (\Throwable $e) {
            \Log::warning('App update push failed: ' . $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'Sasisho limechapishwa!', 'data' => $manifest]);
    }

    private function readManifest(): array
    {
        $path = public_path($this->manifestFile);
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }
}
