<?php

namespace App\Services\Deployment;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class DeploymentRunner
{
    public function __construct(private ProjectRegistry $registry) {}

    private function binary(mixed $path): string
    {
        if (!is_string($path) || !str_starts_with($path, '/') || !is_file($path) || !is_executable($path)) {
            throw new RuntimeException('A configured executable is unavailable.');
        }
        return $path;
    }

    private function run(array $project, array $args, string $cwd, int $timeout = 30, bool $capture = true): string
    {
        if (PHP_SAPI !== 'cli') throw new RuntimeException('Deployment processes can only run in the CLI worker.');
        // Never inherit the dashboard application's database, mail or API credentials.
        $env = array_fill_keys(array_filter(array_keys(array_merge(getenv() ?: [], $_ENV, $_SERVER)), 'is_string'), false);
        $env = array_replace($env, [
            'HOME' => $project['home'],
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
            'LANG' => 'C',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_SSH_COMMAND' => 'ssh -o BatchMode=yes -o StrictHostKeyChecking=yes',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
        ]);
        if (is_string($project['php'])) $env['PATH'] = dirname($project['php']).':'.$env['PATH'];
        if (is_string($project['npm'])) $env['PATH'] = dirname($project['npm']).':'.$env['PATH'];
        $process = new Process($args, $cwd, $env, null, $timeout);
        // No raw output is written to a web-accessible log: subprocesses may print secrets.
        if (!$capture) $process->disableOutput();
        $process->run();
        if (!$process->isSuccessful()) throw new RuntimeException('Command exited unsuccessfully ('.$process->getExitCode().').');
        return $capture ? trim($process->getOutput()) : '';
    }

    private function git(array $project, array $args, int $timeout = 15): string
    {
        return $this->run($project, array_merge([
            $this->binary(config('deployments.git')),
            '-c', 'core.hooksPath=/dev/null', '-c', 'protocol.allow=never',
            '-c', 'protocol.https.allow=always', '-c', 'protocol.ssh.allow=always',
            '-c', 'submodule.recurse=false',
        ], $args), $project['path'], $timeout);
    }

    private function local(array $project): array
    {
        if ($this->git($project, ['rev-parse', '--show-toplevel']) !== $project['path']) {
            throw new RuntimeException('Git root does not match approved checkout.');
        }
        if (ProjectRules::githubRepository($this->git($project, ['remote', 'get-url', 'origin'])) !== $project['repository']) {
            throw new RuntimeException('Origin does not match the approved GitHub repository.');
        }
        $branch = $this->git($project, ['symbolic-ref', '--short', 'HEAD']);
        $sha = $this->git($project, ['rev-parse', 'HEAD']);
        if ($branch !== $project['branch'] || !ProjectRules::validSha($sha)) {
            throw new RuntimeException('Active branch does not match the approved branch.');
        }
        return ['local_sha' => $sha, 'dirty' => $this->git($project, ['status', '--porcelain', '--untracked-files=normal']) !== ''];
    }

    private function remote(array $project): string
    {
        $ref = 'refs/heads/'.$project['branch'];
        $output = $this->git($project, ['ls-remote', '--exit-code', 'origin', $ref], 10);
        $parts = preg_split('/\s+/', $output);
        if (count($parts) !== 2 || !ProjectRules::validSha($parts[0]) || $parts[1] !== $ref) {
            throw new RuntimeException('Unable to validate the remote commit.');
        }
        return $parts[0];
    }

    public function scan(bool $force = false): int
    {
        if (PHP_SAPI !== 'cli' || !config('deployments.enabled')) return 0;
        $state = DB::table('deployment_scan_state')->where('id', 1)->first();
        $interval = max(1, min(60, (int) ($state?->interval_minutes ?? config('deployments.scan_minutes'))));
        if (!$force && $state?->last_started_at
            && (!$state->requested_at || $state->requested_at <= $state->last_started_at)
            && \Illuminate\Support\Carbon::parse($state->last_started_at)->gt(now()->subMinutes($interval))) return 0;
        $started = now();
        DB::table('deployment_scan_state')->upsert([['id' => 1, 'last_started_at' => $started, 'status' => 'running']], ['id'], ['last_started_at','status']);
        try {
            $count = $this->scanProjects();
            DB::table('deployment_scan_state')->where('id', 1)->update(['last_completed_at' => now(), 'status' => 'complete']);
            return $count;
        } catch (Throwable $e) {
            DB::table('deployment_scan_state')->where('id', 1)->update(['status' => 'failed']);
            throw new RuntimeException('Deployment scanner failed; verify hosting configuration.');
        }
    }

    private function scanProjects(): int
    {
        DB::table('deployment_scan_state')->where('id',1)->update(['runtime_profiles'=>json_encode((new RuntimeProfiles())->summary(), JSON_THROW_ON_ERROR)]);
        $discovered = $this->registry->discover();
        $approved = $this->registry->approved();
        $paths = array_unique(array_merge(array_keys($discovered), array_keys($approved)));
        // Prioritize least recently checked projects; limit remote checks per run.
        $checked = DB::table('deployment_projects')->pluck('checked_at', 'relative_path')->all();
        usort($paths, fn ($a, $b) => strcmp((string) ($checked[$a] ?? ''), (string) ($checked[$b] ?? '')));
        $start = microtime(true);
        $count = 0;
        foreach ($paths as $relative) {
            if (!is_string($relative) || !ProjectRules::validRelative($relative)) continue;
            if (microtime(true) - $start > 45) break;
            $id = hash('sha256', $relative);
            $data = ['relative_path' => $relative, 'repository' => null, 'branch' => null,
                'local_sha' => null, 'remote_sha' => null, 'status' => 'unregistered', 'approved' => false,
                'actions' => '[]', 'checked_at' => now(), 'updated_at' => now(),
                'detected_repository'=>null,'detected_branch'=>null,'application_path'=>null,'configuration_source'=>null,'config_revision'=>null,'self_locked'=>false,'application_roots'=>'[]'];
            if (isset($discovered[$relative])) {
                $path = $discovered[$relative];
                $data = array_replace($data, $this->registry->metadata($path));
                $data['detected_repository'] = $data['repository'];
                $data['detected_branch'] = $data['branch'];
                $data['self_locked'] = $this->registry->isDashboard($path);
                $data['application_roots'] = json_encode($this->registry->applicationRoots($path), JSON_THROW_ON_ERROR);
            }
            if (isset($approved[$relative])) {
                try {
                    $project = $this->registry->project($relative);
                    $data['repository'] = $project['repository'];
                    $data['application_path'] = $project['application_path'];
                    $data['configuration_source'] = $project['source'];
                    $data['config_revision'] = $project['config_revision'];
                    $data['branch'] = $project['branch'];
                    $data['approved'] = true;
                    $data['actions'] = json_encode($project['actions']);
                    $local = $this->local($project);
                    $data['local_sha'] = $local['local_sha'];
                    $data['remote_sha'] = $this->remote($project);
                    $data['status'] = $local['dirty'] ? 'dirty' : ($data['local_sha'] === $data['remote_sha'] ? 'current' : 'update_or_divergence');
                } catch (Throwable $e) {
                    $data['status'] = 'unavailable';
                    $data['actions'] = '[]';
                }
            }
            DB::table('deployment_projects')->upsert([array_merge(['id' => $id, 'created_at' => now()], $data)], ['id'], array_keys($data));
            $count++;
        }
        // Mark previously discovered, now missing checkouts unavailable rather than keeping stale action buttons.
        DB::table('deployment_projects')->whereNotIn('relative_path', $paths ?: [''])->update([
            'status' => 'missing', 'approved' => false, 'actions' => '[]', 'config_revision'=>null, 'application_roots'=>'[]', 'updated_at' => now(),
        ]);
        return $count;
    }

    public function work(): bool
    {
        if (PHP_SAPI !== 'cli' || !config('deployments.enabled') || !config('deployments.execution_enabled') || !config('deployments.approval_hash')) return false;
        // Independent of cache-driver settings, serialize all deployments on this hosting account.
        $directory = storage_path('app/private/deployments');
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) return false;
        $lock = fopen($directory.'/worker.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) fclose($lock);
            return false;
        }
        try {
            // A killed worker must not silently retry a partially applied deployment.
            DB::table('deployment_jobs')->where('status', 'running')->where('started_at', '<', now()->subMinutes(60))
                ->update(['status' => 'interrupted', 'result' => 'Worker interrupted; inspect checkout before retrying.', 'finished_at' => now(), 'updated_at' => now()]);
            if (DB::table('deployment_jobs')->where('status', 'running')->exists()) return false;
            DB::table('deployment_jobs')->where('status', 'queued')->where('created_at', '<', now()->subMinutes(15))
                ->update(['status' => 'expired', 'result' => 'Request expired; obtain a new preview.', 'finished_at' => now(), 'updated_at' => now()]);
            $job = DB::table('deployment_jobs')->where('status', 'queued')->orderBy('id')->first();
            if (!$job || DB::table('deployment_jobs')->where('id', $job->id)->where('status', 'queued')
                ->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]) !== 1) return false;
            $steps = [];
            $currentStep = 'Preflight';
            try {
                if ((string) $job->actor_id !== (string) config('deployments.owner_id')
                    || !DB::table('users')->where('id', $job->actor_id)->where('role', 'admin')->exists()
                    || !hash_equals(hash('sha256', $job->project_path), $job->project_id)
                    || !ProjectRules::validSha($job->local_sha)) throw new RuntimeException('Invalid authorization or revision.');
                $project = $this->registry->project($job->project_path);
                if (!$job->config_revision || !hash_equals($project['config_revision'], $job->config_revision) || $project['repository'] !== $job->repository || $project['branch'] !== $job->branch) throw new RuntimeException('Approved repository or branch changed.');
                if (!in_array($job->action, $project['actions'], true)) throw new RuntimeException('Action is not approved for this checkout.');
                if (ProjectRules::migrates($job->action) && !$job->backup_confirmed) throw new RuntimeException('A verified database backup is required.');
                $local = $this->local($project);
                if ($local['dirty'] || $local['local_sha'] !== $job->local_sha) throw new RuntimeException('Working tree changed; refresh and review again.');
                $plan = ProjectRules::plan($job->action);
                if (array_diff($plan, $project['actions'])) throw new RuntimeException('A workflow step is not approved.');
                // Validate tools before any pull to avoid leaving a known incomplete deployment.
                if (array_intersect($plan, ['composer','clear','migrate','optimize','queue_restart'])) $this->binary($project['php']);
                if (in_array('composer', $plan, true) && (!is_string($project['composer']) || !str_starts_with($project['composer'], '/') || !is_file($project['composer']))) throw new RuntimeException('Composer is not configured.');
                if (in_array('build', $plan, true)) $this->binary($project['npm']);
                $expectedRevision = $job->local_sha;
                foreach ($plan as $step) {
                    $currentStep = ProjectRules::ACTIONS[$step];
                    $steps[] = ['step' => $currentStep, 'status' => 'running'];
                    $this->saveSteps($job->id, $steps);
                    $project = $this->registry->project($job->project_path);
                    if (!hash_equals($project['config_revision'], $job->config_revision) || $project['repository'] !== $job->repository || $project['branch'] !== $job->branch
                        || !in_array($step, $project['actions'], true)) throw new RuntimeException('Project authorization changed.');
                    $current = $this->local($project);
                    if ($current['local_sha'] !== $expectedRevision || $current['dirty']) throw new RuntimeException('Checkout changed during deployment.');
                    $this->step($project, $job, $step);
                    if ($step === 'pull') $expectedRevision = $job->remote_sha;
                    $steps[array_key_last($steps)]['status'] = 'passed';
                    $this->saveSteps($job->id, $steps);
                }
                DB::table('deployment_jobs')->where('id', $job->id)->update(['status' => 'succeeded',
                    'result' => 'Completed selected actions. Verify the live site.', 'finished_at' => now(), 'updated_at' => now()]);
            } catch (Throwable $e) {
                if ($steps && end($steps)['status'] === 'running') $steps[array_key_last($steps)]['status'] = 'failed';
                else $steps[] = ['step' => $currentStep, 'status' => 'failed'];
                $this->saveSteps($job->id, $steps);
                // Preserve the failing stage, but never echo raw process or environment errors.
                DB::table('deployment_jobs')->where('id', $job->id)->update(['status' => 'failed',
                    'result' => 'Stopped at '.$currentStep.'. Inspect the checkout before retrying.', 'finished_at' => now(), 'updated_at' => now()]);
            }
            DB::table('deployment_projects')->where('id', $job->project_id)->update(['status' => 'refresh_required', 'actions' => '[]', 'checked_at' => null, 'updated_at' => now()]);
            DB::table('deployment_scan_state')->upsert([['id' => 1, 'requested_at' => now()]], ['id'], ['requested_at']);
            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function saveSteps(int $id, array $steps): void
    {
        DB::table('deployment_jobs')->where('id', $id)->update(['steps' => json_encode($steps), 'updated_at' => now()]);
    }

    private function step(array $project, object $job, string $step): void
    {
        if ($step === 'pull') {
            if (!ProjectRules::validSha($job->remote_sha)) throw new RuntimeException('No reviewed commit.');
            $this->git($project, ['fetch', '--no-tags', '--no-recurse-submodules', 'origin', 'refs/heads/'.$project['branch']], 120);
            if ($this->git($project, ['rev-parse', 'FETCH_HEAD']) !== $job->remote_sha) throw new RuntimeException('Remote changed after review.');
            $local = $this->local($project);
            if ($local['dirty'] || $local['local_sha'] !== $job->local_sha) throw new RuntimeException('Checkout changed.');
            $this->git($project, ['merge-base', '--is-ancestor', $job->local_sha, $job->remote_sha]);
            $this->git($project, ['merge', '--ff-only', '--no-edit', $job->remote_sha], 120);
            if ($this->git($project, ['rev-parse', 'HEAD']) !== $job->remote_sha) throw new RuntimeException('Deployment revision verification failed.');
            return;
        }
        if ($step === 'build') {
            if (!is_file($project['app'].'/package-lock.json') || is_link($project['app'].'/package-lock.json')) throw new RuntimeException('No package lockfile.');
            $npm = $this->binary($project['npm']);
            $this->run($project, [$npm, 'ci', '--no-audit', '--no-fund'], $project['app'], 600, false);
            $this->run($project, [$npm, 'run', 'build'], $project['app'], 600, false);
            return;
        }
        $php = $this->binary($project['php']);
        if ($step === 'composer') {
            if (!is_file($project['app'].'/composer.lock') || is_link($project['app'].'/composer.lock')) throw new RuntimeException('No Composer lockfile.');
            $this->run($project, [$php, $project['composer'], 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--optimize-autoloader'], $project['app'], 600, false);
            return;
        }
        if (is_link($project['app'].'/artisan') || !is_file($project['app'].'/artisan')) throw new RuntimeException('Artisan is unavailable.');
        $args = match ($step) {
            'clear' => ['optimize:clear'],
            'optimize' => ['optimize'],
            'migrate' => ['migrate', '--force'],
            'queue_restart' => ['queue:restart'],
            default => throw new RuntimeException('Unsupported action.'),
        };
        $this->run($project, array_merge([$php, 'artisan'], $args, ['--no-interaction']), $project['app'], 600, false);
    }
}
