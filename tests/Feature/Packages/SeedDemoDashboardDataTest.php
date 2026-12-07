<?php

declare(strict_types=1);

namespace Tests\Feature\Packages;

use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Tsitsishvili\ElasticAudit\Services\MetricsIndexer;
use Tsitsishvili\ElasticAudit\Services\ProfileIndexer;

/**
 * Covers `php artisan demo:seed`: the demo traffic behind dashboard recordings must stay apart from
 * what the application really logged, and must pass through the package's redaction like real capture.
 */
class SeedDemoDashboardDataTest extends ElasticAuditTestCase
{
    private const DEMO_SERVICES = ['storefront', 'backoffice', 'worker'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->forgetInstance(MetricsIndexer::class);
        $this->app->forgetInstance(ProfileIndexer::class);
        $this->es->aliasExists = true;

        // A weekday afternoon: with the command's fixed seed the run is the same every time, and it
        // includes backoffice edits, which a weekend would leave out.
        Carbon::setTestNow('2026-12-02 15:20:00');
    }

    protected function tearDown(): void
    {
        // PHPUnit keeps every test object until the run ends, and each of these records thousands of documents.
        $this->es->bulkCalls = [];
        $this->es->indexCalls = [];

        parent::tearDown();
    }

    public function test_it_refuses_to_run_before_the_indexes_exist(): void
    {
        $this->es->aliasExists = false;

        $this->artisan('demo:seed', ['--days' => 1])
            ->expectsOutputToContain('Missing write aliases')
            ->assertFailed();

        $this->assertSame([], $this->es->bulkCalls);
        $this->assertSame([], $this->es->deleteByQueryCalls);
    }

    public function test_it_writes_backdated_documents_under_the_demo_service_names_only(): void
    {
        $this->artisan('demo:seed', ['--days' => 1])->assertSuccessful();

        $documents = $this->bulkDocuments();
        $this->assertGreaterThan(500, count($documents));

        $services = array_values(array_unique(array_map(fn (array $document): string => $document['service']['name'], $documents)));
        sort($services);
        $this->assertSame(['backoffice', 'storefront', 'worker'], $services);
        $this->assertNotContains(config('app.name'), $services);

        $timestamps = array_map(fn (array $document): string => $document['@timestamp'], $documents);
        $this->assertGreaterThanOrEqual('2026-12-01T15:00:00.000Z', min($timestamps));
        $this->assertLessThanOrEqual('2026-12-02T15:20:00.000Z', max($timestamps));

        // Every subsystem gets data: HTTP logs, activity events, transactions and their spans.
        $this->assertNotEmpty(array_filter($documents, fn (array $document): bool => isset($document['provider'])));
        $this->assertNotEmpty(array_filter($documents, fn (array $document): bool => isset($document['actor'])));
        $this->assertNotEmpty(array_filter($documents, fn (array $document): bool => ($document['kind'] ?? null) === 'transaction'));
        $this->assertNotEmpty(array_filter($documents, fn (array $document): bool => ($document['kind'] ?? null) === 'span'));
    }

    public function test_demo_payloads_are_redacted_like_real_capture(): void
    {
        $this->artisan('demo:seed', ['--days' => 1])->assertSuccessful();

        $stored = (string) json_encode($this->bulkDocuments());

        $this->assertStringContainsString('"card":"[REDACTED]"', $stored);
        $this->assertStringContainsString('"Authorization":"[REDACTED]"', $stored);
        $this->assertStringContainsString('"otp_code":"[REDACTED]"', $stored);
        // An activity diff keeps its {old, new} shape with both sides redacted.
        $this->assertStringContainsString('"email":{"old":"[REDACTED]","new":"[REDACTED]"}', $stored);

        foreach (['4242424242424242', 'sk_test_', '@example.'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    public function test_it_replaces_earlier_demo_data_and_leaves_the_clock_alone(): void
    {
        $this->artisan('demo:seed', ['--days' => 1])->assertSuccessful();

        $this->assertCount(4, $this->es->deleteByQueryCalls);

        foreach ($this->es->deleteByQueryCalls as $call) {
            $this->assertSame(['terms' => ['service.name' => self::DEMO_SERVICES]], $call['body']['query']);
        }

        // The command moves the clock to backdate documents and must put it back where it found it.
        $this->assertSame('2026-12-02 15:20:00', Carbon::now()->toDateTimeString());
    }

    public function test_purge_only_deletes_the_demo_documents_and_writes_nothing(): void
    {
        $this->es->deleteByQueryResponse = ['deleted' => 12];

        $this->artisan('demo:seed', ['--purge-only' => true])
            ->expectsOutputToContain('Removed 48 earlier demo documents.')
            ->assertSuccessful();

        $this->assertCount(4, $this->es->deleteByQueryCalls);
        $this->assertSame([], $this->es->bulkCalls);
        $this->assertSame([], $this->es->indexCalls);
    }

    public function test_live_mode_adds_documents_as_they_fall_due_and_stops_at_its_time_limit(): void
    {
        // Each faked sleep moves the frozen clock on, so one "minute" of live traffic runs instantly.
        Sleep::fake(syncWithCarbon: true);

        $this->artisan('demo:seed', ['--days' => 1, '--live' => true, '--minutes' => 1])
            ->expectsOutputToContain('Live stopped after')
            ->assertSuccessful();

        Sleep::assertSleptTimes(20);
        $this->assertSame('2026-12-02 15:21:00', Carbon::now()->toDateTimeString());

        $live = array_filter($this->bulkDocuments(), fn (array $document): bool => $document['@timestamp'] > '2026-12-02T15:20:00.000Z');

        $this->assertNotEmpty(array_filter($live, fn (array $document): bool => isset($document['provider'])), 'No live HTTP log was written.');
        $this->assertNotEmpty(array_filter($live, fn (array $document): bool => isset($document['actor'])), 'No live activity event was written.');
        $this->assertNotEmpty(array_filter($live, fn (array $document): bool => ($document['kind'] ?? null) === 'transaction'), 'No live transaction was written.');

        // A job or webhook scheduled past the moment live mode stopped is never stored ahead of its time.
        $this->assertLessThanOrEqual('2026-12-02T15:21:00.000Z', max(array_column($live, '@timestamp')));
    }

    public function test_without_the_live_flag_the_command_returns_as_soon_as_the_history_is_written(): void
    {
        Sleep::fake();

        $this->artisan('demo:seed', ['--days' => 1])->assertSuccessful();

        Sleep::assertNeverSlept();
    }

    /**
     * The documents of every bulk request: bodies alternate an action line and a document.
     *
     * @return list<array<string, mixed>>
     */
    private function bulkDocuments(): array
    {
        $documents = [];

        foreach ($this->es->bulkCalls as $call) {
            foreach (array_values($call['body']) as $position => $line) {
                if ($position % 2 === 1) {
                    $documents[] = $line;
                }
            }
        }

        return $documents;
    }
}
