<?php

declare(strict_types=1);

namespace App\Data\Nvi;

final readonly class NviSearchPage
{
    /** @param list<NviRegistration> $registrations */
    public function __construct(public int $total, public array $registrations)
    {
    }
}
