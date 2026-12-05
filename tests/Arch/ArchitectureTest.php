<?php

declare(strict_types=1);

arch('enums are enums')
    ->expect('VirgilDotCodes\\Langfuse\\Enums')
    ->toBeEnums();

arch('enums are string-backed')
    ->expect('VirgilDotCodes\\Langfuse\\Enums')
    ->toBeStringBackedEnums();

arch('source uses strict types')
    ->expect('VirgilDotCodes\\Langfuse')
    ->toUseStrictTypes();

arch('dtos are readonly')
    ->expect('VirgilDotCodes\\Langfuse\\Dto')
    ->toBeReadonly();

arch('config is readonly')
    ->expect('VirgilDotCodes\\Langfuse\\Config')
    ->toBeReadonly();

arch('contracts are interfaces')
    ->expect('VirgilDotCodes\\Langfuse\\Contracts')
    ->toBeInterfaces();

arch('dtos do not depend on Laravel')
    ->expect('VirgilDotCodes\\Langfuse\\Dto')
    ->toUseNothing()
    ->ignoring('VirgilDotCodes\\Langfuse\\Contracts')
    ->ignoring('VirgilDotCodes\\Langfuse\\Enums')
    ->ignoring('VirgilDotCodes\\Langfuse\\Dto');

arch('only api clients use Http facade')
    ->expect('Illuminate\Support\Facades\Http')
    ->toOnlyBeUsedIn([
        'VirgilDotCodes\\Langfuse\\Api\OtelTraceApiClient',
        'VirgilDotCodes\\Langfuse\\Api\PromptApiClient',
        'VirgilDotCodes\\Langfuse\\Api\ScoreApiClient',
        'VirgilDotCodes\\Langfuse\\Api\ObservationApiClient',
        'VirgilDotCodes\\Langfuse\\Api\MetricsApiClient',
        'VirgilDotCodes\\Langfuse\\Api\DatasetApiClient',
        'VirgilDotCodes\\Langfuse\\Api\DatasetItemApiClient',
        'VirgilDotCodes\\Langfuse\\Api\ExperimentApiClient',
        'VirgilDotCodes\\Langfuse\\Api\ProjectApiClient',
    ]);

arch('facade extends base facade')
    ->expect('VirgilDotCodes\\Langfuse\\LangfuseFacade')
    ->toExtend('Illuminate\Support\Facades\Facade');

arch('service provider extends base provider')
    ->expect('VirgilDotCodes\\Langfuse\\LangfuseServiceProvider')
    ->toExtend('Illuminate\Support\ServiceProvider');

arch('dtos implement serializable interface')
    ->expect('VirgilDotCodes\\Langfuse\\Dto\TraceBody')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\SerializableInterface');

arch('client implements client interface')
    ->expect('VirgilDotCodes\\Langfuse\\LangfuseClient')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\LangfuseClientInterface');

arch('prompt dtos implement prompt interface')
    ->expect('VirgilDotCodes\\Langfuse\\Dto\TextPrompt')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\PromptInterface');

arch('chat prompt dtos implement prompt interface')
    ->expect('VirgilDotCodes\\Langfuse\\Dto\ChatPrompt')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\PromptInterface');

arch('exceptions extend RuntimeException')
    ->expect('VirgilDotCodes\\Langfuse\\Exceptions')
    ->toExtend('RuntimeException');

arch('fake implements client interface')
    ->expect('VirgilDotCodes\\Langfuse\\Testing\LangfuseFake')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\LangfuseClientInterface');

arch('recording batcher implements the score batcher interface')
    ->expect('VirgilDotCodes\\Langfuse\\Testing\RecordingScoreBatcher')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\ScoreBatcherInterface');

arch('tracing provider extends prism provider')
    ->expect('VirgilDotCodes\\Langfuse\\Prism\TracingProvider')
    ->toExtend('Prism\Prism\Providers\Provider');

arch('tracing manager extends prism manager')
    ->expect('VirgilDotCodes\\Langfuse\\Prism\TracingPrismManager')
    ->toExtend('Prism\Prism\PrismManager');

arch('queued score batcher implements the score batcher interface')
    ->expect('VirgilDotCodes\\Langfuse\\Batch\QueuedScoreBatcher')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\ScoreBatcherInterface');

arch('send scores batch job implements should queue')
    ->expect('VirgilDotCodes\\Langfuse\\Jobs\SendScoresBatchJob')
    ->toImplement('Illuminate\\Contracts\\Queue\\ShouldQueue');

arch('send otel batch job implements should queue')
    ->expect('VirgilDotCodes\\Langfuse\\Jobs\SendOtelBatchJob')
    ->toImplement('Illuminate\\Contracts\\Queue\\ShouldQueue');

arch('score batcher implements the score batcher interface')
    ->expect('VirgilDotCodes\\Langfuse\\Batch\ScoreBatcher')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\ScoreBatcherInterface');

arch('null score batcher implements the score batcher interface')
    ->expect('VirgilDotCodes\\Langfuse\\Batch\NullScoreBatcher')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\ScoreBatcherInterface');

arch('otel trace api client implements its interface')
    ->expect('VirgilDotCodes\\Langfuse\\Api\OtelTraceApiClient')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\OtelTraceApiClientInterface');

arch('experiment api client implements its interface')
    ->expect('VirgilDotCodes\\Langfuse\\Api\ExperimentApiClient')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\ExperimentApiClientInterface');

arch('project api client implements its interface')
    ->expect('VirgilDotCodes\\Langfuse\\Api\ProjectApiClient')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\ProjectApiClientInterface');

arch('observation objects end on shutdown')
    ->expect([
        'VirgilDotCodes\\Langfuse\\Objects\LangfuseTrace',
        'VirgilDotCodes\\Langfuse\\Objects\LangfuseSpan',
        'VirgilDotCodes\\Langfuse\\Objects\LangfuseGeneration',
    ])
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\EndsOnShutdownInterface');

arch('null trace extends trace')
    ->expect('VirgilDotCodes\\Langfuse\\Objects\NullLangfuseTrace')
    ->toExtend('VirgilDotCodes\\Langfuse\\Objects\LangfuseTrace');

arch('null span extends span')
    ->expect('VirgilDotCodes\\Langfuse\\Objects\NullLangfuseSpan')
    ->toExtend('VirgilDotCodes\\Langfuse\\Objects\LangfuseSpan');

arch('null generation extends generation')
    ->expect('VirgilDotCodes\\Langfuse\\Objects\NullLangfuseGeneration')
    ->toExtend('VirgilDotCodes\\Langfuse\\Objects\LangfuseGeneration');

it('has no hand-rolled OTLP engine left', function () {
    $src = dirname(__DIR__, 2) . '/src';

    expect(is_dir($src . '/Otlp'))->toBeFalse()
        ->and(is_dir($src . '/Dto/Otlp'))->toBeFalse()
        ->and(file_exists($src . '/Tracing/TraceContext.php'))->toBeFalse()
        ->and(file_exists($src . '/Tracing/CompletedObservation.php'))->toBeFalse();
});

it('references none of the removed OTLP engine and observation batchers in the source', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src'));
    $offenders = [];

    foreach ($files as $file) {
        if ($file->isFile() && preg_match(
            '/Langfuse\\\\(Dto\\\\)?Otlp\\\\|Tracing\\\\(TraceContext|CompletedObservation)\\b|EventBatcher/',
            (string) file_get_contents($file->getPathname()),
        ) === 1) {
            $offenders[] = $file->getPathname();
        }
    }

    expect($offenders)->toBe([]);
});

arch('only the tracing owner builds tracer providers and batch span processors')
    ->expect([
        'OpenTelemetry\\SDK\\Trace\\TracerProvider',
        'OpenTelemetry\\SDK\\Trace\\SpanProcessor\\BatchSpanProcessor',
    ])
    ->toOnlyBeUsedIn('VirgilDotCodes\\Langfuse\\Tracing');
