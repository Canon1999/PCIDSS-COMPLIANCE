<?php

namespace Tests\Feature;

use Tests\TestCase;

class DeploymentReadinessTest extends TestCase
{
    public function test_readiness_rejects_testing_environment_without_dumping_configuration(): void
    {
        $this->artisan('pci-lite:deployment-check')
            ->expectsOutput('Deployment configuration rejected.')
            ->assertExitCode(1);
    }
}
