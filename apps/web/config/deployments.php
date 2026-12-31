<?php

return [
    // The public site must not gain deployment privileges just by deploying this code.
    'enabled' => env('DEPLOYMENT_DASHBOARD_ENABLED', false),
    'execution_enabled' => env('DEPLOYMENT_EXECUTION_ENABLED', false),
    'owner_id' => env('DEPLOYMENT_OWNER_ID'),
    'approval_hash' => env('DEPLOYMENT_APPROVAL_HASH'),
    'domains_root' => env('DEPLOYMENT_DOMAINS_ROOT'),
    'manifest' => env('DEPLOYMENT_PROJECTS_FILE'),
    'git' => env('DEPLOYMENT_GIT_BINARY', '/usr/bin/git'),
    'scan_minutes' => (int) env('DEPLOYMENT_SCAN_MINUTES', 5),
];
