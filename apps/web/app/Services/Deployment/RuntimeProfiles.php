<?php

namespace App\Services\Deployment;

/** The operator defines executable paths locally; browser settings can only select profile IDs. */
final class RuntimeProfiles
{
    public function available(): array
    {
        $composer = $this->firstFile([config('deployments.composer'), '/usr/local/bin/composer', '/usr/bin/composer']);
        $npm = $this->firstFile([config('deployments.npm'), '/usr/local/bin/npm', '/usr/bin/npm'], true);
        $profiles = ['git-only' => ['label' => 'Git only', 'php' => null, 'composer' => null, 'npm' => null]];
        $candidates = [];
        foreach (['82','83','84','85'] as $version) {
            $label = 'PHP '.$version[0].'.'.$version[1];
            $candidates['php'.$version] = ['label'=>$label, 'php'=>'/opt/alt/php'.$version.'/usr/bin/php','composer'=>$composer,'npm'=>$npm];
        }
        $system = $this->firstFile(['/usr/local/bin/php','/usr/bin/php'], true);
        if ($system) $candidates['system'] = ['label'=>'Server default PHP', 'php'=>$system,'composer'=>$composer,'npm'=>$npm];
        $custom = config('deployments.runtime_profiles', []);
        if (is_array($custom)) $candidates = array_replace($candidates, $custom);
        foreach ($candidates as $id => $candidate) {
            if ($id === 'git-only' || !is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,40}$/D', $id)
                || !is_array($candidate) || !$this->firstFile([$candidate['php'] ?? null], true)) continue;
            $profiles[$id] = [
                'label' => (string) ($candidate['label'] ?? $id),
                'php' => $candidate['php'],
                'composer' => $this->firstFile([$candidate['composer'] ?? null]),
                'npm' => $this->firstFile([$candidate['npm'] ?? null], true),
            ];
        }
        return $profiles;
    }

    private function firstFile(array $paths, bool $executable = false): ?string
    {
        foreach ($paths as $path) {
            if (is_string($path) && str_starts_with($path, '/') && is_file($path)
                && (!$executable || is_executable($path))) return $path;
        }
        return null;
    }

    public function summary(): array
    {
        $result = [];
        foreach ($this->available() as $id => $profile) {
            $result[$id] = ['label'=>$profile['label'], 'php'=>(bool)$profile['php'],
                'composer'=>(bool)$profile['composer'], 'npm'=>(bool)$profile['npm']];
        }
        return $result;
    }
}
