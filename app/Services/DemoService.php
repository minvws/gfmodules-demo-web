<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Nvi\NviRegistration;
use App\Data\Nvi\NviSearchPage;
use App\Data\Prs\OprfInput;
use App\Data\Prs\PrsOprfRequest;
use App\Data\Prs\PrsPseudonym;
use App\Data\Prs\PrsRecipient;
use Generator;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;

class DemoService
{
    public function __construct(
        protected PrsService $prsService,
        protected NviService $nviService,
        protected PrsRecipient $configuredNviRecipient,
    ) {
    }

    /**
     * Creates a blinded input for the provided BSN.
     */
    public function createPrsInput(string $bsn): OprfInput
    {
        return $this->prsService->createInput($bsn, $this->configuredNviRecipient);
    }

    /**
     * Evaluate the blinded input with the PRS and return the result.
     *
     * @throws GuzzleException
     * @throws JsonException
     */
    public function prsEvaluate(string $input): PrsPseudonym
    {
        $recipient = $this->configuredNviRecipient;

        return $this->prsService->evaluate(new PrsOprfRequest($input, $recipient->organization, $recipient->scope));
    }

    /**
     * @throws GuzzleException
     * @throws JsonException
     */
    public function retrieveFromNVI(string $eval_input, string $blind_factor): NviSearchPage
    {
        $subjectIdentifier = $this->encodeSubjectIdentifier($eval_input, $blind_factor);

        return $this->nviService->retrieveList($subjectIdentifier);
    }

    /**
     * Creates an NVI List entry for the given BSN.
     *
     * @throws GuzzleException
     * @throws JsonException
     */
    public function createNviListEntry(string $bsn): void
    {
        $data = $this->createPrsInput($bsn);
        $blind_factor = $data->blindFactor;

        $result = $this->prsEvaluate($data->blindedInput);

        $subjectIdentifier = $this->encodeSubjectIdentifier($result->jwe, $blind_factor);
        $this->nviService->createListReference($subjectIdentifier);
    }

    /**
     * @return Generator<int, NviRegistration>
     *
     * @throws GuzzleException
     * @throws JsonException
     */
    public function localizeBsn(string $bsn): Generator
    {
        $input = $this->createPrsInput($bsn);
        $result = $this->prsEvaluate($input->blindedInput);

        $subjectIdentifier = $this->encodeSubjectIdentifier($result->jwe, $input->blindFactor);
        foreach ($this->nviService->localizeRegistrations($subjectIdentifier) as $registration) {
            yield $registration;
        }
    }

    protected function encodeSubjectIdentifier(string $oprfJwe, string $blindFactor): string
    {
        $payload = json_encode([
            'evaluated_output' => $oprfJwe,
            'blind_factor' => $blindFactor,
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }
}
