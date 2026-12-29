<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Fixtures\RecordingElasticsearchClient;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;

abstract class TestCase extends BaseTestCase
{
    use LazilyRefreshDatabase;

    /**
     * Binds a no-op Elasticsearch client the moment the application exists.
     *
     * elastic-audit indexes activity/HTTP logs to a real Elasticsearch cluster
     * via queued jobs; under the `sync` test queue those run in-process. As of
     * package v4 activity jobs dispatch after-commit, so any model persisted
     * inside an application DB::transaction() (e.g. OrderRepository::create())
     * fires the job the moment that transaction commits. The no-op client keeps
     * incidental audit writes from ever requiring a live cluster. Tests that
     * assert on indexed documents rebind their own recorder in ElasticAuditTestCase.
     *
     * It is bound here and not in setUp() because trait setup comes in between:
     * an eager RefreshDatabase migrates there, which boots the console, and
     * anything built at that point keeps the client bound at that moment.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $app->instance(LogElasticsearchClientInterface::class, new RecordingElasticsearchClient);

        return $app;
    }
}
