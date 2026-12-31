<?php

namespace App\Services\Deployment;

use RuntimeException;

final class ProjectRules
{
    public const ACTIONS = [
        'pull' => 'Pull reviewed GitHub update',
        'composer' => 'Install Composer dependencies',
        'clear' => 'Clear Laravel caches',
        'optimize' => 'Rebuild Laravel caches',
        'migrate' => 'Run pending migrations',
        'queue_restart' => 'Signal queue workers to restart',
        'build' => 'Build frontend assets',
        'deploy' => 'Pull, Composer, clear, optimize',
        'deploy_migrate' => 'Pull, Composer, clear, migrate, optimize',
    ];

    public static function validRelative(string $path): bool
    {
        return strlen($path) <= 240 && preg_match('~^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$~D', $path)
            && !in_array('.', explode('/', $path), true) && !in_array('..', explode('/', $path), true);
    }

    public static function resolve(string $root, string $relative): string
    {
        if (!self::validRelative($relative)) {
            throw new RuntimeException('Invalid project location.');
        }
        $path = $root;
        foreach (explode('/', $relative) as $part) {
            $path .= DIRECTORY_SEPARATOR.$part;
            if (is_link($path)) {
                throw new RuntimeException('Symbolic project paths are not allowed.');
            }
        }
        $real = realpath($path);
        if ($real === false || $real !== $path || !is_dir($real) || !str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Project location is unavailable.');
        }
        return $real;
    }

    public static function githubRepository(string $url): ?string
    {
        // Existing local HTTPS Git credentials may be present in origin. Match
        // only an exact github.com host and return the repository identity;
        // the user-info portion is never captured, logged, or persisted.
        if (strlen($url) > 2048 || !preg_match('~^(?:https://(?:(?:[A-Za-z0-9._+:-]|%[A-Fa-f0-9]{2})+@)?github\.com/|git@github\.com:|ssh://git@github\.com/)([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+?)(?:\.git)?$~Di', $url, $match)) {
            return null;
        }
        return strtolower($match[1]);
    }

    public static function validSha(?string $sha): bool
    {
        return is_string($sha) && (bool) preg_match('/^[a-f0-9]{40}$/D', $sha);
    }

    public static function validBranch(string $branch): bool
    {
        return strlen($branch) <= 120 && preg_match('~^[A-Za-z0-9_][A-Za-z0-9_./-]*$~D', $branch)
            && !str_contains($branch, '..') && !str_contains($branch, '//') && !str_ends_with($branch, '/')
            && !str_ends_with($branch, '.') && !str_ends_with($branch, '.lock');
    }

    public static function pulls(string $action): bool
    {
        return in_array($action, ['pull', 'deploy', 'deploy_migrate'], true);
    }

    public static function migrates(string $action): bool
    {
        return in_array($action, ['migrate', 'deploy_migrate'], true);
    }

    public static function plan(string $action): array
    {
        return match ($action) {
            'deploy' => ['pull', 'composer', 'clear', 'optimize'],
            'deploy_migrate' => ['pull', 'composer', 'clear', 'migrate', 'optimize'],
            'pull', 'composer', 'clear', 'optimize', 'migrate', 'queue_restart', 'build' => [$action],
            default => throw new RuntimeException('Unsupported deployment action.'),
        };
    }
}
