<?php

namespace App\Console\Commands;

use App\Services\Deployment\DeploymentRunner;
use Illuminate\Console\Command;

class DeploymentScan extends Command
{
    protected $signature = 'deployments:scan {--force : Run immediately regardless of the scan interval}';
    protected $description = 'Discover hosting account checkouts and update approved repository status';

    public function handle(DeploymentRunner $runner): int
    {
        $this->info('Projects checked: '.$runner->scan((bool) $this->option('force')));
        return self::SUCCESS;
    }
}
