<?php

declare(strict_types=1);

namespace App\Data\Prs;

final readonly class OprfInput
{
    public function __construct(public string $blindedInput, public string $blindFactor)
    {
    }
}
