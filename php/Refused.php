<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Expected, so not for the log of the panel. `word` is a sentence in resources/lang/<language>/server.php. */
final class Refused extends RuntimeException implements ShouldntReport
{
    /** @param array<string, string|int> $values */
    public function __construct(public readonly string $word, public readonly array $values = [], public readonly int $status = 422)
    {
        parent::__construct(Rules::say($word, $values));
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage(), 'code' => $this->word], $this->status);
    }
}
