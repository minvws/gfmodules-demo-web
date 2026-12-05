<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\OAuth\OAuthTokenRequest;
use App\Data\Prs\OprfInput;
use App\Data\Prs\PrsExchangeRequest;
use App\Data\Prs\PrsOprfRequest;
use App\Data\Prs\PrsPseudonym;
use App\Data\Prs\PrsRecipient;
use App\Enums\PrsExchangeType;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Container\Attributes\Config;
use Illuminate\Container\Attributes\Give;
use JsonException;
use Noxlogic\Oprf\OprfClient;
use UnexpectedValueException;

class PrsService
{
    protected const OAUTH_SCOPE_OPRF = 'prs:oprf-pseudonym';

    public function __construct(
        #[Give('gfmodules.prs_client')]
        protected Client $prsClient,
        #[Give('gfmodules.prs_oauth_token_service')]
        protected OAuthTokenService $oauthTokenService,
        protected OprfClient $oprfClient,
        protected PayloadSerializer $payloadSerializer,
        #[Config('gfmodules.prs.url')]
        protected string $prsUrl,
        #[Config('gfmodules.prs.client_id')]
        protected string $clientId,
        #[Config('gfmodules.prs.client_organization_external_id')]
        protected string $clientOrganizationExternalId,
    ) {
    }

    /**
     * @throws GuzzleException
     * @throws JsonException
     */
    private function getOauthToken(string $scope): string
    {
        return $this->oauthTokenService->getAccessToken(
            new OAuthTokenRequest($this->prsUrl, $scope, $this->clientId, $this->clientOrganizationExternalId),
        );
    }

    public function createInput(string $bsn, PrsRecipient $recipient): OprfInput
    {
        $personalIdentifier = [
            'landCode' => 'NL',
            'type' => 'BSN',
            'value' => $bsn,
        ];

        $info = $recipient->organization . '|' . $recipient->scope . '|v1';
        $pid = json_encode($personalIdentifier, JSON_THROW_ON_ERROR);
        $pseudoInput = hash_hkdf('sha256', $pid, 32, $info, '');
        $blind = $this->oprfClient->blind($pseudoInput);

        return new OprfInput(
            sodium_bin2base64($blind->blindedElement, SODIUM_BASE64_VARIANT_URLSAFE),
            sodium_bin2base64($blind->blind, SODIUM_BASE64_VARIANT_URLSAFE),
        );
    }

    /**
     * @throws GuzzleException
     * @throws JsonException
     */
    public function evaluate(PrsOprfRequest $request): PrsPseudonym
    {
        $token = $this->getOauthToken(self::OAUTH_SCOPE_OPRF);

        $response = $this->prsClient->post('oprf/eval', [
            'headers' => [
                'Authorization' => "Bearer $token",
                'Content-Type' => 'application/json',
            ],
            'body' => $this->payloadSerializer->encode($request),
        ]);

        if ($response->getStatusCode() !== 200) {
            throw new UnexpectedValueException('Unexpected PRS HTTP status.', $response->getStatusCode());
        }

        return $this->payloadSerializer->decode((string) $response->getBody(), PrsPseudonym::class);
    }

    /**
     * @throws GuzzleException
     */
    public function exchangePseudonym(PrsExchangeRequest $request): PrsPseudonym
    {
        $endpoint = match ($request->type) {
            PrsExchangeType::Reversible => 'exchange/reversible-pseudonym',
            PrsExchangeType::Irreversible => 'exchange/irreversible-pseudonym',
        };

        $token = $this->getOauthToken('prs:pseudonym');
        $response = $this->prsClient->post($endpoint, [
            'headers' => [
                'Authorization' => "Bearer $token",
                'Accept' => 'application/jwe',
                'Content-Type' => 'application/json',
            ],
            'body' => $this->payloadSerializer->encode($request),
        ]);

        if ($response->getStatusCode() !== 201) {
            throw new UnexpectedValueException('Unexpected PRS HTTP status.', $response->getStatusCode());
        }

        $jwe = (string) $response->getBody();
        $contentType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));

        if ($contentType !== 'application/jwe' || trim($jwe) === '') {
            throw new UnexpectedValueException('PRS returned an unexpected pseudonym response.');
        }

        return new PrsPseudonym($jwe);
    }
}
