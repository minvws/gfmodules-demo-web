<?php

declare(strict_types=1);

namespace App\Data\Nvi;

use JsonSerializable;
use Override;

final readonly class NviRegistrationRequest implements JsonSerializable
{
    public function __construct(
        public string $subjectIdentifier,
        public string $subjectIdentifierSystem,
        public string $custodianExtensionUrl,
        public string $custodianIdentifierSystem,
        public string $custodianIdentifierValue,
        public string $sourceIdentifierSystem,
        public string $sourceIdentifierValue,
        public string $listCode,
        public string $listCodeSystem,
        public string $listCodeDisplay,
    ) {
    }

    /** @return array<string, mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'resourceType' => 'List',
            'extension' => [[
                'valueReference' => ['identifier' => [
                    'system' => $this->custodianIdentifierSystem,
                    'value' => $this->custodianIdentifierValue,
                ]],
                'url' => $this->custodianExtensionUrl,
            ]],
            'subject' => ['identifier' => [
                'system' => $this->subjectIdentifierSystem,
                'value' => $this->subjectIdentifier,
            ]],
            'source' => [
                'identifier' => ['system' => $this->sourceIdentifierSystem, 'value' => $this->sourceIdentifierValue],
                'type' => 'Device',
            ],
            'status' => 'current',
            'mode' => 'working',
            'emptyReason' => ['coding' => [[
                'code' => 'withheld',
                'system' => 'http://terminology.hl7.org/CodeSystem/list-empty-reason',
            ]]],
            'code' => ['coding' => [[
                'code' => $this->listCode,
                'system' => $this->listCodeSystem,
                'display' => $this->listCodeDisplay,
            ]]],
        ];
    }
}
