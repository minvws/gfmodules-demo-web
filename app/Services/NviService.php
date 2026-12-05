<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Nvi\NviRegistration;
use App\Data\Nvi\NviRegistrationRequest;
use App\Data\Nvi\NviSearchPage;
use App\Data\Nvi\NviSearchRequest;
use App\Data\OAuth\OAuthTokenRequest;
use Generator;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Container\Attributes\Config;
use Illuminate\Container\Attributes\Give;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpFoundation\Response;
use UnexpectedValueException;

class NviService
{
    protected const OAUTH_SCOPE_READ = 'nvi:read';

    protected const OAUTH_SCOPE_WRITE = 'nvi:create';

    protected const OAUTH_SCOPE_DELETE = 'nvi:delete';

    protected const OAUTH_SCOPE_LOCALIZE = 'nvi:localize';

    public function __construct(
        #[Give('gfmodules.nvi_client')]
        protected Client $nviClient,
        #[Give('gfmodules.nvi_oauth_client')]
        protected Client $oauthClient,
        protected OAuthTokenService $oauthTokenService,
        protected PayloadSerializer $payloadSerializer,
        #[Config('gfmodules.nvi.url')]
        protected string $nviUrl,
        #[Config('gfmodules.nvi.client_id')]
        protected string $clientId,
        #[Config('gfmodules.nvi.client_organization_external_id')]
        protected string $clientOrganizationExternalId,
        #[Config('gfmodules.nvi.subject_identifier_system')]
        protected string $subjectIdentifierSystem,
        #[Config('gfmodules.nvi.custodian_extension_url')]
        protected string $custodianExtensionUrl,
        #[Config('gfmodules.nvi.custodian_identifier_system')]
        protected string $custodianIdentifierSystem,
        #[Config('gfmodules.nvi.custodian_identifier_value')]
        protected string $custodianIdentifierValue,
        #[Config('gfmodules.nvi.source_identifier_system')]
        protected string $sourceIdentifierSystem,
        #[Config('gfmodules.nvi.source_identifier_value')]
        protected string $sourceIdentifierValue,
        #[Config('gfmodules.nvi.list_code')]
        protected string $listCode,
        #[Config('gfmodules.nvi.list_code_system')]
        protected string $listCodeSystem,
        #[Config('gfmodules.nvi.list_code_display')]
        protected string $listCodeDisplay,
    ) {
    }

    /**
     * @throws GuzzleException
     * @throws JsonException
     */
    private function getOauthToken(string $scope): string
    {
        return $this->oauthTokenService->getAccessToken(
            $this->oauthClient,
            new OAuthTokenRequest(
                $this->nviUrl,
                $scope,
                $this->clientId,
                $this->clientOrganizationExternalId,
                $this->sourceIdentifierValue,
            ),
        );
    }

    /**
     * @throws GuzzleException
     * @throws JsonException
     */
    public function retrieveList(string $subjectIdentifier): NviSearchPage
    {
        $token = $this->getOauthToken(self::OAUTH_SCOPE_LOCALIZE);

        $response = $this->nviClient->get('fhir/List', [
            'headers' => [
                'Authorization' => "Bearer $token",
            ],
            'query' => (new NviSearchRequest(
                subjectIdentifier: $this->subjectIdentifierSystem . '|' . $subjectIdentifier,
            ))->toQuery(),
        ]);

        if ($response->getStatusCode() !== Response::HTTP_OK) {
            throw new UnexpectedValueException('Unexpected NVI HTTP status.', $response->getStatusCode());
        }

        return $this->payloadSerializer->decode((string) $response->getBody(), NviSearchPage::class);
    }

    /**
     * @return Generator<int, NviRegistration>
     *
     * @throws GuzzleException
     * @throws JsonException
     */
    public function retrieveRegistrations(): Generator
    {
        return $this->retrieveAllRegistrations(self::OAUTH_SCOPE_READ);
    }

    /**
     * @return Generator<int, NviRegistration>
     *
     * @throws GuzzleException
     * @throws JsonException
     */
    public function localizeRegistrations(string $subjectIdentifier): Generator
    {
        if (trim($subjectIdentifier) === '') {
            throw new InvalidArgumentException('A nonempty subject identifier is required for localization.');
        }

        return $this->retrieveAllRegistrations(
            self::OAUTH_SCOPE_LOCALIZE,
            $this->subjectIdentifierSystem . '|' . $subjectIdentifier,
        );
    }

    /**
     * @return Generator<int, NviRegistration>
     *
     * @throws GuzzleException
     * @throws JsonException
     */
    private function retrieveAllRegistrations(string $scope, ?string $subjectIdentifier = null): Generator
    {
        $token = $this->getOauthToken($scope);
        $offset = 0;
        $seenIds = [];
        $total = null;

        do {
            $response = $this->nviClient->get('fhir/List', [
                'headers' => [
                    'Authorization' => "Bearer $token",
                    'Accept' => 'application/fhir+json',
                ],
                'query' => (new NviSearchRequest($subjectIdentifier, count: 100, offset: $offset))->toQuery(),
            ]);

            if ($response->getStatusCode() !== Response::HTTP_OK) {
                throw new UnexpectedValueException('Unexpected NVI HTTP status.', $response->getStatusCode());
            }

            $page = $this->payloadSerializer->decode((string) $response->getBody(), NviSearchPage::class);

            if ($total !== null && $page->total !== $total) {
                throw new UnexpectedValueException('NVI search results changed during pagination.');
            }

            $total = $page->total;
            $pageCount = count($page->registrations);

            if (
                $offset + $pageCount > $total
                || ($pageCount === 0 && $offset < $total)
            ) {
                throw new UnexpectedValueException('Incomplete or inconsistent NVI search results.');
            }

            foreach ($page->registrations as $registration) {
                if (isset($seenIds[$registration->id])) {
                    throw new UnexpectedValueException('Duplicate NVI registration during pagination.');
                }

                $seenIds[$registration->id] = true;
                yield $registration;
            }

            $offset += $pageCount;
        } while ($offset < $total);
    }

    /**
     * @throws GuzzleException
     * @throws JsonException
     */
    public function createListReference(string $subjectIdentifier): void
    {
        $token = $this->getOauthToken(self::OAUTH_SCOPE_WRITE);

        try {
            $response = $this->nviClient->post('fhir/List', [
                'headers' => [
                    'Authorization' => "Bearer $token",
                    'Content-Type' => 'application/fhir+json',
                ],
                'body' => $this->payloadSerializer->encode(new NviRegistrationRequest(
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
                )),
            ]);

            if (!in_array($response->getStatusCode(), [Response::HTTP_OK, Response::HTTP_CREATED], true)) {
                throw new UnexpectedValueException('Unexpected NVI HTTP status.', $response->getStatusCode());
            }
        } catch (ClientException $exception) {
            if ($exception->getResponse()->getStatusCode() === Response::HTTP_CONFLICT) {
                // A 409 conflict is expected and can be ignored.
                return;
            }

            throw $exception;
        }
    }
}
