<?php

declare(strict_types=1);

namespace App\Data\Prs;

use UnexpectedValueException;

final readonly class PrsPseudonym
{
    public function __construct(public string $jwe)
    {
        if (trim($jwe) === '') {
            throw new UnexpectedValueException('Missing encrypted PRS result.');
        }
    }
}
