<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Node\Trouble;
use RuntimeException;

/** The other machine showed a key nobody has confirmed, or another one than last time. The person decides. */
final class Unconfirmed extends RuntimeException implements ShouldntReport
{
    public function __construct(private readonly Trouble $trouble, private readonly bool $ssh, private readonly ?string $before)
    {
        parent::__construct($trouble->getMessage());
    }

    public function render(): JsonResponse
    {
        return new JsonResponse([
            'message' => $this->getMessage(),
            'code' => 'confirm',
            'key' => (string) ($this->trouble->more['host_key'] ?? $this->trouble->more['certificate'] ?? ''),
            'before' => $this->before,
            'ssh' => $this->ssh,
        ], 409);
    }
}
