<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Nested app/ PHP analysis scope (opt-in)
    |--------------------------------------------------------------------------
    |
    | Default scope stays `app/*.php` to match PR #218 until the team agrees
    | to expand the default import scope to nested directories. Set
    | GRAPH_ALLOW_NESTED_APP_PHP=true to enable `app/**\/*.php`.
    |
    */
    'allow_nested_app_php' => (bool) env('GRAPH_ALLOW_NESTED_APP_PHP', false),
];
