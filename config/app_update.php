<?php

/*
|--------------------------------------------------------------------------
| MauzoSheet mobile app update configuration
|--------------------------------------------------------------------------
| Fallback values used by GET /api/app/version when no published manifest
| exists at public/downloads/mauzosheet-update.json. The release CI writes
| that manifest (and the APKs) on deploy, so in production the manifest is
| the source of truth and these values only matter for local development.
| Override via .env using the APP_UPDATE_* keys.
*/

return [
    'latest_version' => env('APP_UPDATE_LATEST_VERSION', '1.0.18'),
    'latest_build' => (int) env('APP_UPDATE_LATEST_BUILD', 18),
    'min_supported_build' => (int) env('APP_UPDATE_MIN_BUILD', 1),
    'mandatory' => (bool) env('APP_UPDATE_MANDATORY', false),
    'apk_sha256' => env('APP_UPDATE_APK_SHA256', ''),
    'apk_size' => env('APP_UPDATE_APK_SIZE', ''),
    'release_date' => env('APP_UPDATE_RELEASE_DATE', ''),
    'notes_sw' => env('APP_UPDATE_NOTES_SW', 'Toleo jipya la MauzoSheet linapatikana.'),
    'notes_en' => env('APP_UPDATE_NOTES_EN', 'A new MauzoSheet release is available.'),
];
