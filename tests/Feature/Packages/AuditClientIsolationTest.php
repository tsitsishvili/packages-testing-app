<?php

declare(strict_types=1);

namespace Tests\Feature\Packages;

use Tests\Fixtures\RecordingElasticsearchClient;
use Tests\TestCase;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;

/**
 * Covers the base test case's promise that no test reaches a live Elasticsearch cluster.
 */
class AuditClientIsolationTest extends TestCase
{
    private LogElasticsearchClientInterface $clientDuringTraitSetup;

    /**
     * Trait setup is where an eager RefreshDatabase migrates, which boots the console. Whatever
     * is built there keeps the client bound at that moment.
     */
    protected function setUpTraits(): array
    {
        $this->clientDuringTraitSetup = $this->app->make(LogElasticsearchClientInterface::class);

        return parent::setUpTraits();
    }

    public function test_the_no_op_client_is_already_bound_when_trait_setup_runs(): void
    {
        $this->assertInstanceOf(RecordingElasticsearchClient::class, $this->clientDuringTraitSetup);
    }
}
