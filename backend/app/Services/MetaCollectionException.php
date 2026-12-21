<?php

namespace App\Services;

final class MetaCollectionException extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $retryable = false, public readonly bool $split = false, public readonly int $retryAfter = 0)
    {
        parent::__construct($reason);
    }
}
