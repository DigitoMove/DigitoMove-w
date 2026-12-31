<?php

namespace App\Services\Deployment;

use RuntimeException;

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

    // A private, operator-maintained manifest is the only way to authorize execution.
    // Discovery never independently trusts a checkout or its Git configuration.
    public function approved(): array
    {
        $file = (string) config('deployments.manifest');
        if ($file === '') {
            return [];
        }
        $real = realpath($file);
        $root = $this->root();
        if ($real === false || !is_file($real) || is_link($file)
            || str_starts_with($real, $root.'/') || !str_starts_with($real, dirname($root).'/')
            || (fileperms($real) & 0077) !== 0 || filesize($real) > 65536) {
            throw new RuntimeException('Deployment manifest must be a private file outside domains (mode 600).');
        }
        $manifest = json_decode(file_get_contents($real), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || count($manifest) > 100) {
            throw new RuntimeException('Invalid deployment manifest.');
        }
        return $manifest;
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
        $dashboard = realpath(base_path()) ?: base_path();
        if (str_starts_with($dashboard, $path.'/') || $dashboard === $path) $actions = [];
        foreach ($actions as $action) {
            if (array_diff(ProjectRules::plan($action), $actions)) {
                $actions = array_values(array_diff($actions, [$action]));
            }
        }
        if (!is_file($app.'/artisan') || is_link($app.'/artisan') || !is_file($app.'/composer.json') || is_link($app.'/composer.json')) {
            $actions = array_values(array_intersect($actions, ['pull']));
        }
        return ['path' => $path, 'app' => $app, 'relative' => $relative, 'repository' => $repo, 'branch' => $branch,
            'actions' => $actions, 'php' => $entry['php'] ?? null, 'composer' => $entry['composer'] ?? null,
            'npm' => $entry['npm'] ?? null, 'home' => dirname($root)];
    }
}
