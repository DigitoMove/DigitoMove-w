<?php

namespace App\Services\Deployment;

final class RegistrationRules
{
    public static function allowed(array $root, array $profile): array
    {
        $actions = ['pull'];
        if (!empty($root['laravel']) && !empty($profile['php'])) {
            $actions = array_merge($actions, ['clear','optimize','migrate','queue_restart']);
            if (!empty($profile['composer']) && !empty($root['composer_lock'])) {
                $actions = array_merge($actions, ['composer','deploy','deploy_migrate']);
            }
            if (!empty($profile['npm']) && !empty($root['package_lock'])) $actions[] = 'build';
        }
        return $actions;
    }

    public static function validatedActions(array $actions, array $available): array
    {
        $actions = array_values(array_unique($actions));
        if (!$actions || array_diff($actions, $available)) return [];
        foreach ($actions as $action) {
            if (array_diff(ProjectRules::plan($action), $actions)) return [];
        }
        sort($actions);
        return $actions;
    }

    public static function signature(array $data): string
    {
        $key = (string) config('app.key');
        $approval = (string) config('deployments.approval_hash');
        if ($key === '' || $approval === '') return '';
        // Bind only immutable approval fields; never include the passphrase itself.
        $fields = ['project_id','relative_path','repository','branch','application_path','runtime_profile','actions','actor_id','enabled'];
        $canonical = [];
        foreach ($fields as $field) $canonical[$field] = (string) ($data[$field] ?? '');
        return hash_hmac('sha256', json_encode($canonical, JSON_THROW_ON_ERROR), $key.'|'.$approval);
    }
}
