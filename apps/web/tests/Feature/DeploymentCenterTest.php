<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Deployment\ProjectRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeploymentCenterTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $owner = User::factory()->create(['role' => 'admin']);
        config([
            'deployments.enabled' => true, 'deployments.execution_enabled' => true,
            'deployments.owner_id' => $owner->id, 'deployments.approval_hash' => password_hash('test-deployment-passphrase', PASSWORD_BCRYPT),
        ]);
        return $owner;
    }

    private function project(array $overrides = []): array
    {
        $data = array_replace([
            'id' => hash('sha256', 'demo.test'), 'relative_path' => 'demo.test',
            'repository' => 'digitomove/demo', 'branch' => 'main',
            'config_revision' => str_repeat('d',64), 'local_sha' => str_repeat('a', 40), 'remote_sha' => str_repeat('b', 40),
            'status' => 'update_or_divergence', 'approved' => true,
            'actions' => json_encode(array_keys(ProjectRules::ACTIONS)),
            'checked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ], $overrides);
        DB::table('deployment_projects')->insert($data);
        return $data;
    }

    private function payload(array $p, array $overrides = []): array
    {
        return array_replace([
            'project_id' => $p['id'], 'config_revision'=>$p['config_revision'], 'action' => 'pull', 'local_sha' => $p['local_sha'],
            'remote_sha' => $p['remote_sha'], 'password' => 'test-deployment-passphrase', 'confirm' => true,
        ], $overrides);
    }

    public function test_dashboard_disabled_by_default_and_only_configured_owner_can_access(): void
    {
        $owner = $this->owner();
        $this->get('/admin/deployments')->assertRedirect('/login');
        $other = User::factory()->create(['role' => 'admin']);
        $this->actingAs($other)->get('/admin/deployments/data')->assertForbidden();
        $this->actingAs($owner)->get('/admin/deployments')->assertOk()->assertSee('Deployment Center');
        config(['deployments.enabled' => false]);
        $this->get('/admin/deployments')->assertForbidden();
    }

    public function test_owner_queues_only_fixed_authorized_actions_without_running_a_process(): void
    {
        $owner = $this->owner();
        $p = $this->project();
        $this->actingAs($owner)->getJson('/admin/deployments/data')->assertOk()->assertJsonPath('projects.0.relative_path', 'demo.test');
        $this->postJson('/admin/deployments/queue', $this->payload($p))->assertAccepted();
        $this->assertDatabaseHas('deployment_jobs', ['status' => 'queued', 'actor_id' => $owner->id,
            'action' => 'pull', 'repository' => 'digitomove/demo', 'branch' => 'main', 'remote_sha' => $p['remote_sha']]);
        $this->postJson('/admin/deployments/queue', $this->payload($p))->assertStatus(409);
        $this->assertDatabaseCount('deployment_jobs', 1);
        $this->postJson('/admin/deployments/scan')->assertAccepted();
        $this->assertDatabaseHas('deployment_scan_state', ['id' => 1]);
    }

    public function test_wrong_passphrase_unknown_action_and_unreviewed_commit_are_rejected(): void
    {
        $owner = $this->owner();
        $p = $this->project();
        $this->actingAs($owner)->postJson('/admin/deployments/queue', $this->payload($p, ['password' => 'incorrect']))->assertForbidden();
        $this->postJson('/admin/deployments/queue', $this->payload($p, ['action' => 'migrate:fresh']))->assertUnprocessable();
        $this->postJson('/admin/deployments/queue', $this->payload($p, ['remote_sha' => str_repeat('c', 40)]))->assertStatus(409);
        $this->assertDatabaseCount('deployment_jobs', 0);
    }

    public function test_migrations_require_backup_and_execution_switch(): void
    {
        $owner = $this->owner();
        $p = $this->project();
        $this->actingAs($owner)->postJson('/admin/deployments/queue', $this->payload($p, ['action' => 'migrate']))->assertUnprocessable();
        config(['deployments.execution_enabled' => false]);
        $this->postJson('/admin/deployments/queue', $this->payload($p, ['action' => 'migrate', 'backup_confirmed' => true]))->assertForbidden();
        $this->assertDatabaseCount('deployment_jobs', 0);
        config(['deployments.execution_enabled' => true]);
        $this->postJson('/admin/deployments/queue', $this->payload($p, ['action' => 'migrate', 'backup_confirmed' => true]))->assertAccepted();
        $this->assertDatabaseHas('deployment_jobs', ['action' => 'migrate', 'backup_confirmed' => true, 'status' => 'queued']);
    }

    public function test_discovered_dirty_and_stale_checkouts_cannot_execute(): void
    {
        $owner = $this->owner();
        $p = $this->project(['approved' => false, 'status' => 'unregistered']);
        $this->actingAs($owner)->postJson('/admin/deployments/queue', $this->payload($p))->assertStatus(409);
        DB::table('deployment_projects')->where('id', $p['id'])->update(['approved' => true, 'status' => 'dirty']);
        $this->postJson('/admin/deployments/queue', $this->payload($p))->assertStatus(409);
        DB::table('deployment_projects')->where('id', $p['id'])->update(['status' => 'current', 'checked_at' => now()->subHour()]);
        $this->postJson('/admin/deployments/queue', $this->payload($p))->assertStatus(409);
        $this->assertDatabaseCount('deployment_jobs', 0);
    }
}
