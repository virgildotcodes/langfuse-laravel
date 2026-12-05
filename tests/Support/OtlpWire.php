<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads what the real client posted to Langfuse's OTLP endpoint through
 * Http::fake(): every request body decoded, every span of every resource and
 * scope, keyed by span id.
 */
final class OtlpWire
{
    private const OTLP_PATH = '/api/public/otel/v1/traces';

    /**
     * @return list<array<string, mixed>>
     */
    public static function bodies(): array
    {
        $bodies = [];

        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            if (str_ends_with($request->url(), self::OTLP_PATH)) {
                /** @var array<string, mixed> $body */
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                $bodies[] = $body;
            }
        }

        return $bodies;
    }

    public static function requestCount(): int
    {
        return count(self::bodies());
    }

    /**
     * The names of the spans posted to each destination - the URL and the
     * Authorization header together - in the order they were posted, each as
     * often as it was posted.
     *
     * @return array<string, list<string>>
     */
    public static function namesByDestination(): array
    {
        $names = [];

        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            if (! str_ends_with($request->url(), self::OTLP_PATH)) {
                continue;
            }

            /** @var array<string, mixed> $body */
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $destination = self::destination($request->url(), $request->header('Authorization')[0] ?? '');

            foreach (self::spansOf($body) as $span) {
                $names[$destination][] = $span['name'];
            }
        }

        return $names;
    }

    /**
     * How namesByDestination() names a destination.
     */
    public static function destination(string $url, string $authorization): string
    {
        return $url . ' ' . $authorization;
    }

    /**
     * Every span posted so far, keyed by span id.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function spans(): array
    {
        $spans = [];

        foreach (self::bodies() as $body) {
            foreach (self::spansOf($body) as $span) {
                $spans[$span['spanId']] = $span;
            }
        }

        return $spans;
    }

    /**
     * Every span of one request body, across its resources and scopes.
     *
     * @param array<string, mixed> $body
     * @return list<array<string, mixed>>
     */
    public static function spansOf(array $body): array
    {
        $spans = [];

        foreach ($body['resourceSpans'] ?? [] as $resourceSpans) {
            foreach ($resourceSpans['scopeSpans'] ?? [] as $scopeSpans) {
                foreach ($scopeSpans['spans'] ?? [] as $span) {
                    $spans[] = $span;
                }
            }
        }

        return $spans;
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_values(array_map(fn(array $span): string => $span['name'], self::spans()));
    }

    /**
     * The one posted span with the given name.
     *
     * @return array<string, mixed>
     */
    public static function named(string $name): array
    {
        $matching = array_values(array_filter(self::spans(), fn(array $span): bool => $span['name'] === $name));

        if (count($matching) !== 1) {
            throw new RuntimeException(sprintf('Expected one span named "%s", found %d.', $name, count($matching)));
        }

        return $matching[0];
    }

    /**
     * A span's attributes as PHP values: integers back from their string form,
     * arrays as lists.
     *
     * @param array<string, mixed> $span
     * @return array<string, mixed>
     */
    public static function attributes(array $span): array
    {
        $attributes = [];

        foreach ($span['attributes'] ?? [] as $attribute) {
            $attributes[$attribute['key']] = self::value($attribute['value']);
        }

        return $attributes;
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function value(array $value): mixed
    {
        return match (array_key_first($value)) {
            'intValue' => (int) $value['intValue'],
            'arrayValue' => array_map(self::value(...), $value['arrayValue']['values'] ?? []),
            null => null,
            default => $value[array_key_first($value)],
        };
    }
}
