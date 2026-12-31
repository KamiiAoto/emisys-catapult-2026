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

    /*
    |--------------------------------------------------------------------------
    | Synthetic pretrain role examples (opt-in)
    |--------------------------------------------------------------------------
    |
    | Initial synthetic training patterns (`role_source = synthetic_pretrain`)
    | are disabled by default and clearly separated from human-confirmed
    | precedents. Set GRAPH_INCLUDE_PRETRAINED_ROLES=true or pass
    | `?include_pretrained=1` to include them as auxiliary suggestions.
    | They are NEVER used to auto-confirm or auto-exclude candidates.
    |
    */
    'include_pretrained_roles' => (bool) env('GRAPH_INCLUDE_PRETRAINED_ROLES', false),
];
