<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Nvi\NviSearchRequest;
use Illuminate\Container\Attributes\Config;

final readonly class NviSearchRequestFactory
{
    public function __construct(
        #[Config('gfmodules.nvi.subject_identifier_system')]
        private string $subjectIdentifierSystem,
    ) {
    }

    public function create(
        ?string $subjectIdentifier = null,
        ?int $count = null,
        ?int $offset = null,
    ): NviSearchRequest {
        $qualifiedSubjectIdentifier = $subjectIdentifier === null
            ? null
            : $this->subjectIdentifierSystem . '|' . $subjectIdentifier;

        return new NviSearchRequest($qualifiedSubjectIdentifier, $count, $offset);
    }
}
