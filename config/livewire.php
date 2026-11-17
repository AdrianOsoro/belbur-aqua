<?php

return [
    // Temporary uploads serve two workflows, each re-validating its own files when it saves them:
    // - customer import (administrators; CustomerImportPreview enforces CSV/XLSX and its size limit),
    // - meter photos with readings (administrators and meter agents; images up to 8 MB).
    // Any new upload feature needs the same review: who may upload, which types, and where it is kept.
    // What a lazy component shows while it loads (the customer page's tabs load the first time they open).
    'component_placeholder' => 'partials.lazy-placeholder',

    'temporary_file_upload' => [
        'disk' => 'livewire-tmp',
        'rules' => ['required', 'file', 'extensions:csv,xlsx,jpg,jpeg,png,webp', 'max:8192'],
        'directory' => 'uploads',
        'middleware' => ['web', 'auth', 'ability:record-readings', 'throttle:30,1'],
        'preview_mimes' => ['jpg', 'jpeg', 'png', 'webp'],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],
];
