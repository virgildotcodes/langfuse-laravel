<?php

declare(strict_types=1);

use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Config\TracingConfig;

function projectEntry(string $publicKey = 'pk-b', string $secretKey = 'sk-b', string $baseUrl = 'https://eu.cloud.langfuse.com'): array
{
    return ['public_key' => $publicKey, 'secret_key' => $secretKey, 'base_url' => $baseUrl];
}

it('knows only the default project when none are named', function (array $config) {
    expect(ProjectsConfig::fromArray($config)->names())->toBe(['default']);
})->with([
    'no projects key' => [[]],
    'null projects' => [['projects' => null]],
    'empty projects' => [['projects' => []]],
]);

it('reads a named project', function () {
    $projects = ProjectsConfig::fromArray(['projects' => ['b' => projectEntry()]]);

    expect($projects->names())->toBe(['default', 'b'])
        ->and($projects->has('b'))->toBeTrue()
        ->and($projects->has('default'))->toBeTrue()
        ->and($projects->has('c'))->toBeFalse();
});

it('swaps only the credentials and base url of a named project', function () {
    $base = new LangfuseConfig(
        publicKey: 'pk-default',
        secretKey: 'sk-default',
        baseUrl: 'https://cloud.langfuse.com',
        flushAt: 25,
        requestTimeout: 7,
        queue: 'langfuse',
        environment: 'staging',
        release: 'v1.2.3',
        tracing: new TracingConfig(sampleRate: 0.25),
        queueMaxPayloadBytes: 1024,
    );

    $config = ProjectsConfig::fromArray(['projects' => ['b' => projectEntry()]])->configFor('b', $base);

    expect($config->publicKey)->toBe('pk-b')
        ->and($config->secretKey)->toBe('sk-b')
        ->and($config->baseUrl)->toBe('https://eu.cloud.langfuse.com')
        ->and($config->flushAt)->toBe(25)
        ->and($config->requestTimeout)->toBe(7)
        ->and($config->queue)->toBe('langfuse')
        ->and($config->environment)->toBe('staging')
        ->and($config->release)->toBe('v1.2.3')
        ->and($config->tracing->sampleRate)->toBe(0.25)
        ->and($config->queueMaxPayloadBytes)->toBe(1024);
});

it('returns the base config for the default project', function () {
    $base = new LangfuseConfig(publicKey: 'pk-default', secretKey: 'sk-default');

    expect(ProjectsConfig::fromArray(['projects' => ['b' => projectEntry()]])->configFor('default', $base))->toBe($base);
});

it('refuses an unknown project name', function () {
    ProjectsConfig::fromArray([])->configFor('b', new LangfuseConfig(publicKey: 'pk', secretKey: 'sk'));
})->throws(InvalidArgumentException::class, 'Unknown Langfuse project "b"');

it('refuses an invalid projects entry', function (mixed $projects, string $message) {
    expect(fn() => ProjectsConfig::fromArray(['projects' => $projects]))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'default inside projects' => [['default' => projectEntry()], '"default" is reserved'],
    'non-array projects' => ['b', 'projects must be an array'],
    'non-array entry' => [['b' => 'pk-b'], 'Langfuse project "b"'],
    'missing public key' => [['b' => ['secret_key' => 'sk', 'base_url' => 'https://x.test']], 'public_key'],
    'missing secret key' => [['b' => ['public_key' => 'pk', 'base_url' => 'https://x.test']], 'secret_key'],
    'missing base url' => [['b' => ['public_key' => 'pk', 'secret_key' => 'sk']], 'base_url'],
    'empty base url' => [['b' => projectEntry(baseUrl: '')], 'base_url'],
    'whitespace base url' => [['b' => projectEntry(baseUrl: '   ')], 'base_url'],
    'non-string base url' => [['b' => ['public_key' => 'pk', 'secret_key' => 'sk', 'base_url' => 42]], 'base_url'],
    'non-string public key' => [['b' => ['public_key' => 42, 'secret_key' => 'sk', 'base_url' => 'https://x.test']], 'public_key'],
    'non-string secret key' => [['b' => ['public_key' => 'pk', 'secret_key' => ['sk'], 'base_url' => 'https://x.test']], 'secret_key'],
    'name with a dot' => [['team.eu' => projectEntry()], 'team.eu'],
    'name with a space' => [['a b' => projectEntry()], 'a b'],
    'name with a trailing newline' => [["team\n" => projectEntry()], 'Invalid Langfuse project name'],
]);

it('trims the base url and removes its trailing slash', function () {
    $config = ProjectsConfig::fromArray(['projects' => ['b' => projectEntry(baseUrl: ' https://langfuse.example.com/ ')]])
        ->configFor('b', new LangfuseConfig(publicKey: 'pk', secretKey: 'sk'));

    expect($config->baseUrl)->toBe('https://langfuse.example.com');
});

it('allows empty credentials', function () {
    $config = ProjectsConfig::fromArray(['projects' => [
        'b' => projectEntry(publicKey: '', secretKey: ''),
        'c' => ['public_key' => null, 'secret_key' => null, 'base_url' => 'https://c.test'],
    ]]);
    $base = new LangfuseConfig(publicKey: 'pk', secretKey: 'sk');

    expect($config->configFor('b', $base)->publicKey)->toBe('')
        ->and($config->configFor('b', $base)->secretKey)->toBe('')
        ->and($config->configFor('c', $base)->publicKey)->toBe('')
        ->and($config->configFor('c', $base)->secretKey)->toBe('');
});

it('accepts numeric and hyphenated names and looks them up literally', function () {
    $projects = ProjectsConfig::fromArray(['projects' => [
        '0' => projectEntry(publicKey: 'pk-zero'),
        '01' => projectEntry(publicKey: 'pk-zero-one'),
        'team-eu' => projectEntry(publicKey: 'pk-team-eu'),
    ]]);
    $base = new LangfuseConfig(publicKey: 'pk', secretKey: 'sk');

    expect($projects->names())->toBe(['default', '0', '01', 'team-eu'])
        ->and($projects->configFor('0', $base)->publicKey)->toBe('pk-zero')
        ->and($projects->configFor('01', $base)->publicKey)->toBe('pk-zero-one')
        ->and($projects->configFor('team-eu', $base)->publicKey)->toBe('pk-team-eu')
        ->and($projects->has('1'))->toBeFalse();
});

it('keeps a named project on its own url when the default is self-hosted', function () {
    $projects = ProjectsConfig::fromArray([
        'base_url' => 'https://langfuse.internal.example.com',
        'projects' => ['b' => projectEntry(baseUrl: 'https://cloud.langfuse.com')],
    ]);
    $base = LangfuseConfig::fromArray(['base_url' => 'https://langfuse.internal.example.com']);

    expect($projects->configFor('b', $base)->baseUrl)->toBe('https://cloud.langfuse.com');
});
