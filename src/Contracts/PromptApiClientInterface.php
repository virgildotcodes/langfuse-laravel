<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\CreatePromptBody;
use VirgilDotCodes\Langfuse\Dto\PromptListResponse;

interface PromptApiClientInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function get(string $name, ?int $version = null, ?string $label = null): ?array;

    public function create(CreatePromptBody $body): ?PromptInterface;

    public function list(?string $name = null, ?string $label = null, ?int $page = null, ?int $limit = null): ?PromptListResponse;
}
