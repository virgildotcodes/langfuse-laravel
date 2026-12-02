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
        'VirgilDotCodes\\Langfuse\\Api\IngestionApiClient',
        'VirgilDotCodes\\Langfuse\\Api\OtelTraceApiClient',
        'VirgilDotCodes\\Langfuse\\Api\PromptApiClient',
        'VirgilDotCodes\\Langfuse\\Api\ScoreApiClient',
        'VirgilDotCodes\\Langfuse\\Api\ObservationApiClient',
        'VirgilDotCodes\\Langfuse\\Api\MetricsApiClient',
        'VirgilDotCodes\\Langfuse\\Api\DatasetApiClient',
        'VirgilDotCodes\\Langfuse\\Api\DatasetItemApiClient',
        'VirgilDotCodes\\Langfuse\\Api\ExperimentApiClient',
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

arch('recording batcher implements batcher interface')
    ->expect('VirgilDotCodes\\Langfuse\\Testing\RecordingEventBatcher')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\EventBatcherInterface');

arch('tracing provider extends prism provider')
    ->expect('VirgilDotCodes\\Langfuse\\Prism\TracingProvider')
    ->toExtend('Prism\Prism\Providers\Provider');

arch('tracing manager extends prism manager')
    ->expect('VirgilDotCodes\\Langfuse\\Prism\TracingPrismManager')
    ->toExtend('Prism\Prism\PrismManager');

arch('queued event batcher implements batcher interface')
    ->expect('VirgilDotCodes\\Langfuse\\Batch\QueuedEventBatcher')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\EventBatcherInterface');

arch('send ingestion batch job implements should queue')
    ->expect('VirgilDotCodes\\Langfuse\\Jobs\SendIngestionBatchJob')
    ->toImplement('Illuminate\\Contracts\\Queue\\ShouldQueue');

arch('send scores batch job implements should queue')
    ->expect('VirgilDotCodes\\Langfuse\\Jobs\SendScoresBatchJob')
    ->toImplement('Illuminate\\Contracts\\Queue\\ShouldQueue');

arch('send otel batch job implements should queue')
    ->expect('VirgilDotCodes\\Langfuse\\Jobs\SendOtelBatchJob')
    ->toImplement('Illuminate\\Contracts\\Queue\\ShouldQueue');

arch('event batcher implements batcher interface')
    ->expect('VirgilDotCodes\\Langfuse\\Batch\EventBatcher')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\EventBatcherInterface');

arch('null event batcher implements batcher interface')
    ->expect('VirgilDotCodes\\Langfuse\\Batch\NullEventBatcher')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\EventBatcherInterface');

arch('otel trace api client implements its interface')
    ->expect('VirgilDotCodes\\Langfuse\\Api\OtelTraceApiClient')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\OtelTraceApiClientInterface');

arch('experiment api client implements its interface')
    ->expect('VirgilDotCodes\\Langfuse\\Api\ExperimentApiClient')
    ->toImplement('VirgilDotCodes\\Langfuse\\Contracts\ExperimentApiClientInterface');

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
