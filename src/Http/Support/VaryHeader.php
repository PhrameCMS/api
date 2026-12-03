<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http\Support;

use Psr\Http\Message\ResponseInterface;

final readonly class VaryHeader
{
    /**
     * Appends one or more `Vary` header tokens without duplicating or overwriting existing values.
     *
     * @param list<string> $tokens
     */
    public static function merge(ResponseInterface $response, array $tokens): ResponseInterface
    {
        $merged = [];
        $seen = [];

        foreach ($response->getHeader('Vary') as $line) {
            foreach (explode(',', $line) as $part) {
                $trimmed = trim($part);
                if ($trimmed === '') {
                    continue;
                }

                $lower = strtolower($trimmed);
                if (!isset($seen[$lower])) {
                    $seen[$lower] = true;
                    $merged[] = $trimmed;
                }
            }
        }

        foreach ($tokens as $token) {
            $trimmed = trim($token);
            if ($trimmed === '') {
                continue;
            }

            $lower = strtolower($trimmed);
            if (!isset($seen[$lower])) {
                $seen[$lower] = true;
                $merged[] = $trimmed;
            }
        }

        if ($merged === []) {
            return $response;
        }

        return $response->withHeader('Vary', implode(', ', $merged));
    }
}
