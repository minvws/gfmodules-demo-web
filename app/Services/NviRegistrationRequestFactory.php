<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Nvi\NviRegistrationRequest;
use Illuminate\Container\Attributes\Config;

final readonly class NviRegistrationRequestFactory
{
    public function __construct(
        #[Config('gfmodules.nvi.subject_identifier_system')]
        private string $subjectIdentifierSystem,
        #[Config('gfmodules.nvi.custodian_extension_url')]
        private string $custodianExtensionUrl,
        #[Config('gfmodules.nvi.custodian_identifier_system')]
        private string $custodianIdentifierSystem,
        #[Config('gfmodules.nvi.custodian_identifier_value')]
        private string $custodianIdentifierValue,
        #[Config('gfmodules.nvi.source_identifier_system')]
        private string $sourceIdentifierSystem,
        #[Config('gfmodules.nvi.source_identifier_value')]
        private string $sourceIdentifierValue,
        #[Config('gfmodules.nvi.list_code')]
        private string $listCode,
        #[Config('gfmodules.nvi.list_code_system')]
        private string $listCodeSystem,
        #[Config('gfmodules.nvi.list_code_display')]
        private string $listCodeDisplay,
    ) {
    }

    public function create(string $subjectIdentifier): NviRegistrationRequest
    {
        return new NviRegistrationRequest(
            subjectIdentifier: $subjectIdentifier,
            subjectIdentifierSystem: $this->subjectIdentifierSystem,
            custodianExtensionUrl: $this->custodianExtensionUrl,
            custodianIdentifierSystem: $this->custodianIdentifierSystem,
            custodianIdentifierValue: $this->custodianIdentifierValue,
            sourceIdentifierSystem: $this->sourceIdentifierSystem,
            sourceIdentifierValue: $this->sourceIdentifierValue,
            listCode: $this->listCode,
            listCodeSystem: $this->listCodeSystem,
            listCodeDisplay: $this->listCodeDisplay,
        );
    }
}
