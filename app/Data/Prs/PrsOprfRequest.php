<?php

declare(strict_types=1);

namespace App\Data\Prs;

final readonly class PrsOprfRequest
{
    public function __construct(
        public string $encryptedPersonalId,
        public string $recipientOrganization,
        public string $recipientScope,
    ) {
    }
}
