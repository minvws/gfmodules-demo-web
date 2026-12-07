<?php

declare(strict_types=1);

namespace App\Data\Nvi;

final readonly class NviRegistration
{
    public function __construct(
        public string $id,
        public string $ura,
        public string $sourceId,
        public ?string $typeDisplay = null,
    ) {
    }
}
