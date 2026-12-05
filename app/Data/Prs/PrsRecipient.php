<?php

declare(strict_types=1);

namespace App\Data\Prs;

final readonly class PrsRecipient
{
    public function __construct(public string $organization, public string $scope)
    {
    }
}
