<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Http\Middleware\LangfuseMiddleware;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;

it('creates a trace for the request', function () {
    $fake = Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/api/chat', 'POST');

    $middleware->handle($request, fn() => new Response('OK'));

    $fake->assertTraceCreated('POST api/chat');
});

it('uses route name when available', function () {
    $fake = Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/api/chat', 'POST');

    $route = new \Illuminate\Routing\Route('POST', '/api/chat', fn() => 'ok');
    $route->name('api.chat');
    $request->setRouteResolver(fn() => $route);

    $middleware->handle($request, fn() => new Response('OK'));

    $fake->assertTraceCreated('api.chat');
});

it('sets current trace on the client', function () {
    $fake = Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/test', 'GET');

    $middleware->handle($request, fn() => new Response('OK'));

    expect($fake->currentTrace())->not->toBeInstanceOf(NullLangfuseTrace::class);
});

it('skips trace creation when disabled', function () {
    config(['langfuse.enabled' => false]);

    $this->app->forgetScopedInstances();
    LangfuseTestState::freshConfig($this->app);

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/test', 'GET');

    $response = $middleware->handle($request, fn() => new Response('OK'));

    expect($response->getStatusCode())->toBe(200);
});

it('passes response through unchanged', function () {
    Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/test', 'GET');
    $expectedResponse = new Response('Hello World', 200);

    $response = $middleware->handle($request, fn() => $expectedResponse);

    expect($response)->toBe($expectedResponse);
});

it('includes metadata in trace', function () {
    $fake = Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/api/chat', 'POST');

    $middleware->handle($request, fn() => new Response('OK'));

    $metadata = $fake->observations()[0]->metadata();

    expect($metadata)->toHaveKey('method')
        ->and($metadata['method'])->toBe('POST')
        ->and($metadata)->toHaveKey('source')
        ->and($metadata['source'])->toBe('langfuse-middleware');
});

it('ends the root observation once the response is ready', function () {
    $fake = Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/api/chat', 'POST');

    $middleware->handle($request, fn() => new Response('OK', 201));

    $fake->assertTraceEnded('POST api/chat');

    expect($fake->observations())->toHaveCount(1)
        ->and($fake->observations()[0]->isRoot())->toBeTrue()
        ->and($fake->observations()[0]->output())->toBe('{"status":201}');
});
