<?php

declare(strict_types=1);

use OpenTelemetry\Context\Context;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->in('Feature');

// Every test leaves the OpenTelemetry context as it found it: a scope left
// attached would parent the next test's spans and hide a missing detach.
pest()->afterEach(function () {
    expect(Context::getCurrent())->toBe(Context::getRoot(), 'A test left an OpenTelemetry context attached.');
})->in('.');
