<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Deployment\ProjectRules;
use App\Services\Deployment\RegistrationRules;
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

    private function scanInterval(): int
    {
        return max(1, min(60, (int) (DB::table('deployment_scan_state')->where('id',1)->value('interval_minutes') ?? config('deployments.scan_minutes'))));
    }

    private function freshMinutes(): int
    {
        return max(15, $this->scanInterval() * 2 + 5);
    }

    private function authorizePassphrase(array $data): void
    {
        $hash = (string) config('deployments.approval_hash');
        abort_unless($hash !== '' && password_verify($data['password'], $hash), 403, 'Deployment passphrase did not match.');
    }

    public function index(Request $request)
    {
        $this->authorizeOwner($request);
        return response()->view('admin.deployments.index', [
            'actions' => ProjectRules::ACTIONS,
            'scanMinutes' => $this->scanInterval(),
        ])->header('Cache-Control', 'no-store');
    }

    public function data(Request $request)
    {
        $this->authorizeOwner($request);
        $registrations = DB::table('deployment_registrations')->get()->keyBy('project_id');
        $freshMinutes = $this->freshMinutes();
        $projects = DB::table('deployment_projects')->orderBy('relative_path')->limit(250)->get()->map(function ($project) use ($registrations,$freshMinutes) {
            $project->actions = json_decode($project->actions ?: '[]', true) ?: [];
            $project->stale = !$project->checked_at || Carbon::parse($project->checked_at)->lt(now()->subMinutes($freshMinutes));
            $project->application_roots = json_decode($project->application_roots ?: '[]',true) ?: [];
            $record = $registrations->get($project->id);
            $project->registration = $record ? ['application_path'=>$record->application_path,'runtime_profile'=>$record->runtime_profile,
                'actions'=>json_decode($record->actions,true) ?: [],'enabled'=>(bool)$record->enabled] : null;
            $project->settings_ready = !$project->stale && !$project->self_locked && $project->detected_repository && $project->detected_branch && !empty($project->application_roots);
            if ($project->stale || !config('deployments.execution_enabled') || !config('deployments.approval_hash')) $project->actions = [];
            return $project;
        });
        $jobs = DB::table('deployment_jobs')->orderByDesc('id')->limit(30)->get()->map(function ($job) {
            $job->steps = json_decode($job->steps ?: '[]', true) ?: [];
            return $job;
        });
        $scan = DB::table('deployment_scan_state')->where('id', 1)->first();
        $settingsHistory = DB::table('deployment_settings_audit')->orderByDesc('id')->limit(15)->get()->map(function ($row) {
            return ['action'=>$row->action,'details'=>json_decode($row->details,true),'created_at'=>$row->created_at];
        });
        return response()->json(['projects' => $projects, 'jobs' => $jobs,
            'scan' => $scan, 'scan_minutes'=>$this->scanInterval(),
            'runtime_profiles'=>json_decode($scan?->runtime_profiles ?: '[]',true) ?: [],
            'registration_enabled'=>(bool) config('deployments.ui_registration_enabled') && (bool) config('deployments.approval_hash'),
            'settings_history'=>$settingsHistory,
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

    public function configure(Request $request)
    {
        $this->authorizeOwner($request);
        abort_unless(config('deployments.ui_registration_enabled'),403,'Interface registration is disabled by the hosting owner.');
        $data = $request->validate([
            'project_id'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'repository'=>['required','string','max:160'],
            'branch'=>['required','string','max:120'],
            'application_path'=>['required','string','max:240'],
            'runtime_profile'=>['required','string','max:40'],
            'actions'=>['present','array','max:12'],
            'actions.*'=>[Rule::in(array_keys(ProjectRules::ACTIONS))],
            'enabled'=>['required','boolean'],
            'password'=>['required','string','max:1024'],
            'confirm'=>['accepted'],
        ]);
        $this->authorizePassphrase($data);
        DB::transaction(function () use ($data,$request) {
            $project = DB::table('deployment_projects')->where('id',$data['project_id'])->lockForUpdate()->first();
            abort_unless($project && !$project->self_locked && $project->checked_at
                && Carbon::parse($project->checked_at)->gte(now()->subMinutes($this->freshMinutes()))
                && $project->detected_repository === $data['repository'] && $project->detected_branch === $data['branch']
                && ProjectRules::githubRepository('https://github.com/'.$data['repository']) === $data['repository']
                && ProjectRules::validBranch($data['branch'])
                && ProjectRules::validRelative($project->relative_path),409,'Checkout or branch changed. Run a new scan.');
            abort_if(DB::table('deployment_jobs')->where('project_id',$project->id)->whereIn('status',['queued','running'])->exists(),409,'Wait for the pending deployment to finish.');
            $candidate = collect(json_decode($project->application_roots ?: '[]',true))->firstWhere('path',$data['application_path']);
            $profiles = json_decode(DB::table('deployment_scan_state')->where('id',1)->value('runtime_profiles') ?: '[]',true);
            $profile = $profiles[$data['runtime_profile']] ?? null;
            abort_unless($candidate && $profile,422,'Choose a detected application folder and server runtime.');
            $actions = $data['enabled'] ? RegistrationRules::validatedActions($data['actions'],RegistrationRules::allowed($candidate,$profile)) : [];
            abort_if($data['enabled'] && !$actions,422,'Choose supported actions and all required workflow steps.');
            $record = [
                'project_id'=>$project->id,'relative_path'=>$project->relative_path,
                'repository'=>$data['repository'],'branch'=>$data['branch'],'application_path'=>$data['application_path'],
                'runtime_profile'=>$data['runtime_profile'],'actions'=>json_encode($actions),
                'actor_id'=>$request->user()->getAuthIdentifier(),'enabled'=>(int)$data['enabled'],
            ];
            $record['signature'] = RegistrationRules::signature($record);
            abort_unless($record['signature'] !== '',403,'Deployment approval is not configured.');
            DB::table('deployment_registrations')->upsert([array_merge($record,['created_at'=>now(),'updated_at'=>now()])],
                ['project_id'],array_merge(array_keys($record),['updated_at']));
            DB::table('deployment_settings_audit')->insert(['project_id'=>$project->id,'actor_id'=>$record['actor_id'],
                'action'=>$record['enabled'] ? 'register_project' : 'disable_project',
                'details'=>json_encode(['checkout'=>$record['relative_path'],'application_path'=>$record['application_path'],
                    'repository'=>$record['repository'],'branch'=>$record['branch'],'runtime'=>$record['runtime_profile'],'actions'=>$actions]),
                'created_at'=>now()]);
            DB::table('deployment_projects')->where('id',$project->id)->update([
                'status'=>'refresh_required','approved'=>false,'actions'=>'[]','config_revision'=>null,'updated_at'=>now(),
            ]);
            DB::table('deployment_scan_state')->upsert([['id'=>1,'requested_at'=>now()]],['id'],['requested_at']);
        });
        return response()->json(['message'=>'Project settings saved. The CLI scanner will verify the checkout before actions are available.'],202);
    }

    public function preferences(Request $request)
    {
        $this->authorizeOwner($request);
        $data = $request->validate(['scan_minutes'=>['required','integer','min:1','max:60'],'password'=>['required','string','max:1024']]);
        $this->authorizePassphrase($data);
        DB::transaction(function () use ($data,$request) {
            DB::table('deployment_scan_state')->upsert([['id'=>1,'interval_minutes'=>$data['scan_minutes'],'requested_at'=>now()]],['id'],['interval_minutes','requested_at']);
            DB::table('deployment_settings_audit')->insert(['actor_id'=>$request->user()->getAuthIdentifier(),'action'=>'scan_interval',
                'details'=>json_encode(['minutes'=>$data['scan_minutes']]),'created_at'=>now()]);
        });
        return response()->json(['message'=>'Scan frequency updated.']);
    }

    public function queue(Request $request)
    {
        $this->authorizeOwner($request);
        abort_unless(config('deployments.execution_enabled'), 403, 'Execution is disabled on this host.');
        $data = $request->validate([
            'project_id' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'config_revision'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'action' => ['required', Rule::in(array_keys(ProjectRules::ACTIONS))],
            'local_sha' => ['required', 'string', 'regex:/^[a-f0-9]{40}$/D'],
            'remote_sha' => ['nullable', 'string', 'regex:/^[a-f0-9]{40}$/D'],
            'password' => ['required', 'string', 'max:1024'],
            'backup_confirmed' => ['sometimes', 'boolean'],
            'confirm' => ['accepted'],
        ]);
        $this->authorizePassphrase($data);
        if (ProjectRules::migrates($data['action']) && empty($data['backup_confirmed'])) {
            abort(422, 'Create and verify a database backup before requesting a migration.');
        }
        $id = DB::transaction(function () use ($data, $request) {
            $project = DB::table('deployment_projects')->where('id', $data['project_id'])->lockForUpdate()->first();
            abort_unless($project && $project->approved && $project->checked_at
                && Carbon::parse($project->checked_at)->gte(now()->subMinutes($this->freshMinutes()))
                && in_array($project->status, ['current', 'update_or_divergence'], true)
                && in_array($data['action'], json_decode($project->actions ?: '[]', true) ?: [], true)
                && $project->config_revision === $data['config_revision'] && $project->local_sha === $data['local_sha'], 409, 'Project needs a fresh scan or is not authorized.');
            if (ProjectRules::pulls($data['action'])) {
                abort_unless(ProjectRules::validSha($data['remote_sha'] ?? null)
                    && $project->remote_sha === $data['remote_sha']
                    && $project->local_sha !== $project->remote_sha, 409, 'Review a newer remote revision first.');
            }
            abort_if(DB::table('deployment_jobs')->where('project_id', $project->id)->whereIn('status', ['queued', 'running'])->exists(), 409, 'This project already has a pending deployment.');
            return DB::table('deployment_jobs')->insertGetId([
                'project_id' => $project->id, 'project_path' => $project->relative_path,
                'actor_id' => $request->user()->getAuthIdentifier(), 'action' => $data['action'],
                'repository' => $project->repository, 'branch' => $project->branch, 'config_revision'=>$project->config_revision, 'application_path'=>$project->application_path,
                'local_sha' => $data['local_sha'], 'remote_sha' => ProjectRules::pulls($data['action']) ? $data['remote_sha'] : null,
                'backup_confirmed' => !empty($data['backup_confirmed']), 'status' => 'queued',
                'steps' => '[]', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return response()->json(['id' => $id, 'message' => 'Queued for the private CLI worker.'], 202)->header('Cache-Control', 'no-store');
    }
}
