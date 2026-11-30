<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Temporary File Uploads
    |--------------------------------------------------------------------------
    |
    | Livewire stores uploads in a temporary directory before the file is stored
    | permanently. The validation rules below are applied to each temporary
    | upload. The default vendor rule caps uploads at 12 MB, which is lower than
    | the application's 20 MB per-file limit (config('documents.max_upload_kb')).
    | The rule is raised here to 20480 KB (20 MB) so the effective temporary
    | upload limit matches the application limit. Application-level size/type
    | validation in App\Livewire\DocumentUpload remains in force.
    |
    */

    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        'rules' => ['required', 'file', 'max:20480'], // 20 MB, matches documents.max_upload_kb
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],

];
