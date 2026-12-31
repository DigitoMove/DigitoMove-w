<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Deployment\DeploymentRunner;
use App\Services\Deployment\ProjectRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class DeploymentWorkerTest extends TestCase
{
    use RefreshDatabase;

    private string $fixture = '';
    private string $repo;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = sys_get_temp_dir().'/deployment-fixture-'.bin2hex(random_bytes(8));
        $this->repo = $this->fixture.'/domains/example';
        mkdir($this->repo.'/.git', 0700, true);
        mkdir($this->fixture.'/domains/unapproved/.git', 0700, true);
        file_put_contents($this->repo.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->repo.'/.git/config', "[remote \"origin\"]\n url = https://fixture-user:fixture-only-token@github.com/DigitoMove/demo.git\n");
        file_put_contents($this->repo.'/.git/local', str_repeat('a', 40));
        file_put_contents($this->repo.'/.git/remote', str_repeat('b', 40));
        file_put_contents($this->repo.'/artisan', '<?php // fixture only');
        file_put_contents($this->repo.'/composer.json', '{}');
        $git = $this->fixture.'/fake-git';
        // Process-level fixture: records fixed argv and models a remote moving between preview and fetch.
        file_put_contents($git, <<<'SH'
#!/bin/sh
while [ "$1" = "-c" ]; do shift 2; done
case "$1 $2" in
  "rev-parse --show-toplevel") pwd ;;
  "remote get-url") echo https://fixture-user:fixture-only-token@github.com/DigitoMove/demo.git ;;
  "symbolic-ref --short") echo main ;;
  "rev-parse HEAD") cat .git/local ;;
  "rev-parse FETCH_HEAD") cat .git/fetched ;;
  "status --porcelain") if [ -f .git/dirty ]; then echo ' M changed'; fi ;;
  "ls-remote --exit-code") printf '%s\trefs/heads/main\n' "$(cat .git/remote)" ;;
  "fetch --no-tags") cp .git/remote .git/fetched ;;
  "merge-base --is-ancestor") if [ -f .git/diverged ]; then exit 1; fi ;;
  "merge --ff-only") cp .git/fetched .git/local; touch .git/merge-called ;;
  *) exit 99 ;;
esac
SH);
        chmod($git, 0700);
        $php = $this->fixture.'/fake-php';
        file_put_contents($php, <<<'SH'
#!/bin/sh
# Fail if the dashboard's test database or app key leaked to target processes.
if [ -n "$DB_DATABASE" ] || [ -n "$APP_KEY" ]; then exit 91; fi
[ "$1" = artisan ] && [ "$2" = optimize:clear ] && [ "$3" = --no-interaction ] || exit 92
if [ -d .git ]; then touch .git/clear-called; else touch clear-called; fi
SH);
        chmod($php, 0700);
        $manifest = $this->fixture.'/approved.json';
        file_put_contents($manifest, json_encode(['example' => [
            'repository' => 'DigitoMove/demo', 'branch' => 'main', 'laravel' => '.',
            'php' => $php, 'actions' => ['pull', 'clear'],
        ]]));
        chmod($manifest, 0600);
        $this->owner = User::factory()->create(['role' => 'admin']);
        config(['deployments.enabled' => true, 'deployments.execution_enabled' => true,
            'deployments.owner_id' => $this->owner->id, 'deployments.approval_hash' => password_hash('fixture-passphrase', PASSWORD_BCRYPT),
            'deployments.domains_root' => $this->fixture.'/domains', 'deployments.manifest' => $manifest, 'deployments.git' => $git]);
    }

    protected function tearDown(): void
    {
        if ($this->fixture !== '') File::deleteDirectory($this->fixture);
        parent::tearDown();
    }

    private function queue(string $action = 'pull'): void
    {
        $p = DB::table('deployment_projects')->where('relative_path','example')->first();
        $this->actingAs($this->owner)->postJson('/admin/deployments/queue', [
            'project_id' => $p->id, 'config_revision'=>$p->config_revision, 'local_sha' => $p->local_sha, 'remote_sha' => $p->remote_sha,
            'action' => $action, 'password' => 'fixture-passphrase', 'confirm' => true,
        ])->assertAccepted();
    }

    public function test_scan_discovers_and_worker_applies_only_reviewed_fast_forward(): void
    {
        $runner = new DeploymentRunner(new ProjectRegistry());
        $this->assertSame(2, $runner->scan(true));
        $this->actingAs($this->owner)->getJson('/admin/deployments/data')->assertOk()->assertDontSee('fixture-only-token');
        $this->assertDatabaseHas('deployment_projects', ['relative_path'=>'unapproved', 'status'=>'unregistered', 'approved'=>false]);
        $this->assertDatabaseHas('deployment_projects', ['relative_path'=>'example','status'=>'update_or_divergence',
            'local_sha'=>str_repeat('a',40), 'remote_sha'=>str_repeat('b',40), 'approved'=>true]);
        $this->queue();
        $this->assertFileDoesNotExist($this->repo.'/.git/merge-called');
        $this->assertTrue($runner->work());
        $this->assertFileExists($this->repo.'/.git/merge-called');
        $this->assertSame(str_repeat('b',40), file_get_contents($this->repo.'/.git/local'));
        $this->assertDatabaseHas('deployment_jobs', ['status'=>'succeeded', 'action'=>'pull']);
        $this->assertFalse($runner->work());
        $runner->scan(true);
        $this->assertDatabaseHas('deployment_projects', ['relative_path'=>'example','status'=>'current']);
        $this->queue('clear');
        $this->assertTrue($runner->work());
        $this->assertFileExists($this->repo.'/.git/clear-called');
        $this->assertDatabaseHas('deployment_jobs', ['status'=>'succeeded','action'=>'clear']);
    }

    public function test_remote_change_after_approval_stops_before_merge(): void
    {
        $runner = new DeploymentRunner(new ProjectRegistry());
        $runner->scan(true);
        $this->queue();
        file_put_contents($this->repo.'/.git/remote', str_repeat('c', 40));
        $this->assertTrue($runner->work());
        $this->assertFileDoesNotExist($this->repo.'/.git/merge-called');
        $this->assertSame(str_repeat('a',40), file_get_contents($this->repo.'/.git/local'));
        $this->assertDatabaseHas('deployment_jobs', ['status'=>'failed', 'action'=>'pull']);
    }

    public function test_divergent_or_dirty_checkout_stops_before_merge(): void
    {
        $runner = new DeploymentRunner(new ProjectRegistry());
        $runner->scan(true);
        $this->queue();
        touch($this->repo.'/.git/diverged');
        $this->assertTrue($runner->work());
        $this->assertFileDoesNotExist($this->repo.'/.git/merge-called');
        $this->assertDatabaseHas('deployment_jobs', ['status'=>'failed', 'action'=>'pull']);
        unlink($this->repo.'/.git/diverged');
        touch($this->repo.'/.git/dirty');
        $runner->scan(true);
        $this->assertDatabaseHas('deployment_projects', ['relative_path'=>'example','status'=>'dirty']);
    }

    private function monorepoFixture(): DeploymentRunner
    {
        mkdir($this->repo.'/apps/web',0700,true);
        rename($this->repo.'/artisan',$this->repo.'/apps/web/artisan');
        rename($this->repo.'/composer.json',$this->repo.'/apps/web/composer.json');
        mkdir($this->repo.'/apps/hidden',0700,true);
        symlink($this->repo.'/apps/web',$this->repo.'/apps/linked');
        config(['deployments.ui_registration_enabled'=>true, 'deployments.manifest'=>'',
            'deployments.runtime_profiles'=>['fixture'=>['label'=>'Fixture PHP','php'=>$this->fixture.'/fake-php']]]);
        $runner = new DeploymentRunner(new ProjectRegistry());
        $runner->scan(true);
        return $runner;
    }

    private function settingsPayload(array $overrides=[]): array
    {
        $p = DB::table('deployment_projects')->where('relative_path','example')->first();
        return array_replace([
            'project_id'=>$p->id,'repository'=>$p->detected_repository,'branch'=>$p->detected_branch,
            'application_path'=>'apps/web','runtime_profile'=>'fixture','actions'=>['pull','clear'],
            'enabled'=>true,'password'=>'fixture-passphrase','confirm'=>true,
        ],$overrides);
    }

    public function test_owner_registers_detected_monorepo_subfolder_entirely_in_interface(): void
    {
        $runner=$this->monorepoFixture();
        $p=DB::table('deployment_projects')->where('relative_path','example')->first();
        $paths=array_column(json_decode($p->application_roots,true),'path');
        $this->assertContains('apps/web',$paths);
        $this->assertNotContains('apps/linked',$paths);
        $this->assertSame('unregistered',$p->status);
        $this->actingAs($this->owner)->getJson('/admin/deployments/data')->assertOk()->assertJsonPath('registration_enabled',true);
        $this->postJson('/admin/deployments/settings',$this->settingsPayload())->assertAccepted();
        $this->assertDatabaseHas('deployment_registrations',['project_id'=>$p->id,'application_path'=>'apps/web','enabled'=>true]);
        $this->assertDatabaseCount('deployment_jobs',0); // Registering is never deployment.
        $runner->scan(true);
        $this->assertDatabaseHas('deployment_projects',['relative_path'=>'example','application_path'=>'apps/web','approved'=>true,'configuration_source'=>'interface']);
        $this->queue('clear');
        $this->postJson('/admin/deployments/settings',$this->settingsPayload(['enabled'=>false]))->assertStatus(409);
        $this->assertTrue($runner->work());
        $this->assertFileExists($this->repo.'/apps/web/clear-called');
        $this->assertFileDoesNotExist($this->repo.'/.git/clear-called');
        $this->assertDatabaseHas('deployment_jobs',['action'=>'clear','status'=>'succeeded']);
        $runner->scan(true);
        $this->postJson('/admin/deployments/settings',$this->settingsPayload(['enabled'=>false]))->assertAccepted();
        $runner->scan(true);
        $this->assertDatabaseHas('deployment_projects',['relative_path'=>'example','approved'=>false,'status'=>'unregistered']);
    }

    public function test_registration_rejects_unknown_folders_binaries_and_invalid_approval(): void
    {
        $this->monorepoFixture();
        $other=User::factory()->create(['role'=>'admin']);
        $this->actingAs($other)->postJson('/admin/deployments/settings',$this->settingsPayload())->assertForbidden();
        $this->actingAs($this->owner)->postJson('/admin/deployments/settings',$this->settingsPayload(['application_path'=>'../../private']))->assertUnprocessable();
        $this->postJson('/admin/deployments/settings',$this->settingsPayload(['runtime_profile'=>'/bin/sh']))->assertUnprocessable();
        $this->postJson('/admin/deployments/settings',$this->settingsPayload(['password'=>'wrong']))->assertForbidden();
        $this->postJson('/admin/deployments/settings',$this->settingsPayload(['actions'=>['migrate:fresh']]))->assertUnprocessable();
        $this->assertDatabaseCount('deployment_registrations',0);
    }

    public function test_worker_rejects_tampered_registration_and_stale_configuration_revision(): void
    {
        $runner=$this->monorepoFixture();
        $this->actingAs($this->owner)->postJson('/admin/deployments/settings',$this->settingsPayload())->assertAccepted();
        $runner->scan(true);
        $this->queue('clear');
        // A database-only tamper must not authorize a different directory.
        DB::table('deployment_registrations')->update(['application_path'=>'.']);
        $this->assertTrue($runner->work());
        $this->assertFileDoesNotExist($this->repo.'/apps/web/clear-called');
        $this->assertDatabaseHas('deployment_jobs',['status'=>'failed','action'=>'clear']);
    }

    public function test_scan_cadence_saved_in_interface_without_changing_environment(): void
    {
        $this->monorepoFixture();
        $this->actingAs($this->owner)->postJson('/admin/deployments/preferences',[
            'scan_minutes'=>30,'password'=>'fixture-passphrase'
        ])->assertOk();
        $this->assertDatabaseHas('deployment_scan_state',['id'=>1,'interval_minutes'=>30]);
        $this->getJson('/admin/deployments/data')->assertOk()->assertJsonPath('scan_minutes',30);
    }
}
