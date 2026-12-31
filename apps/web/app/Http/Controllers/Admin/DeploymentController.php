<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Deployment\ProjectRules;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class DeploymentController extends Controller
{
    private function authorizeOwner(Request $request): void
    {
        abort_unless(config('deployments.enabled') && $request->user()?->role === 'admin'
            && (string) config('deployments.owner_id') !== ''
            && (string) config('deployments.owner_id') === (string) $request->user()->getAuthIdentifier(), 403);
    }

    public function index(Request $request)
    {
        $this->authorizeOwner($request);
        return response()->view('admin.deployments.index', [
            'actions' => ProjectRules::ACTIONS,
            'scanMinutes' => max(1, min(60, (int) config('deployments.scan_minutes'))),
        ])->header('Cache-Control', 'no-store');
    }

    public function data(Request $request)
    {
        $this->authorizeOwner($request);
        $projects = DB::table('deployment_projects')->orderBy('relative_path')->limit(250)->get()->map(function ($project) {
            $project->actions = json_decode($project->actions ?: '[]', true) ?: [];
            $project->stale = !$project->checked_at || Carbon::parse($project->checked_at)->lt(now()->subMinutes(15));
            if ($project->stale || !config('deployments.execution_enabled') || !config('deployments.approval_hash')) $project->actions = [];
            return $project;
        });
        $jobs = DB::table('deployment_jobs')->orderByDesc('id')->limit(30)->get()->map(function ($job) {
            $job->steps = json_decode($job->steps ?: '[]', true) ?: [];
            return $job;
        });
        return response()->json(['projects' => $projects, 'jobs' => $jobs,
            'scan' => DB::table('deployment_scan_state')->where('id', 1)->first(),
            'execution_enabled' => (bool) config('deployments.execution_enabled'), 'server_time' => now()->toIso8601String()])
            ->header('Cache-Control', 'no-store');
    }

    public function requestScan(Request $request)
    {
        $this->authorizeOwner($request);
        DB::table('deployment_scan_state')->upsert([
            ['id' => 1, 'requested_at' => now()],
        ], ['id'], ['requested_at']);
        return response()->json(['message' => 'Scan requested for the next scheduler run.'], 202);
    }

    public function queue(Request $request)
    {
        $this->authorizeOwner($request);
        abort_unless(config('deployments.execution_enabled'), 403, 'Execution is disabled on this host.');
        $data = $request->validate([
            'project_id' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'action' => ['required', Rule::in(array_keys(ProjectRules::ACTIONS))],
            'local_sha' => ['required', 'string', 'regex:/^[a-f0-9]{40}$/D'],
            'remote_sha' => ['nullable', 'string', 'regex:/^[a-f0-9]{40}$/D'],
            'password' => ['required', 'string', 'max:1024'],
            'backup_confirmed' => ['sometimes', 'boolean'],
            'confirm' => ['accepted'],
        ]);
        $hash = (string) config('deployments.approval_hash');
        abort_unless($hash !== '' && password_verify($data['password'], $hash), 403, 'Deployment passphrase did not match.');
        if (ProjectRules::migrates($data['action']) && empty($data['backup_confirmed'])) {
            abort(422, 'Create and verify a database backup before requesting a migration.');
        }
        $id = DB::transaction(function () use ($data, $request) {
            $project = DB::table('deployment_projects')->where('id', $data['project_id'])->lockForUpdate()->first();
            abort_unless($project && $project->approved && $project->checked_at
                && Carbon::parse($project->checked_at)->gte(now()->subMinutes(15))
                && in_array($project->status, ['current', 'update_or_divergence'], true)
                && in_array($data['action'], json_decode($project->actions ?: '[]', true) ?: [], true)
                && $project->local_sha === $data['local_sha'], 409, 'Project needs a fresh scan or is not authorized.');
            if (ProjectRules::pulls($data['action'])) {
                abort_unless(ProjectRules::validSha($data['remote_sha'] ?? null)
                    && $project->remote_sha === $data['remote_sha']
                    && $project->local_sha !== $project->remote_sha, 409, 'Review a newer remote revision first.');
            }
            abort_if(DB::table('deployment_jobs')->where('project_id', $project->id)->whereIn('status', ['queued', 'running'])->exists(), 409, 'This project already has a pending deployment.');
            return DB::table('deployment_jobs')->insertGetId([
                'project_id' => $project->id, 'project_path' => $project->relative_path,
                'actor_id' => $request->user()->getAuthIdentifier(), 'action' => $data['action'],
                'repository' => $project->repository, 'branch' => $project->branch,
                'local_sha' => $data['local_sha'], 'remote_sha' => ProjectRules::pulls($data['action']) ? $data['remote_sha'] : null,
                'backup_confirmed' => !empty($data['backup_confirmed']), 'status' => 'queued',
                'steps' => '[]', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return response()->json(['id' => $id, 'message' => 'Queued for the private CLI worker.'], 202)->header('Cache-Control', 'no-store');
    }
}
