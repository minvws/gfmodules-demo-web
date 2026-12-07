<?php

declare(strict_types=1);

namespace App\Data\Prs;

use App\Enums\PrsExchangeType;
use InvalidArgumentException;
use Symfony\Component\Serializer\Attribute\Ignore;

final readonly class PrsExchangeRequest
{
    public function __construct(
        #[Ignore]
        public PrsExchangeType $type,
        public string $recipientOrganization,
        public string $recipientScope,
        public ?string $personalId = null,
        public ?string $reversiblePseudonym = null,
    ) {
        if (
            ($personalId !== null) === ($reversiblePseudonym !== null)
            || ($personalId !== null && trim($personalId) === '')
            || ($reversiblePseudonym !== null && trim($reversiblePseudonym) === '')
        ) {
            throw new InvalidArgumentException('Choose exactly one nonempty identifier.');
        }
    }
}
