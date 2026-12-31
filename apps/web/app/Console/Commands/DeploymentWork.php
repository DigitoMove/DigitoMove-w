<?php

namespace App\Console\Commands;

use App\Services\Deployment\DeploymentRunner;
use Illuminate\Console\Command;

class DeploymentWork extends Command
{
    protected $signature = 'deployments:work';
    protected $description = 'Process one explicitly authorized, fixed deployment workflow';

    public function handle(DeploymentRunner $runner): int
    {
        if ($runner->work()) $this->info('Deployment request processed; review its status.');
        return self::SUCCESS;
    }
}
