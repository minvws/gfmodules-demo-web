<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Nvi\NviRegistration;
use App\Data\Nvi\NviSearchPage;
use Illuminate\Container\Attributes\Config;
use Override;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use UnexpectedValueException;

class NviSearchPageDenormalizer implements DenormalizerInterface
{
    public function __construct(
        #[Config('gfmodules.nvi.custodian_extension_url')]
        private string $custodianExtensionUrl,
        #[Config('gfmodules.nvi.custodian_identifier_system')]
        private string $custodianIdentifierSystem,
        #[Config('gfmodules.nvi.source_identifier_system')]
        private string $sourceIdentifierSystem,
    ) {
    }

    /** @param array<string, mixed> $context */
    #[Override]
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): NviSearchPage
    {
        if (
            !is_array($data)
            || ($data['resourceType'] ?? null) !== 'Bundle'
            || ($data['type'] ?? null) !== 'searchset'
            || !is_int($data['total'] ?? null)
            || $data['total'] < 0
            || !is_array($data['entry'] ?? null)
            || !array_is_list($data['entry'])
        ) {
            throw new UnexpectedValueException('Invalid NVI search bundle.');
        }

        $registrations = [];
        foreach ($data['entry'] as $entry) {
            $registrations[] = $this->registration($entry);
        }

        return new NviSearchPage($data['total'], $registrations);
    }

    /** @param array<string, mixed> $context */
    #[Override]
    public function supportsDenormalization(
        mixed $data,
        string $type,
        ?string $format = null,
        array $context = [],
    ): bool {
        return $type === NviSearchPage::class;
    }

    /** @return array<class-string, bool> */
    #[Override]
    public function getSupportedTypes(?string $format): array
    {
        return [NviSearchPage::class => true];
    }

    private function registration(mixed $entry): NviRegistration
    {
        $resource = is_array($entry) ? ($entry['resource'] ?? null) : null;

        if (
            !is_array($resource)
            || ($resource['resourceType'] ?? null) !== 'List'
            || !is_array($resource['extension'] ?? null)
            || !array_is_list($resource['extension'])
        ) {
            throw new UnexpectedValueException('Invalid NVI registration resource.');
        }

        $ura = null;
        foreach ($resource['extension'] as $extension) {
            if (
                is_array($extension)
                && ($extension['url'] ?? null) === $this->custodianExtensionUrl
                && ($extension['valueReference']['identifier']['system'] ?? null) === $this->custodianIdentifierSystem
            ) {
                $ura = $extension['valueReference']['identifier']['value'] ?? null;
                break;
            }
        }

        $id = $resource['id'] ?? null;
        $source = $resource['source']['identifier']['value'] ?? null;
        $typeDisplay = $resource['type'][0]['coding'][0]['display'] ?? null;

        if (
            !is_string($id) || trim($id) === ''
            || !is_string($ura) || trim($ura) === ''
            || !is_string($source) || trim($source) === ''
            || ($resource['source']['identifier']['system'] ?? null) !== $this->sourceIdentifierSystem
            || ($typeDisplay !== null && !is_string($typeDisplay))
        ) {
            throw new UnexpectedValueException('Missing or invalid NVI registration identifiers.');
        }

        return new NviRegistration($id, $ura, $source, $typeDisplay);
    }
}
