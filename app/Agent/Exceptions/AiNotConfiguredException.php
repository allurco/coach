<?php

declare(strict_types=1);

namespace App\Agent\Exceptions;

use RuntimeException;

class AiNotConfiguredException extends RuntimeException
{
    public static function forUser(): self
    {
        return new self((string) __('coach.errors.ai_not_configured'));
    }
}
