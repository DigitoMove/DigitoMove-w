<?php

return [
    // The public site must not gain deployment privileges just by deploying this code.
    'enabled' => env('DEPLOYMENT_DASHBOARD_ENABLED', false),
    'ui_registration_enabled' => env('DEPLOYMENT_UI_REGISTRATION_ENABLED', false),
    'composer' => env('DEPLOYMENT_COMPOSER_BINARY'),
    'npm' => env('DEPLOYMENT_NPM_BINARY'),
    'runtime_profiles' => [], // Optional local operator-defined executable profiles.
    'execution_enabled' => env('DEPLOYMENT_EXECUTION_ENABLED', false),
    'owner_id' => env('DEPLOYMENT_OWNER_ID'),
    'approval_hash' => env('DEPLOYMENT_APPROVAL_HASH'),
    'domains_root' => env('DEPLOYMENT_DOMAINS_ROOT'),
    'manifest' => env('DEPLOYMENT_PROJECTS_FILE'),
    'git' => env('DEPLOYMENT_GIT_BINARY', '/usr/bin/git'),
    'scan_minutes' => (int) env('DEPLOYMENT_SCAN_MINUTES', 5),
];
