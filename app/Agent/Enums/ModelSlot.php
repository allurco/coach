<?php

declare(strict_types=1);

namespace App\Agent\Enums;

/**
 * Abstract model roles Coach selects from instead of naming concrete
 * vendor models at call sites (see ADR 0008).
 */
enum ModelSlot: string
{
    case Interactive = 'interactive';
    case Background = 'background';

    public static function fromString(self|string $slot): self
    {
        if ($slot instanceof self) {
            return $slot;
        }

        return self::tryFrom($slot) ?? self::Background;
    }
}
