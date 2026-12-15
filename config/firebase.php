<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Firebase Cloud Messaging (FCM HTTP v1)
    |--------------------------------------------------------------------------
    |
    | FIREBASE_CREDENTIALS points to a Firebase service-account JSON key
    | kept OUTSIDE the repository (e.g. /var/secrets/firebase.json on the
    | server, or storage/app/firebase.json locally). When it is unset or
    | the file is missing, push sending is disabled: sends are recorded
    | in push_logs as "skipped" and business requests never fail.
    |
    | FIREBASE_PROJECT_ID overrides the project_id inside the key file.
    |
    */

    'credentials' => env('FIREBASE_CREDENTIALS'),

    'project_id' => env('FIREBASE_PROJECT_ID'),

    // OAuth scope used to exchange the service-account JWT for an
    // FCM access token. Not configurable in practice.
    'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
];
