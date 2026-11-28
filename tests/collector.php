<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require BASE_PATH . '/scripts/migrate.php';

use App\Controllers\CollectorController;
use App\Core\Database;
use App\Core\HttpException;
use App\Repositories\CatalogueRepository;
use App\Repositories\CollectorRepository;
use App\Repositories\JobRepository;
use App\Repositories\UserRepository;
use App\Services\Discovery\CatalogueDiscovery;
use App\Services\Discovery\CollectorSourceService;
use App\Services\Discovery\CloudRunCollector;
use App\Services\JobService;
use App\Services\Security\Admin;

putenv('COLLECTOR_TOKEN=' . str_repeat('f', 64));
putenv('COLLECTOR_MAX_DAILY_RUNS=20');
$db = Database::connection();
$runIds = $userIds = $jobIds = [];
$tag = bin2hex(random_bytes(6));
$passed = 0;
function verify(bool $condition, string $message): void
{
    global $passed;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $passed++;
    echo 'PASS ' . $message . PHP_EOL;
}
function refuses(callable $operation, int $status): void
{
    try {
        $operation();
    } catch (HttpException $error) {
        verify($error->status === $status, 'operation rejected with HTTP ' . $status);
        return;
    }
    throw new RuntimeException('Expected operation to be rejected.');
}
function age_run(int $id): void
{
    Database::connection()
        ->prepare(
            'UPDATE collector_runs SET created_at = DATE_SUB(NOW(), INTERVAL 6 MINUTE) WHERE id = ?',
        )
        ->execute([$id]);
}
final class CollectorCloudFixture extends App\Http\HttpClient
{
    public array $calls = [];
    public function json(
        string $method,
        string $url,
        array $data = [],
        array $headers = [],
        int $timeout = 45,
    ): array {
        $this->calls[] = [$method, $url, $data, $headers];
        return ['name' => 'fixture-operation'];
    }
}
try {
    putenv('COLLECTOR_PROJECT=fixture-project');
    putenv('COLLECTOR_REGION=us-central1');
    putenv('COLLECTOR_JOB=synapse-job-collector');
    $cloud = new CollectorCloudFixture();
    (new CloudRunCollector($cloud, static fn(): string => 'fixture-access-token'))->dispatch(42);
    verify(
        $cloud->calls[0][1] ===
            'https://run.googleapis.com/v2/projects/fixture-project/locations/us-central1/jobs/synapse-job-collector:run',
        'admin collection invokes the fixed Cloud Run Jobs API',
    );
    verify(
        $cloud->calls[0][2]['overrides']['containerOverrides'][0]['env'] === [
            ['name' => 'COLLECTOR_RUN_ID', 'value' => '42'],
        ],
        'manual execution receives only its reserved run identity',
    );
    putenv('COLLECTOR_CALLBACK_URL=https://1.1.1.1/Synapse/');
    (new CloudRunCollector($cloud, static fn(): string => 'fixture-access-token'))->dispatch(43);
    verify(
        $cloud->calls[1][2]['overrides']['containerOverrides'][0]['env'] === [
            ['name' => 'COLLECTOR_RUN_ID', 'value' => '43'],
            ['name' => 'SYNAPSE_URL', 'value' => 'https://1.1.1.1/Synapse'],
        ],
        'a local manual run overrides only its callback and identity without exposing the token',
    );
    foreach (
        [
            'http://localhost/Synapse',
            'https://127.0.0.1/Synapse',
            'https://1.1.1.1/Synapse?token=fixture',
            'https://1.1.1.1/Synapse#fragment',
            'https://user:password@1.1.1.1/Synapse',
        ]
        as $callback
    ) {
        putenv('COLLECTOR_CALLBACK_URL=' . $callback);
        refuses(
            fn() => (new CloudRunCollector(
                $cloud,
                static fn(): string => 'fixture-access-token',
            ))->dispatch(44),
            422,
        );
    }
    verify(count($cloud->calls) === 2, 'invalid callbacks are rejected before any cloud execution');
    putenv('COLLECTOR_CALLBACK_URL=');
    putenv('COLLECTOR_PROJECT=');
    $users = new UserRepository();
    $owner = $users->create(
        'Collector fixture owner',
        'collector-' . $tag . '@example.test',
        'test-password-123456',
    );
    $userIds[] = $owner;
    $other = $users->create(
        'Collector fixture user',
        'collector-other-' . $tag . '@example.test',
        'test-password-123456',
    );
    $userIds[] = $other;
    verify(
        !Admin::allowed($users->byId($owner)) && !Admin::allowed(null),
        'new accounts receive no administrator privilege',
    );
    $db->prepare('UPDATE users SET is_admin = 1 WHERE id = ?')->execute([$owner]);
    verify(
        Admin::allowed($users->byId($owner)) && !Admin::allowed($users->byId($other)),
        'administrator access is explicit and account-specific',
    );
    refuses(fn() => CollectorController::authenticate(''), 401);
    refuses(fn() => CollectorController::authenticate('Bearer wrong'), 401);
    CollectorController::authenticate('Bearer ' . str_repeat('f', 64));
    verify(true, 'collector bearer credential is validated without browser sessions');
    refuses(
        fn() => (new CollectorSourceService())->save(null, [
            'name' => 'Unsafe fixture',
            'adapter' => 'json',
            'url' => 'https://169.254.169.254/computeMetadata/v1/',
        ]),
        422,
    );

    $collector = new CollectorRepository();
    $source = $collector->sources()[0];
    $sourceId = (int) $source['id'];
    $db->prepare('UPDATE collector_sources SET max_jobs = 1 WHERE id = ?')->execute([$sourceId]);
    $run = $collector->request($owner, $sourceId);
    $runIds[] = $run;
    refuses(fn() => $collector->request($owner, null), 409);
    $claim = $collector->claim($run, 'fixture-' . $tag);
    verify(
        $claim['sources'][0]['max_jobs'] === 1,
        'the execution receives a bounded source snapshot',
    );
    verify(
        $claim == $collector->claim($run, 'fixture-' . $tag),
        'repeated claims from the same execution are idempotent',
    );
    refuses(fn() => $collector->claim($run, 'other-execution'), 409);
    $job = [
        'title' => 'PHP Developer ' . $tag,
        'employer' => 'Collector fixture ' . $tag,
        'description' => 'Fixture vacancy, not a real job.',
        'location' => 'Nairobi, Kenya, ' . str_repeat('Kisumu, Mombasa, ', 24) . 'Kiambu',
        'original_url' => 'https://example.com/jobs/' . $tag,
    ];
    $result = $collector->batch($run, $claim['run_token'], $sourceId, 'chunk-0', [$job]);
    verify(
        $result['inserted'] === 1 && !$result['replayed'],
        'the collector imports one shared vacancy',
    );
    $entry = (new CatalogueRepository())->list($tag, true)[0];
    verify(
        $entry['job']['location'] === $job['location'],
        'multi-county vacancies import with their complete location list',
    );
    refuses(
        fn() => (new JobService())->normalise([...$job, 'location' => str_repeat('x', 2001)]),
        422,
    );
    $jobId = (int) $entry['id'];
    $jobIds[] = $jobId;
    $replay = $collector->batch($run, $claim['run_token'], $sourceId, 'chunk-0', [$job]);
    verify(
        $replay['replayed'] && (int) $collector->run($run)['inserted_count'] === 1,
        'batch replay neither duplicates jobs nor inflates counters',
    );
    refuses(
        fn() => $collector->batch($run, $claim['run_token'], $sourceId, 'chunk-0', [
            [...$job, 'description' => 'Different payload.'],
        ]),
        409,
    );
    refuses(
        fn() => $collector->batch($run, $claim['run_token'], $sourceId, 'chunk-1', [$job]),
        429,
    );
    refuses(
        fn() => $collector->batch($run, str_repeat('0', 64), $sourceId, 'chunk-1', [$job]),
        403,
    );
    refuses(
        fn() => $collector->batch($run, $claim['run_token'], $sourceId + 1, 'chunk-0', [$job]),
        403,
    );
    verify(
        $collector->finish($run, $claim['run_token'], [
            ['source_id' => $sourceId, 'status' => 'completed', 'error' => ''],
        ])['status'] === 'completed',
        'run completion records actual source results',
    );
    verify(
        $collector->finish($run, $claim['run_token'], [])['status'] === 'completed',
        'a repeated completion does not rewrite the run',
    );
    refuses(fn() => $collector->request($owner, null), 429);

    $catalogue = new CatalogueRepository();
    $savedA = $catalogue->saveForUser($jobId, $owner);
    $savedB = $catalogue->saveForUser($jobId, $other);
    verify(
        $savedA['id'] !== $savedB['id'] && $catalogue->saveForUser($jobId, $owner)['duplicate'],
        'users receive separate, deduplicated saved copies',
    );
    verify(
        (new JobRepository())->get($owner, $savedA['id'])['location'] === $job['location'],
        'saving a multi-county vacancy preserves every advertised location',
    );
    verify(
        (new JobRepository())->get($owner, $savedA['id'])['verified_at'] === null,
        'collected vacancies do not bypass factual approval',
    );
    verify(
        (new JobRepository())->get($owner, $savedA['id'])['source_name'] === $source['name'],
        'saved vacancies retain shared-source provenance',
    );
    refuses(fn() => (new JobRepository())->get($other, $savedA['id']), 404);

    $normal = (new JobService())->normalise([
        ...$job,
        'description' => 'Reviewed admin correction.',
    ]);
    Database::transaction(
        fn() => $catalogue->upsert($normal, null, true, $jobId, (int) $entry['revision'], false),
    );
    refuses(
        fn() => Database::transaction(
            fn() => $catalogue->upsert($normal, null, true, $jobId, (int) $entry['revision'], true),
        ),
        409,
    );
    refuses(fn() => $catalogue->get($jobId, true), 404);
    age_run($run);
    $refresh = $collector->request($owner, $sourceId);
    $runIds[] = $refresh;
    $newClaim = $collector->claim($refresh, 'fixture-refresh-' . $tag);
    $collector->batch($refresh, $newClaim['run_token'], $sourceId, 'chunk-0', [
        [...$job, 'description' => 'Later source content.'],
    ]);
    $entry = $catalogue->get($jobId);
    verify(
        $entry['job']['description'] === 'Reviewed admin correction.' &&
            !(bool) $entry['published'],
        'collection preserves admin edits and unpublishing',
    );
    $collector->finish($refresh, $newClaim['run_token'], [
        [
            'source_id' => $sourceId,
            'status' => 'failed',
            'error' => 'Fixture failure after partial import.',
        ],
    ]);
    verify(
        $collector->run($refresh)['status'] === 'failed' && $catalogue->get($jobId)['id'] == $jobId,
        'source failure retains previously imported jobs',
    );
    age_run($refresh);
    $catalogue->publish($jobId, true);
    $settings = new App\Repositories\SettingsRepository();
    $settings->save($other, 'discovery', [
        'keywords' => 'a-title-that-does-not-exist',
        'locations' => 'Kenya',
    ]);
    verify(
        (new CatalogueDiscovery())->run($other) === 0,
        'central discovery applies user filters without contacting sources',
    );

    $needle = 'oldmatch' . $tag;
    Database::transaction(function () use ($catalogue, $job, $tag, $needle, &$jobIds): void {
        for ($index = 0; $index < 605; $index++) {
            $candidate = (new JobService())->normalise([
                ...$job,
                'title' => $index === 0 ? $needle : 'Unrelated vacancy ' . $index,
                'description' => 'Isolated discovery pagination fixture.',
                'original_url' => 'https://example.com/discovery/' . $tag . '/' . $index,
            ]);
            $jobIds[] = $catalogue->upsert($candidate, null, true)['id'];
        }
    });
    $settings->save($other, 'discovery', ['keywords' => $needle, 'locations' => 'Kenya']);
    verify(
        (new CatalogueDiscovery())->run($other) === 1 &&
            (new CatalogueDiscovery())->run($other) === 0,
        'discovery reaches matches beyond six hundred listings and skips already saved jobs',
    );
    $newUser = $users->create(
        'New catalogue user',
        'collector-new-' . $tag . '@example.test',
        'test-password-123456',
    );
    $userIds[] = $newUser;
    $settings->save($newUser, 'discovery', ['keywords' => $needle, 'locations' => 'Kenya']);
    verify(
        (new App\Repositories\SourceRepository())->enabled($newUser, 1) === [],
        'new shared-catalogue users need no personal source configuration',
    );
    putenv('COLLECTOR_ENABLED=true');
    (new App\Services\OnboardingService())->finish($newUser);
    $initialJobs = (new JobRepository())->list($newUser, []);
    verify(
        count($initialJobs) === 1 &&
            $initialJobs[0]['title'] === $needle &&
            !empty($users->byId($newUser)['onboarded_at']),
        'finishing onboarding saves matching catalogue jobs immediately without a worker',
    );
    verify(
        (new App\Repositories\QueueRepository())->recent($newUser) === [],
        'the initial shared-catalogue search does not leave a queued task',
    );
    (new App\Repositories\QueueRepository())->enqueue($newUser, 'process_document', [
        'document_id' => 123,
    ]);
    $summary = (new App\Repositories\QueueRepository())->summary();
    verify(
        count($summary) > 0 && array_keys($summary[0]) === ['type', 'status', 'total', 'oldest_at'],
        'worker diagnostics expose operational totals without identities or task payloads',
    );
    putenv('COLLECTOR_ENABLED=false');
    verify(
        !in_array(
            $owner,
            array_map(
                static fn(array $user): int => (int) $user['id'],
                (new App\Repositories\QueueRepository())->users(),
            ),
            true,
        ),
        'scheduled client automation excludes administrator accounts',
    );

    putenv('COLLECTOR_MAX_DAILY_RUNS=1');
    refuses(fn() => $collector->request($owner, null), 429);
    putenv('COLLECTOR_MAX_DAILY_RUNS=20');
    $scheduled = $collector->claim(null, 'fixture-scheduled-' . $tag);
    $runIds[] = $scheduled['run_id'];
    $results = array_map(
        static fn(array $source): array => [
            'source_id' => $source['id'],
            'status' => 'completed',
            'error' => '',
        ],
        $scheduled['sources'],
    );
    $collector->finish($scheduled['run_id'], $scheduled['run_token'], $results);
    verify(
        $collector->claim(null, 'fixture-duplicate-' . $tag)['skip'],
        'duplicate daily scheduled executions exit without collecting again',
    );
    foreach (
        [
            'The page returned HTTP 403.',
            'The page returned HTTP 429.',
            'This website disallows automated access to that page.',
            'Fuzu requires a browser security check.',
        ]
        as $index => $reason
    ) {
        age_run($runIds[array_key_last($runIds)]);
        $db->prepare('UPDATE collector_sources SET enabled = 1 WHERE id = ?')->execute([$sourceId]);
        $blockedRun = $collector->request($owner, $sourceId);
        $runIds[] = $blockedRun;
        $blockedClaim = $collector->claim($blockedRun, 'fixture-blocked-' . $tag . '-' . $index);
        $collector->finish($blockedRun, $blockedClaim['run_token'], [
            ['source_id' => $sourceId, 'status' => 'failed', 'error' => $reason],
        ]);
        $blockedSource = $collector->source($sourceId);
        verify(
            !$blockedSource['enabled'] &&
                $blockedSource['health'] === 'error' &&
                str_contains($blockedSource['last_error'], 'Collection paused.'),
            'access denial or a rate limit pauses the source before later scheduled runs',
        );
        verify(
            !in_array($sourceId, array_column($collector->sources(true), 'id')),
            'paused sources are excluded from the next collector source snapshot',
        );
    }
    echo $passed . " collector checks passed.\n";
} finally {
    foreach ($runIds as $id) {
        $db->prepare('DELETE FROM collector_runs WHERE id = ?')->execute([$id]);
    }
    foreach ($jobIds as $id) {
        $db->prepare('DELETE FROM shared_jobs WHERE id = ?')->execute([$id]);
    }
    foreach ($userIds as $id) {
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }
    if (isset($sourceId)) {
        $db->prepare(
            'UPDATE collector_sources SET max_jobs = 20, health = ?, last_error = NULL, enabled = 1 WHERE id = ?',
        )->execute(['untested', $sourceId]);
    }
}
