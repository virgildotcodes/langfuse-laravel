<?php

declare(strict_types=1);

use VirgilDotCodes\Langfuse\Dto\CursorMeta;

it('reads cursor meta', function () {
    expect(CursorMeta::fromArray(['limit' => 50, 'cursor' => 'abc'])->hasMore())->toBeTrue()
        ->and(CursorMeta::fromArray(['limit' => 50])->hasMore())->toBeFalse()
        ->and(CursorMeta::fromArray([])->limit)->toBeNull()
        ->and(CursorMeta::fromArray(['limit' => 'nope'])->limit)->toBeNull();
});
