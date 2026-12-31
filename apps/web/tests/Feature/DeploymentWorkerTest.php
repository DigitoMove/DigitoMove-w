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
        file_put_contents($this->repo.'/.git/config', "[remote \"origin\"]\n url = git@github.com:DigitoMove/demo.git\n");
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
  "remote get-url") echo git@github.com:DigitoMove/demo.git ;;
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
touch .git/clear-called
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
            'project_id' => $p->id, 'local_sha' => $p->local_sha, 'remote_sha' => $p->remote_sha,
            'action' => $action, 'password' => 'fixture-passphrase', 'confirm' => true,
        ])->assertAccepted();
    }

    public function test_scan_discovers_and_worker_applies_only_reviewed_fast_forward(): void
    {
        $runner = new DeploymentRunner(new ProjectRegistry());
        $this->assertSame(2, $runner->scan(true));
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
}
