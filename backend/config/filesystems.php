<?php

return [
    'default' => env('FILESYSTEM_DRIVER', 'local'),

    'disks' => [
        'local' => [
            'driver' => 'local',
            'root'   => storage_path('app'),
            // #6387: the web server and the scheduler share these folders through their group (default was 0700).
            'permissions' => ['dir' => ['private' => \App\Support\PrivateAttachmentFolders::MODE]],
        ],
        'public' => [
            'driver'     => 'local',
            'root'       => storage_path('app/public'),
            'url'        => env('APP_URL') . '/storage',
            'visibility' => 'public',
        ],
    ],
];
