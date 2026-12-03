<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ScoreDataType;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use VirgilDotCodes\Langfuse\LangfuseFacade;

const SCORE_DELIVERY_URL = 'https://scores.langfuse.com/api/public/scores';
const SCORE_DELIVERY_TRACE_ID = 'abcdefabcdefabcdefabcdefabcdefab';
const SCORE_DELIVERY_OBSERVATION_ID = '1234567890abcdef';

beforeEach(function () {
    useScoreDelivery(queue: null);
});

/**
 * Rebinds the client with the given queue setting, as a fresh request would.
 */
function useScoreDelivery(?string $queue, int $flushAt = 1000): void
{
    config([
        'langfuse.public_key' => 'pk-scores',
        'langfuse.secret_key' => 'sk-scores',
        'langfuse.base_url' => 'https://scores.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => $flushAt,
        'langfuse.queue' => $queue,
    ]);

    LangfuseTestState::freshConfig(app());
    LangfuseFacade::clearResolvedInstances();
}

/**
 * Every request sent anywhere, in order, as [url, decoded body].
 *
 * @return array<int, array{0: string, 1: mixed}>
 */
function scoreDeliveryRequests(): array
{
    return Http::recorded()
        ->map(fn(array $pair): array => [$pair[0]->url(), json_decode($pair[0]->body(), true)])
        ->values()
        ->all();
}

/**
 * Bodies posted to the scores endpoint, in order.
 *
 * @return array<int, array<int, array<string, mixed>>>
 */
function sentScoreBodies(): array
{
    return Http::recorded()
        ->filter(fn(array $pair): bool => $pair[0]->url() === SCORE_DELIVERY_URL)
        ->map(fn(array $pair): array => json_decode($pair[0]->body(), true))
        ->values()
        ->all();
}

/**
 * @return array<int, ScoreBody>
 */
function numberedScores(int $count): array
{
    return array_map(
        fn(int $index): ScoreBody => new ScoreBody(name: 'score-' . $index, traceId: SCORE_DELIVERY_TRACE_ID, value: (float) $index),
        range(1, $count),
    );
}

/**
 * The scores a queued job carries, decoded for inspection.
 *
 * @return list<array<string, mixed>>
 */
function decodedJobScores(SendScoresBatchJob $job): array
{
    return array_map(fn(string $score): array => json_decode($score, true, flags: JSON_THROW_ON_ERROR), $job->scores);
}

/**
 * Records every dispatched job; dispatches of the given class throw the first time.
 *
 * @param array<int, object> $dispatched
 */
function failingDispatcher(string $failingClass, array &$dispatched): void
{
    $failed = false;

    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->andReturnUsing(function (object $job) use ($failingClass, &$failed, &$dispatched) {
        if ($job instanceof $failingClass && ! $failed) {
            $failed = true;

            throw new RuntimeException('Queue connection failed');
        }

        $dispatched[] = $job;

        return;
    });

    app()->instance(Dispatcher::class, $dispatcher);
}

it('sends flushed scores to the scores endpoint as one array', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);

    $trace = LangfuseFacade::trace(new TraceBody(id: SCORE_DELIVERY_TRACE_ID));

    $trace->score(new ScoreBody(name: 'quality', id: 'score-trace', value: 0.9, dataType: ScoreDataType::NUMERIC));
    LangfuseFacade::score(new ScoreBody(
        name: 'is_correct',
        id: 'score-observation',
        traceId: SCORE_DELIVERY_TRACE_ID,
        value: false,
        dataType: ScoreDataType::BOOLEAN,
        observationId: SCORE_DELIVERY_OBSERVATION_ID,
    ));
    LangfuseFacade::score(new ScoreBody(name: 'tone', id: 'score-session', value: 'friendly', dataType: ScoreDataType::CATEGORICAL, sessionId: 'session-1'));
    LangfuseFacade::score(new ScoreBody(name: 'notes', id: 'score-run', value: 'looks good', dataType: ScoreDataType::TEXT, datasetRunId: 'run-1'));
    LangfuseFacade::score(new ScoreBody(
        name: 'answer',
        id: 'score-correction',
        traceId: SCORE_DELIVERY_TRACE_ID,
        value: 'the right answer',
        dataType: ScoreDataType::CORRECTION,
        observationId: SCORE_DELIVERY_OBSERVATION_ID,
    ));

    LangfuseFacade::flush();

    expect(array_column(scoreDeliveryRequests(), 0))->toBe([SCORE_DELIVERY_URL]);

    $items = sentScoreBodies()[0];

    foreach ($items as $item) {
        expect($item['timestamp'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/');
    }

    expect(array_map(fn(array $item): array => array_diff_key($item, ['timestamp' => true]), $items))->toBe([
        ['id' => 'score-trace', 'traceId' => SCORE_DELIVERY_TRACE_ID, 'name' => 'quality', 'value' => 0.9, 'dataType' => 'NUMERIC'],
        ['id' => 'score-observation', 'traceId' => SCORE_DELIVERY_TRACE_ID, 'name' => 'is_correct', 'value' => 0, 'dataType' => 'BOOLEAN', 'observationId' => SCORE_DELIVERY_OBSERVATION_ID],
        ['id' => 'score-session', 'name' => 'tone', 'value' => 'friendly', 'dataType' => 'CATEGORICAL', 'sessionId' => 'session-1'],
        ['id' => 'score-run', 'name' => 'notes', 'value' => 'looks good', 'dataType' => 'TEXT', 'datasetRunId' => 'run-1'],
        ['id' => 'score-correction', 'traceId' => SCORE_DELIVERY_TRACE_ID, 'name' => 'answer', 'value' => 'the right answer', 'dataType' => 'CORRECTION', 'observationId' => SCORE_DELIVERY_OBSERVATION_ID],
    ]);
});

it('scores spans and generations against the span exported for them, and the trace without an observation', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response('', 200)]);

    $trace = LangfuseFacade::trace(new TraceBody(name: 'scored', environment: 'staging'));
    $span = $trace->span(new SpanBody(name: 'step'));
    $generation = $span->generation(new GenerationBody(name: 'llm'));
    $generation->end();
    $span->end();
    $trace->end();

    $generation->score(new ScoreBody(name: 'relevance', id: 'score-generation', value: 0.8));
    $span->score(new ScoreBody(name: 'latency', id: 'score-span', value: 1.0));
    $trace->score(new ScoreBody(name: 'quality', id: 'score-trace', value: 0.9));
    LangfuseFacade::flush();

    $scores = array_column(sentScoreBodies()[0], null, 'id');
    $llm = OtlpWire::named('llm');
    $step = OtlpWire::named('step');

    expect($llm['spanId'])->not->toBe($step['spanId'])
        ->and($scores['score-generation']['traceId'])->toBe($llm['traceId'])
        ->and($scores['score-generation']['observationId'])->toBe($llm['spanId'])
        ->and($scores['score-span']['traceId'])->toBe($step['traceId'])
        ->and($scores['score-span']['observationId'])->toBe($step['spanId'])
        ->and($scores['score-trace']['traceId'])->toBe(OtlpWire::named('scored')['traceId'])
        ->and($scores['score-trace'])->not->toHaveKey('observationId')
        ->and(array_column($scores, 'environment'))->toBe(['staging', 'staging', 'staging']);
});

it('queues a generation score with the span queued for that generation as its target', function () {
    Queue::fake();
    useScoreDelivery(queue: 'langfuse');

    $trace = LangfuseFacade::trace(new TraceBody(name: 'scored'));
    $generation = $trace->generation(new GenerationBody(name: 'llm'));
    $generation->end();
    $trace->end();

    $generation->score(new ScoreBody(name: 'relevance', id: 'score-generation', value: 0.8));
    LangfuseFacade::flush();

    $queuedSpans = [];

    foreach (Queue::pushed(SendOtelBatchJob::class) as $job) {
        foreach (OtlpWire::spansOf(json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR)) as $queuedSpan) {
            $queuedSpans[$queuedSpan['name']] = $queuedSpan;
        }
    }

    $score = decodedJobScores(Queue::pushed(SendScoresBatchJob::class)->first())[0];

    expect($score['id'])->toBe('score-generation')
        ->and($score['traceId'])->toBe($queuedSpans['llm']['traceId'])
        ->and($score['observationId'])->toBe($queuedSpans['llm']['spanId']);
});

it('sends an observation id that is not an otlp span id exactly as given', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);

    LangfuseFacade::score(new ScoreBody(name: 'quality', id: 'score-1', traceId: SCORE_DELIVERY_TRACE_ID, value: 0.9, observationId: 'gen-1'));
    LangfuseFacade::flush();

    expect(sentScoreBodies()[0][0]['observationId'])->toBe('gen-1');
});

it('keeps a historical score timestamp', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);

    LangfuseFacade::score(new ScoreBody(
        name: 'quality',
        id: 'daily-quality',
        traceId: SCORE_DELIVERY_TRACE_ID,
        value: 0.9,
        timestamp: '2024-01-01T00:00:00.000000Z',
    ));
    LangfuseFacade::flush();

    expect(sentScoreBodies()[0])->toBe([
        ['id' => 'daily-quality', 'traceId' => SCORE_DELIVERY_TRACE_ID, 'name' => 'quality', 'timestamp' => '2024-01-01T00:00:00.000000Z', 'value' => 0.9],
    ]);
});

it('splits more than 100 scores into separate requests', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);

    foreach (numberedScores(150) as $score) {
        LangfuseFacade::score($score);
    }

    LangfuseFacade::flush();

    $bodies = sentScoreBodies();

    expect($bodies)->toHaveCount(2)
        ->and($bodies[0])->toHaveCount(100)
        ->and($bodies[1])->toHaveCount(50)
        ->and($bodies[0][0]['name'])->toBe('score-1')
        ->and($bodies[1][49]['name'])->toBe('score-150');
});

it('sends a score over the request budget on its own when flushing synchronously', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);
    config(['langfuse.tracing.max_request_bytes' => 64 * 1024]);
    useScoreDelivery(queue: null);

    LangfuseFacade::score(new ScoreBody(name: 'before', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0));
    LangfuseFacade::score(new ScoreBody(name: 'huge', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: ['blob' => str_repeat('x', 100 * 1024)]));
    LangfuseFacade::score(new ScoreBody(name: 'after', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0));
    LangfuseFacade::flush();

    $names = array_map(fn(array $body): array => array_column($body, 'name'), sentScoreBodies());

    expect($names)->toBe([['before'], ['huge'], ['after']]);
});

it('queues scores as a batch job', function () {
    Queue::fake();
    useScoreDelivery(queue: 'langfuse');

    LangfuseFacade::score(new ScoreBody(name: 'quality', id: 'score-1', traceId: SCORE_DELIVERY_TRACE_ID, value: 0.9, timestamp: '2024-01-01T00:00:00.000000Z'));
    LangfuseFacade::flush();

    Queue::assertNotPushed(SendOtelBatchJob::class);
    Queue::assertPushedOn('langfuse', SendScoresBatchJob::class, function (SendScoresBatchJob $job): bool {
        return $job->scores === [
            '{"id":"score-1","traceId":"' . SCORE_DELIVERY_TRACE_ID . '","name":"quality","timestamp":"2024-01-01T00:00:00.000000Z","value":0.9}',
        ];
    });
});

it('a queued score job sends the same body the synchronous flush sends', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);
    Queue::fake();

    $scores = [
        new ScoreBody(name: 'quality', traceId: SCORE_DELIVERY_TRACE_ID, value: 0.9),
        new ScoreBody(name: 'is_correct', traceId: SCORE_DELIVERY_TRACE_ID, value: true, dataType: ScoreDataType::BOOLEAN),
    ];

    foreach ($scores as $score) {
        LangfuseFacade::score($score);
    }

    LangfuseFacade::flush();

    useScoreDelivery(queue: 'langfuse');

    foreach ($scores as $score) {
        LangfuseFacade::score($score);
    }

    LangfuseFacade::flush();

    $jobs = Queue::pushed(SendScoresBatchJob::class);

    expect($jobs)->toHaveCount(1);

    $jobs->first()->handle(app(ScoreApiClientInterface::class));

    [$synchronous, $queued] = sentScoreBodies();

    expect($queued)->toBe($synchronous)
        ->and(array_column($queued, 'id'))->toBe([$scores[0]->id, $scores[1]->id]);
});

it('drops a score too large for the queue budget and still queues its siblings', function () {
    Queue::fake();
    Log::spy();
    config(['langfuse.queue_max_payload_bytes' => 64 * 1024]);
    useScoreDelivery(queue: 'langfuse');

    LangfuseFacade::score(new ScoreBody(name: 'before', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0));
    LangfuseFacade::score(new ScoreBody(name: 'huge', id: 'score-huge', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: ['blob' => str_repeat('x', 100 * 1024)]));
    LangfuseFacade::score(new ScoreBody(name: 'after', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0));
    LangfuseFacade::flush();

    Queue::assertPushed(SendScoresBatchJob::class, 1);
    Queue::assertPushed(
        SendScoresBatchJob::class,
        fn(SendScoresBatchJob $job): bool => array_column(decodedJobScores($job), 'name') === ['before', 'after'],
    );

    Log::shouldHaveReceived('warning')
        ->with('Langfuse score too large to queue, dropped', Mockery::on(fn(array $context): bool => $context['scoreId'] === 'score-huge'))
        ->once();
});

it('a failed score chunk does not discard the next chunk', function () {
    $dispatched = [];
    useScoreDelivery(queue: 'langfuse');
    failingDispatcher(SendScoresBatchJob::class, $dispatched);

    foreach (numberedScores(150) as $score) {
        LangfuseFacade::score($score);
    }

    LangfuseFacade::flush();

    expect($dispatched)->toHaveCount(1)
        ->and($dispatched[0])->toBeInstanceOf(SendScoresBatchJob::class)
        ->and(decodedJobScores($dispatched[0]))->toHaveCount(50);
});

it('a failed OTLP export does not discard the scores flushed with it', function () {
    $dispatched = [];
    useScoreDelivery(queue: 'langfuse');
    failingDispatcher(SendOtelBatchJob::class, $dispatched);

    $trace = LangfuseFacade::trace(new TraceBody(id: SCORE_DELIVERY_TRACE_ID));
    $trace->span(new SpanBody(name: 'work'))->end();
    $trace->score(new ScoreBody(name: 'quality', value: 0.9));

    LangfuseFacade::flush();

    expect($dispatched)->toHaveCount(1)
        ->and($dispatched[0])->toBeInstanceOf(SendScoresBatchJob::class)
        ->and(array_column(decodedJobScores($dispatched[0]), 'name'))->toBe(['quality']);
});

it('drops a score that cannot be JSON-encoded and still sends its siblings', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);
    Log::spy();

    LangfuseFacade::score(new ScoreBody(name: 'valid', id: 'score-valid', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0));
    LangfuseFacade::score(new ScoreBody(name: 'broken', id: 'score-broken', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, comment: "\xB1\x31"));
    LangfuseFacade::flush();

    expect(array_map(fn(array $body): array => array_column($body, 'id'), sentScoreBodies()))->toBe([['score-valid']]);

    Log::shouldHaveReceived('warning')
        ->with('Langfuse score could not be encoded, dropped', Mockery::on(fn(array $context): bool => $context['scoreId'] === 'score-broken'
            && $context['error'] === 'Malformed UTF-8 characters, possibly incorrectly encoded'))
        ->once();
});

it('drops a score that cannot be JSON-encoded and still queues its siblings', function () {
    Queue::fake();
    useScoreDelivery(queue: 'langfuse');

    LangfuseFacade::score(new ScoreBody(name: 'valid', id: 'score-valid', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0));
    LangfuseFacade::score(new ScoreBody(name: 'broken', id: 'score-broken', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: ['note' => "\xB1\x31"]));
    LangfuseFacade::flush();

    Queue::assertPushed(SendScoresBatchJob::class, 1);
    Queue::assertPushed(
        SendScoresBatchJob::class,
        fn(SendScoresBatchJob $job): bool => array_column(decodedJobScores($job), 'id') === ['score-valid'],
    );
});

it('queues a score whose metadata cannot be php-serialized as plain data alongside its siblings', function () {
    Queue::fake();
    useScoreDelivery(queue: 'langfuse');

    $lazy = \Illuminate\Support\LazyCollection::make(function () {
        yield 1;
        yield 2;
    });

    LangfuseFacade::score(new ScoreBody(name: 'first', id: 'score-first', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0));
    LangfuseFacade::score(new ScoreBody(name: 'lazy', id: 'score-lazy', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: ['items' => $lazy]));
    LangfuseFacade::score(new ScoreBody(name: 'second', id: 'score-second', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0));
    LangfuseFacade::flush();

    Queue::assertPushed(SendScoresBatchJob::class, 1);
    Queue::assertPushed(SendScoresBatchJob::class, function (SendScoresBatchJob $job): bool {
        return array_column(decodedJobScores($job), 'id') === ['score-first', 'score-lazy', 'score-second']
            && str_contains($job->scores[1], '"metadata":{"items":[1,2]}');
    });
});

it('drops a score whose metadata fails to serialize and still sends its siblings', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);
    Log::spy();

    $failing = new class () implements JsonSerializable {
        public function jsonSerialize(): mixed
        {
            throw new DomainException('cannot serialize this');
        }
    };

    LangfuseFacade::score(new ScoreBody(name: 'valid', id: 'score-valid', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0));
    LangfuseFacade::score(new ScoreBody(name: 'broken', id: 'score-broken', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: ['thing' => $failing]));
    LangfuseFacade::flush();

    expect(array_map(fn(array $body): array => array_column($body, 'id'), sentScoreBodies()))->toBe([['score-valid']]);

    Log::shouldHaveReceived('warning')
        ->with('Langfuse score could not be encoded, dropped', ['scoreId' => 'score-broken', 'error' => 'cannot serialize this'])
        ->once();
});

it('queues two scores that only fit the queue budget separately as two jobs', function () {
    Queue::fake();
    config(['langfuse.queue_max_payload_bytes' => 64 * 1024]);
    useScoreDelivery(queue: 'langfuse');

    LangfuseFacade::score(new ScoreBody(name: 'first', id: 'score-first', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: ['blob' => str_repeat('x', 40 * 1024)]));
    LangfuseFacade::score(new ScoreBody(name: 'second', id: 'score-second', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: ['blob' => str_repeat('y', 40 * 1024)]));
    LangfuseFacade::flush();

    $jobs = Queue::pushed(SendScoresBatchJob::class);

    expect($jobs)->toHaveCount(2)
        ->and($jobs->map(fn(SendScoresBatchJob $job): array => array_column(decodedJobScores($job), 'id'))->values()->all())
        ->toBe([['score-first'], ['score-second']]);
});

/**
 * Metadata whose nested values are JSON objects, including an empty one and a
 * numerically keyed one that must not turn into a list.
 *
 * @return array<string, mixed>
 */
function objectShapedMetadata(): array
{
    return ['schema' => new stdClass(), 'codes' => (object) ['0' => 'pass', '1' => 'fail']];
}

it('keeps nested json objects in score metadata when flushing synchronously', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);

    LangfuseFacade::score(new ScoreBody(name: 'shape', id: 'score-shape', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: objectShapedMetadata()));
    LangfuseFacade::flush();

    $body = Http::recorded()->first()[0]->body();

    expect($body)->toContain('"metadata":{"schema":{},"codes":{"0":"pass","1":"fail"}}');
});

it('keeps nested json objects in score metadata through a queued job', function () {
    Queue::fake();
    useScoreDelivery(queue: 'langfuse');

    LangfuseFacade::score(new ScoreBody(name: 'shape', id: 'score-shape', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: objectShapedMetadata()));
    LangfuseFacade::flush();

    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);

    /** @var SendScoresBatchJob $job */
    $job = unserialize(serialize(Queue::pushed(SendScoresBatchJob::class)->first()));
    $job->handle(app(ScoreApiClientInterface::class));

    expect(Http::recorded()->first()[0]->body())->toContain('"metadata":{"schema":{},"codes":{"0":"pass","1":"fail"}}');
});

/**
 * Metadata built by casting an object with a protected property to an array,
 * which gives a "\0*\0source" key.
 *
 * @return array<string, mixed>
 */
function protectedKeyMetadata(): array
{
    $dto = new class () {
        public string $name = 'lead';

        protected string $source = 'crm';
    };

    return (array) $dto;
}

it('keeps a score whose metadata has protected-property keys from an array cast', function () {
    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);

    LangfuseFacade::score(new ScoreBody(name: 'cast', id: 'score-cast', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: protectedKeyMetadata()));
    LangfuseFacade::flush();

    $bodies = Http::recorded()->map(fn(array $pair): string => $pair[0]->body())->values()->all();

    expect($bodies)->toHaveCount(1)
        ->and($bodies[0])->toContain('"metadata":{"name":"lead","\u0000*\u0000source":"crm"}');
});

it('queues a score whose metadata has protected-property keys from an array cast', function () {
    Queue::fake();
    useScoreDelivery(queue: 'langfuse');

    LangfuseFacade::score(new ScoreBody(name: 'cast', id: 'score-cast', traceId: SCORE_DELIVERY_TRACE_ID, value: 1.0, metadata: protectedKeyMetadata()));
    LangfuseFacade::flush();

    Queue::assertPushed(SendScoresBatchJob::class, 1);

    Http::fake(['scores.langfuse.com/*' => Http::response([], 202)]);

    /** @var SendScoresBatchJob $job */
    $job = unserialize(serialize(Queue::pushed(SendScoresBatchJob::class)->first()));
    $job->handle(app(ScoreApiClientInterface::class));

    expect(Http::recorded()->first()[0]->body())->toContain('"metadata":{"name":"lead","\u0000*\u0000source":"crm"}');
});

it('reports queued scores a sync queue connection cannot retry when the flush runs them', function () {
    Log::spy();
    Http::fake(['scores.langfuse.com/*' => Http::response('slow down', 429)]);
    config([
        'queue.connections.inline' => ['driver' => 'sync'],
        'queue.default' => 'inline',
    ]);
    useScoreDelivery(queue: 'langfuse');

    LangfuseFacade::score(new ScoreBody(name: 'quality', traceId: SCORE_DELIVERY_TRACE_ID, value: 0.9));
    LangfuseFacade::flush();

    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')
        ->with('Langfuse batch dropped: a sync queue cannot retry', ['status' => 429, 'scores' => 1])
        ->once();
    Log::shouldNotHaveReceived('warning', ['Langfuse flush error', Mockery::any()]);
});
