<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Container\Container;
use VirgilDotCodes\Langfuse\Contracts\TraceContextResolverInterface;

/**
 * Default resolver: the userId is the user already authenticated on the default
 * guard. The guard is only read, never asked to authenticate, so tracing cannot
 * trigger remember-me logins, token lookups or login events. No default
 * sessionId exists at the framework level; integrations supply their own.
 */
class AuthTraceContextResolver implements TraceContextResolverInterface
{
    public function __construct(
        private readonly Container $container,
    ) {}

    public function resolveUserId(): ?string
    {
        if (! $this->container->bound(AuthFactory::class)) {
            return null;
        }

        /** @var AuthFactory $auth */
        $auth = $this->container->make(AuthFactory::class);
        $guard = $auth->guard();

        if (! $guard->hasUser()) {
            return null;
        }

        return TraceUserId::from($guard->user());
    }

    public function resolveSessionId(): ?string
    {
        return null;
    }
}
