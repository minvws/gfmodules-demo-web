<?php

declare(strict_types=1);

namespace App\Data\Prs;

use InvalidArgumentException;
use Symfony\Component\Serializer\Attribute\Ignore;

final readonly class PrsExchangeRequest
{
    public function __construct(
        #[Ignore]
        public string $type,
        public string $recipientOrganization,
        public string $recipientScope,
        public ?string $personalId = null,
        public ?string $reversiblePseudonym = null,
    ) {
        if (
            !in_array($type, ['reversible', 'irreversible'], true)
            || ($personalId !== null) === ($reversiblePseudonym !== null)
            || ($personalId !== null && trim($personalId) === '')
            || ($reversiblePseudonym !== null && trim($reversiblePseudonym) === '')
        ) {
            throw new InvalidArgumentException('Choose a direct pseudonym type and exactly one nonempty identifier.');
        }
    }
}
