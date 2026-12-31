<?php

return [
    // Only the server-side Inertia document is a PHP view. React owns every screen.
    'paths' => [app_path('Http/Inertia')],
    'compiled' => env('VIEW_COMPILED_PATH', storage_path('framework/views')),
];
