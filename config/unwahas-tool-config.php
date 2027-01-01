<?php

declare(strict_types=1);

return [
    'greeting' => 'Hello',

    /*
    |--------------------------------------------------------------------------
    | Command Result Output Path
    |--------------------------------------------------------------------------
    |
    | Directory where commands write report files when invoked with --result.
    | Defaults to storage/app/tool-results inside the host Laravel application.
    |
    */
    'result_path' => env('UNWAHAS_TOOL_RESULT_PATH', storage_path('app/tool-results')),
];
