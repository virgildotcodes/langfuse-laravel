<?php

declare(strict_types=1);

use Prism\Prism\PrismManager;
use VirgilDotCodes\Langfuse\Prism\TracingPrismManager;

it('does not wrap PrismManager when disabled', function () {
    config(['langfuse.prism_enabled' => false]);

    $manager = $this->app->make(PrismManager::class);

    expect($manager)->not->toBeInstanceOf(TracingPrismManager::class);
});

it('wraps PrismManager when enabled', function () {
    config(['langfuse.prism_enabled' => true]);

    // Re-bootstrap with prism enabled
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Config\LangfuseConfig::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\EventBatcherInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Prompt\PromptManager::class);

    // Manually call the prism integration registration
    $provider = new \VirgilDotCodes\Langfuse\LangfuseServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $manager = $this->app->make(PrismManager::class);

    expect($manager)->toBeInstanceOf(TracingPrismManager::class);
});

it('does not wrap PrismManager when only Laravel AI tracing is enabled', function () {
    config([
        'langfuse.prism_enabled' => false,
        'langfuse.laravel_ai_enabled' => true,
    ]);

    // Re-bootstrap with Laravel AI enabled
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Config\LangfuseConfig::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\EventBatcherInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Prompt\PromptManager::class);

    // Manually call the prism integration registration
    $provider = new \VirgilDotCodes\Langfuse\LangfuseServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $manager = $this->app->make(PrismManager::class);

    expect($manager)->not->toBeInstanceOf(TracingPrismManager::class);
});
