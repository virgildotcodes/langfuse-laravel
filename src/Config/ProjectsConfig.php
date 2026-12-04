<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Config;

use InvalidArgumentException;

/**
 * The Langfuse projects an application sends to, read from the `langfuse.projects`
 * array. The top-level keys of the config are the `default` project; each named
 * project brings its own keys and base URL and shares every other setting.
 */
readonly class ProjectsConfig
{
    public const DEFAULT = 'default';

    public const NAME_PATTERN = '/^[A-Za-z0-9_-]+\z/';

    /**
     * @param array<string, array{publicKey: string, secretKey: string, baseUrl: string}> $projects the named projects, by name
     */
    private function __construct(
        private array $projects,
    ) {}

    /**
     * @param array<array-key, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $entries = $config['projects'] ?? [];

        if (! is_array($entries)) {
            throw new InvalidArgumentException('Invalid Langfuse projects: projects must be an array keyed by project name.');
        }

        $projects = [];

        foreach ($entries as $key => $entry) {
            $name = self::parseName((string) $key);
            $projects[$name] = self::parseEntry($name, $entry);
        }

        return new self($projects);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return [self::DEFAULT, ...array_map(strval(...), array_keys($this->projects))];
    }

    public function has(string $name): bool
    {
        return $name === self::DEFAULT || array_key_exists($name, $this->projects);
    }

    /**
     * The base config with the named project's keys and base URL; every other
     * setting is shared by all projects.
     */
    public function configFor(string $name, LangfuseConfig $base): LangfuseConfig
    {
        if ($name === self::DEFAULT) {
            return $base;
        }

        $project = $this->projects[$name] ?? throw new InvalidArgumentException(sprintf('Unknown Langfuse project "%s".', $name));

        return self::withProject($project, $base);
    }

    /**
     * @param array{publicKey: string, secretKey: string, baseUrl: string} $project
     */
    private static function withProject(array $project, LangfuseConfig $base): LangfuseConfig
    {
        return new LangfuseConfig(
            publicKey: $project['publicKey'],
            secretKey: $project['secretKey'],
            baseUrl: $project['baseUrl'],
            enabled: $base->enabled,
            flushAt: $base->flushAt,
            requestTimeout: $base->requestTimeout,
            promptCacheTtl: $base->promptCacheTtl,
            prismEnabled: $base->prismEnabled,
            laravelAiEnabled: $base->laravelAiEnabled,
            neuronAiEnabled: $base->neuronAiEnabled,
            queue: $base->queue,
            environment: $base->environment,
            userTracingEnabled: $base->userTracingEnabled,
            sessionTracingEnabled: $base->sessionTracingEnabled,
            serviceName: $base->serviceName,
            compression: $base->compression,
            release: $base->release,
            tracing: $base->tracing,
            queueMaxPayloadBytes: $base->queueMaxPayloadBytes,
        );
    }

    private static function parseName(string $name): string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Invalid Langfuse project name "%s": it must match %s (letters, digits, hyphens and underscores).',
                $name,
                self::NAME_PATTERN,
            ));
        }

        if ($name === self::DEFAULT) {
            throw new InvalidArgumentException('Invalid Langfuse project name "default": "default" is reserved for the top-level public_key, secret_key and base_url.');
        }

        return $name;
    }

    /**
     * @return array{publicKey: string, secretKey: string, baseUrl: string}
     */
    private static function parseEntry(string $name, mixed $entry): array
    {
        if (! is_array($entry)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid Langfuse project "%s": it must be an array with public_key, secret_key and base_url.',
                $name,
            ));
        }

        return [
            'publicKey' => self::parseCredential($name, $entry, 'public_key'),
            'secretKey' => self::parseCredential($name, $entry, 'secret_key'),
            'baseUrl' => self::parseBaseUrl($name, $entry),
        ];
    }

    /**
     * An empty credential is allowed, like the top-level keys, so an environment
     * without the project's keys still boots.
     *
     * @param array<array-key, mixed> $entry
     */
    private static function parseCredential(string $name, array $entry, string $key): string
    {
        $value = self::requireKey($name, $entry, $key) ?? '';

        if (! is_string($value)) {
            throw self::invalid($name, $key, 'must be a string', $value);
        }

        return $value;
    }

    /**
     * Never inherited from the top level, so a project cannot send to another
     * project's server by omission.
     *
     * @param array<array-key, mixed> $entry
     */
    private static function parseBaseUrl(string $name, array $entry): string
    {
        $value = self::requireKey($name, $entry, 'base_url');
        $baseUrl = is_string($value) ? rtrim(trim($value), '/') : '';

        if ($baseUrl === '') {
            throw self::invalid($name, 'base_url', 'must be a non-empty URL', $value);
        }

        return $baseUrl;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function requireKey(string $name, array $entry, string $key): mixed
    {
        if (! array_key_exists($key, $entry)) {
            throw new InvalidArgumentException(sprintf('Invalid Langfuse project "%s": %s is missing.', $name, $key));
        }

        return $entry[$key];
    }

    private static function invalid(string $name, string $key, string $rule, mixed $value): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            'Invalid Langfuse project "%s": %s %s, got %s.',
            $name,
            $key,
            $rule,
            is_string($value) ? sprintf('"%s"', $value) : get_debug_type($value),
        ));
    }
}
