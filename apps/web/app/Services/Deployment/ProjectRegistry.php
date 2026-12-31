<?php

namespace App\Services\Deployment;

use RuntimeException;
use Illuminate\Support\Facades\DB;

final class ProjectRegistry
{
    public function root(): string
    {
        $configured = (string) config('deployments.domains_root');
        $root = $configured !== '' ? realpath($configured) : false;
        if ($root === false || !is_dir($root) || basename($root) !== 'domains') {
            throw new RuntimeException('Configure the hosting account domains directory first.');
        }
        return $root;
    }

    // Legacy local manifest remains supported. New UI registrations require an
    // explicit host-side opt-in, signed owner approval, and CLI revalidation.
    public function approved(): array
    {
        $file = (string) config('deployments.manifest');
        $manifest = [];
        if ($file !== '') {
            $real = realpath($file);
            $root = $this->root();
            if ($real === false || !is_file($real) || is_link($file)
                || str_starts_with($real, $root.'/') || !str_starts_with($real, dirname($root).'/')
                || (fileperms($real) & 0077) !== 0 || filesize($real) > 65536) {
                throw new RuntimeException('Deployment manifest must be a private file outside domains (mode 600).');
            }
            $manifest = json_decode(file_get_contents($real), true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($manifest) || count($manifest) > 100) throw new RuntimeException('Invalid deployment manifest.');
            foreach ($manifest as &$entry) {
                if (is_array($entry)) $entry['source'] = 'manifest';
            }
            unset($entry);
        }
        if (!config('deployments.ui_registration_enabled')) return $manifest;
        $profiles = (new RuntimeProfiles())->available();
        foreach (DB::table('deployment_registrations')->limit(150)->get() as $record) {
            $data = (array) $record;
            $signature = RegistrationRules::signature($data);
            $path = $record->relative_path;
            if (!ProjectRules::validRelative($path) || !hash_equals(hash('sha256', $path), $record->project_id)
                || (string) $record->actor_id !== (string) config('deployments.owner_id')) continue;
            // Fail closed for an invalidated UI registration (e.g. passphrase/key rotation);
            // never silently restore a prior manifest registration.
            unset($manifest[$path]);
            if ($signature === '' || !hash_equals($signature, $record->signature)) continue;
            if (!$record->enabled || !isset($profiles[$record->runtime_profile])) continue;
            $profile = $profiles[$record->runtime_profile];
            $manifest[$path] = [
                'repository' => $record->repository, 'branch' => $record->branch,
                'laravel' => $record->application_path, 'actions' => json_decode($record->actions, true) ?: [],
                'php' => $profile['php'], 'composer' => $profile['composer'], 'npm' => $profile['npm'],
                'source' => 'interface', 'profile' => $record->runtime_profile,
            ];
        }
        return $manifest;
    }

    public function isDashboard(string $path): bool
    {
        $dashboard = realpath(base_path()) ?: base_path();
        return str_starts_with($dashboard, $path.'/') || $dashboard === $path;
    }

    // Bounded traversal INSIDE the actual Git checkout. No symlinks, nested Git
    // repositories, dependency folders, private data, or user-supplied paths.
    public function applicationRoots(string $checkout): array
    {
        $pending = [[$checkout, '.', 0]];
        $roots = [];
        $visited = 0;
        while ($pending && ++$visited <= 500 && count($roots) < 30) {
            [$directory, $relative, $depth] = array_shift($pending);
            if ($relative !== '.' && (is_dir($directory.'/.git') || is_file($directory.'/.git'))) continue;
            $laravel = is_file($directory.'/artisan') && !is_link($directory.'/artisan')
                && is_file($directory.'/composer.json') && !is_link($directory.'/composer.json');
            if ($laravel) {
                $roots[] = ['path'=>$relative,'laravel'=>true,
                    'composer_lock'=>is_file($directory.'/composer.lock') && !is_link($directory.'/composer.lock'),
                    'package_lock'=>is_file($directory.'/package-lock.json') && !is_link($directory.'/package-lock.json')];
                continue;
            }
            if ($depth >= 5) continue;
            try { $iterator = new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS); }
            catch (\UnexpectedValueException $e) { continue; }
            foreach ($iterator as $entry) {
                $name = $entry->getFilename();
                if ($entry->isLink() || !$entry->isDir() || str_starts_with($name,'.')
                    || in_array($name,['vendor','node_modules','storage','public','uploads','logs','backups','tests','resources','mobile'],true)) continue;
                $child = $relative === '.' ? $name : $relative.'/'.$name;
                if (ProjectRules::validRelative($child) && count($pending) < 500) $pending[] = [$entry->getPathname(), $child, $depth+1];
            }
        }
        usort($roots, fn ($a,$b) => strcmp($a['path'],$b['path']));
        if (!in_array('.', array_column($roots,'path'),true)) array_unshift($roots, ['path'=>'.','laravel'=>false,'composer_lock'=>false,'package_lock'=>false]);
        return $roots;
    }

    public function discover(): array
    {
        $root = $this->root();
        $found = [];
        $pending = [[$root, '', 0]];
        $visited = 0;
        while ($pending && ++$visited <= 1800 && count($found) < 150) {
            [$directory, $relative, $depth] = array_shift($pending);
            if ($relative !== '' && is_dir($directory.'/.git') && !is_link($directory.'/.git')) {
                $found[$relative] = $directory;
                continue; // Do not crawl inside an existing repository.
            }
            if ($depth >= 5) continue;
            try { $iterator = new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS); }
            catch (\UnexpectedValueException $e) { continue; }
            foreach ($iterator as $entry) {
                $name = $entry->getFilename();
                if ($entry->isLink() || !$entry->isDir() || str_starts_with($name, '.')
                    || in_array($name, ['vendor', 'node_modules', 'storage', 'uploads', 'logs', 'backups', 'private_html'], true)) continue;
                $child = ltrim($relative.'/'.$name, '/');
                if (ProjectRules::validRelative($child) && count($pending) < 1800) {
                    $pending[] = [$entry->getPathname(), $child, $depth + 1];
                }
            }
        }
        ksort($found);
        return $found;
    }

    // For discovered but unapproved checkouts, only read bounded Git metadata;
    // never invoke Git or contact a remote until the hosting owner authorizes it.
    public function metadata(string $path): array
    {
        $head = $path.'/.git/HEAD';
        $config = $path.'/.git/config';
        $result = ['branch' => null, 'repository' => null];
        if (is_file($head) && !is_link($head) && filesize($head) <= 1024) {
            $value = trim(file_get_contents($head));
            if (str_starts_with($value, 'ref: refs/heads/') && ProjectRules::validBranch(substr($value, 16))) {
                $result['branch'] = substr($value, 16);
            }
        }
        if (is_file($config) && !is_link($config) && filesize($config) <= 65536) {
            // Extract only canonical, credential-free GitHub identities.
            $contents = file_get_contents($config);
            if (preg_match('/^\s*\[remote "origin"\]\s*\R([^[]*)/m', $contents, $block)
                && preg_match('/^\s*url\s*=\s*([^\r\n]+)$/m', $block[1], $match)) {
                $result['repository'] = ProjectRules::githubRepository(trim($match[1]));
            }
        }
        return $result;
    }

    public function project(string $relative): array
    {
        $root = $this->root();
        $entry = $this->approved()[$relative] ?? null;
        if (!is_array($entry)) throw new RuntimeException('This checkout is not approved.');
        $path = ProjectRules::resolve($root, $relative);
        if (!is_dir($path.'/.git') || is_link($path.'/.git')) throw new RuntimeException('Not a standalone Git checkout.');
        $branch = $entry['branch'] ?? '';
        $repo = strtolower((string) ($entry['repository'] ?? ''));
        if (!is_string($branch) || !ProjectRules::validBranch($branch)
            || ProjectRules::githubRepository('https://github.com/'.$repo) !== $repo) {
            throw new RuntimeException('Invalid repository or branch in manifest.');
        }
        $subdir = $entry['laravel'] ?? '.';
        $app = $subdir === '.' ? $path : ProjectRules::resolve($path, (string) $subdir);
        $actions = array_values(array_intersect(array_keys(ProjectRules::ACTIONS), (array) ($entry['actions'] ?? [])));
        // Do not allow the web dashboard to update its own worker or configuration.
        if ($this->isDashboard($path)) $actions = [];
        foreach ($actions as $action) {
            if (array_diff(ProjectRules::plan($action), $actions)) {
                $actions = array_values(array_diff($actions, [$action]));
            }
        }
        if (!is_file($app.'/artisan') || is_link($app.'/artisan') || !is_file($app.'/composer.json') || is_link($app.'/composer.json')) {
            $actions = array_values(array_intersect($actions, ['pull']));
        }
        if (($entry['source'] ?? '') === 'interface') {
            $candidate = collect($this->applicationRoots($path))->firstWhere('path', $subdir);
            $profile = (new RuntimeProfiles())->available()[$entry['profile']] ?? null;
            if (!$candidate || !$profile) throw new RuntimeException('The approved application or runtime is no longer available.');
            $actions = RegistrationRules::validatedActions($actions, RegistrationRules::allowed($candidate,$profile));
            if (!$actions) throw new RuntimeException('The selected application no longer supports the approved actions.');
        }
        $project = ['path' => $path, 'app' => $app, 'relative' => $relative, 'repository' => $repo, 'branch' => $branch,
            'application_path' => $subdir, 'source' => $entry['source'] ?? 'manifest',
            'actions' => $actions, 'php' => $entry['php'] ?? null, 'composer' => $entry['composer'] ?? null,
            'npm' => $entry['npm'] ?? null, 'home' => dirname($root)];
        // Pin the exact working directory, runtime and approved action set to the job.
        $project['config_revision'] = hash('sha256', json_encode($project, JSON_THROW_ON_ERROR));
        return $project;
    }
}
