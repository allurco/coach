<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Redacts active secret values (and their base64 / URL-encoded variants)
 * from logs, tool outputs, and Computer stdout/stderr before returning
 * text to the LLM (see ADR 0012).
 */
class SecretScrubber
{
    /**
     * @param  iterable<int, string|null>  $secrets
     */
    public function scrub(string $text, iterable $secrets): string
    {
        if ($text === '') {
            return $text;
        }

        $needles = [];

        foreach ($secrets as $secret) {
            if (! is_string($secret) || mb_strlen($secret) < 4) {
                continue;
            }

            $needles[$secret] = true;

            $base64 = base64_encode($secret);
            if (strlen($base64) >= 4) {
                $needles[$base64] = true;
            }

            $rawUrl = rawurlencode($secret);
            if ($rawUrl !== $secret) {
                $needles[$rawUrl] = true;
            }

            $formUrl = urlencode($secret);
            if ($formUrl !== $secret) {
                $needles[$formUrl] = true;
            }
        }

        if ($needles === []) {
            return $text;
        }

        $sorted = array_keys($needles);
        usort($sorted, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return str_replace($sorted, '[REDACTED]', $text);
    }
}
