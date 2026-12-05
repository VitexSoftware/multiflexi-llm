<?php

declare(strict_types=1);

namespace MultiFlexi\Llm;

/**
 * SPDX-License-Identifier: MIT
 */
final class LlmException extends \RuntimeException
{
    public function __construct(string $message, int $exitCode, public readonly int $httpStatus = 0)
    {
        parent::__construct($message, $exitCode);
    }
}
