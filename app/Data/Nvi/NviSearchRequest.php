<?php

declare(strict_types=1);

namespace App\Data\Nvi;

use InvalidArgumentException;

final readonly class NviSearchRequest
{
    public function __construct(
        public ?string $subjectIdentifier = null,
        public ?int $count = null,
        public ?int $offset = null,
    ) {
        if (
            ($subjectIdentifier !== null && trim($subjectIdentifier) === '')
            || ($count !== null && $count < 1)
            || ($offset !== null && $offset < 0)
        ) {
            throw new InvalidArgumentException('Invalid NVI search parameters.');
        }
    }

    /** @return array{'subject:identifier'?: string, _count?: int, _offset?: int} */
    public function toQuery(): array
    {
        $query = [];

        if ($this->subjectIdentifier !== null) {
            $query['subject:identifier'] = $this->subjectIdentifier;
        }
        if ($this->count !== null) {
            $query['_count'] = $this->count;
        }
        if ($this->offset !== null) {
            $query['_offset'] = $this->offset;
        }

        return $query;
    }
}
