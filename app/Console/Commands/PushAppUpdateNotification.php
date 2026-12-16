<?php

namespace App\Console\Commands;

use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Broadcasts an "app.update_available" push for the currently
 * published release (same payload as AppVersionApiController::publish).
 * Run manually after deploying a new manifest/APKs outside the
 * publish endpoint, e.g.:  php artisan push:app-update-notify
 * The push is deduped per version+build, so it cannot be spammed.
 */
class PushAppUpdateNotification extends Command
{
    protected $signature = 'push:app-update-notify {--force : Send even if already notified for this version}';

    protected $description = 'Notify all app users that a new MauzoSheet version is available';

    public function handle(NotificationService $service): int
    {
        $manifest = [];
        $path = public_path('downloads/mauzosheet-update.json');
        if (is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            $manifest = is_array($decoded) ? $decoded : [];
        }

        $cfg = config('app_update', []);
        $version = (string) ($manifest['version'] ?? $cfg['latest_version'] ?? '');
        $build = (int) ($manifest['build_number'] ?? $manifest['version_code'] ?? $cfg['latest_build'] ?? 0);
        $mandatory = (bool) ($manifest['mandatory'] ?? $cfg['mandatory'] ?? false);

        if ($version === '' || $build <= 0) {
            $this->error('No published app version found (manifest/config empty).');

            return self::FAILURE;
        }

        $key = "app-update-notify:{$version}:{$build}";
        if (!$this->option('force') && \Illuminate\Support\Facades\Cache::has($key)) {
            $this->info("Already notified for {$version} (build {$build}); skipped.");

            return self::SUCCESS;
        }
        \Illuminate\Support\Facades\Cache::put($key, true, now()->addDays(30));

        $service->send(
            null,
            null,
            ['broadcast', 'admin'],
            'app.update_available',
            $mandatory ? 'Sasisho la lazima' : 'Toleo jipya la programu',
            "MauzoSheet {$version} (build {$build}) " . ($mandatory ? 'ni lazima kusasisha programu sasa.' : 'linapatikana.'),
            [
                'route' => '/home/app-update',
                'version' => $version,
                'build_number' => $build,
                'mandatory' => $mandatory ? '1' : '0',
            ],
            null,
            $mandatory ? 'critical' : 'important'
        );

        $this->info("App update push dispatched for {$version} (build {$build}).");

        return self::SUCCESS;
    }
}
