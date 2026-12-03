<?php

declare(strict_types=1);

use VirgilDotCodes\Langfuse\Dto\OtelExportResult;

it('describes a successful export', function () {
    $result = OtelExportResult::success();

    expect($result->accepted)->toBeTrue()
        ->and($result->retryable)->toBeFalse()
        ->and($result->hasPartialFailure())->toBeFalse();
});

it('describes a partial success as accepted but not retryable', function () {
    $result = OtelExportResult::partial(2, 'two rejected');

    expect($result->accepted)->toBeTrue()
        ->and($result->retryable)->toBeFalse()
        ->and($result->rejectedSpans)->toBe(2)
        ->and($result->errorMessage)->toBe('two rejected')
        ->and($result->hasPartialFailure())->toBeTrue();
});

it('describes a failed export', function () {
    $result = OtelExportResult::failed(status: 429, retryable: true, retryAfterSeconds: 30, errorMessage: 'slow down');

    expect($result->accepted)->toBeFalse()
        ->and($result->retryable)->toBeTrue()
        ->and($result->status)->toBe(429)
        ->and($result->retryAfterSeconds)->toBe(30)
        ->and($result->errorMessage)->toBe('slow down');
});

it('describes a transport error as retryable with no status', function () {
    $result = OtelExportResult::transportError('connection reset');

    expect($result->accepted)->toBeFalse()
        ->and($result->retryable)->toBeTrue()
        ->and($result->status)->toBeNull();
});
