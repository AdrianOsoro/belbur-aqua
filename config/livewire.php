<?php

return [
    // Customer import is currently the only upload workflow; future upload features need an authorization review.
    'temporary_file_upload' => [
        'disk' => 'customer-imports',
        'rules' => ['required', 'file', 'extensions:csv,xlsx', 'max:5120'],
        'directory' => 'livewire-tmp',
        'middleware' => ['web', 'auth', 'ability:manage', 'throttle:30,1'],
        'preview_mimes' => [],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],
];
