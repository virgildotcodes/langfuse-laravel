<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Enums;

enum ScoreDataType: string
{
    case NUMERIC = 'NUMERIC';
    case BOOLEAN = 'BOOLEAN';
    case CATEGORICAL = 'CATEGORICAL';
    case TEXT = 'TEXT';
    case CORRECTION = 'CORRECTION';
}
