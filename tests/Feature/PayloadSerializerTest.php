<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\Nvi\NviRegistration;
use App\Data\Nvi\NviSearchPage;
use App\Data\OAuth\OAuthTokenRequest;
use App\Data\OAuth\OAuthTokenResponse;
use App\Data\Prs\PrsExchangeRequest;
use App\Data\Prs\PrsOprfRequest;
use App\Data\Prs\PrsPseudonym;
use App\Enums\PrsExchangeType;
use App\Services\NviRegistrationRequestFactory;
use App\Services\NviSearchRequestFactory;
use App\Services\PayloadSerializer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GfmodulesTestCase;
use UnexpectedValueException;

class PayloadSerializerTest extends GfmodulesTestCase
{
    public function testPrsRequestSerializationPreservesWireNamesAndOmitsUnusedIdentifier(): void
    {
        $serializer = $this->app->make(PayloadSerializer::class);
        $oprf = new PrsOprfRequest('blinded-input', 'oin:00000099000000001000', 'requested-domain');

        self::assertSame([
            'encryptedPersonalId' => 'blinded-input',
            'recipientOrganization' => 'oin:00000099000000001000',
            'recipientScope' => 'requested-domain',
        ], json_decode($serializer->encode($oprf), true, 512, JSON_THROW_ON_ERROR));

        $request = new PrsExchangeRequest(
            PrsExchangeType::Reversible,
            'oin:00000099000000001000',
            'requested-domain',
            personalId: 'NL:bsn:999990007',
        );
        self::assertEquals([
            'recipientOrganization' => 'oin:00000099000000001000',
            'recipientScope' => 'requested-domain',
            'personalId' => 'NL:bsn:999990007',
        ], json_decode($serializer->encode($request), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testFhirRegistrationRequestMatchesExistingPayload(): void
    {
        config([
            'gfmodules.nvi.subject_identifier_system' => 'urn:test:subject',
            'gfmodules.nvi.custodian_extension_url' => 'urn:test:custodian',
            'gfmodules.nvi.custodian_identifier_system' => 'urn:test:ura',
            'gfmodules.nvi.custodian_identifier_value' => '00000042',
            'gfmodules.nvi.source_identifier_system' => 'urn:test:source',
            'gfmodules.nvi.source_identifier_value' => 'ehr-a',
            'gfmodules.nvi.list_code' => 'LaboratoryTestResult',
            'gfmodules.nvi.list_code_system' => 'urn:test:category',
            'gfmodules.nvi.list_code_display' => 'Lab',
        ]);
        $request = $this->app->make(NviRegistrationRequestFactory::class)->create('encoded-subject');

        self::assertSame([
            'resourceType' => 'List',
            'extension' => [[
                'valueReference' => ['identifier' => ['system' => 'urn:test:ura', 'value' => '00000042']],
                'url' => 'urn:test:custodian',
            ]],
            'subject' => ['identifier' => ['system' => 'urn:test:subject', 'value' => 'encoded-subject']],
            'source' => ['identifier' => ['system' => 'urn:test:source', 'value' => 'ehr-a'], 'type' => 'Device'],
            'status' => 'current',
            'mode' => 'working',
            'emptyReason' => ['coding' => [[
                'code' => 'withheld', 'system' => 'http://terminology.hl7.org/CodeSystem/list-empty-reason',
            ]]],
            'code' => ['coding' => [[
                'code' => 'LaboratoryTestResult', 'system' => 'urn:test:category', 'display' => 'Lab',
            ]]],
        ], json_decode($this->app->make(PayloadSerializer::class)->encode($request), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testResponsesBecomeTypedImmutableObjects(): void
    {
        $serializer = $this->app->make(PayloadSerializer::class);
        $pseudonym = $serializer->decode('{"jwe":"encrypted-output","futureField":"ignored"}', PrsPseudonym::class);
        $token = $serializer->decode(
            '{"access_token":"access-token","token_type":"Bearer"}',
            OAuthTokenResponse::class,
        );
        $resource = $this->nviRegistration('registration-1', '00000042', '0001');
        $resource['type'] = [['coding' => [['display' => 'Ziekenhuis']]]];
        $page = $serializer->decode((string) $this->nviBundle([$resource], 1)->getBody(), NviSearchPage::class);

        self::assertInstanceOf(PrsPseudonym::class, $pseudonym);
        self::assertSame('encrypted-output', $pseudonym->jwe);
        self::assertSame('access-token', $token->accessToken);
        self::assertSame(1, $page->total);
        self::assertInstanceOf(NviRegistration::class, $page->registrations[0]);
        self::assertSame('registration-1', $page->registrations[0]->id);
        self::assertSame('00000042', $page->registrations[0]->ura);
        self::assertSame('0001', $page->registrations[0]->sourceId);
        self::assertSame('Ziekenhuis', $page->registrations[0]->typeDisplay);
    }

    /** @param class-string $type */
    #[DataProvider('invalidResponses')]
    public function testMalformedAndWrongTypeResponsesAreRejected(string $json, string $type): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->app->make(PayloadSerializer::class)->decode($json, $type);
    }

    /** @return array<string, array{string, class-string}> */
    public static function invalidResponses(): array
    {
        return [
            'malformed JSON' => ['{invalid', PrsPseudonym::class],
            'missing JWE' => ['{}', PrsPseudonym::class],
            'numeric JWE' => ['{"jwe":42}', PrsPseudonym::class],
            'boolean JWE' => ['{"jwe":false}', PrsPseudonym::class],
            'null JWE' => ['{"jwe":null}', PrsPseudonym::class],
            'blank JWE' => ['{"jwe":" "}', PrsPseudonym::class],
            'missing access token' => ['{}', OAuthTokenResponse::class],
            'numeric access token' => ['{"access_token":42}', OAuthTokenResponse::class],
            'wrong Bundle type' => [
                '{"resourceType":"Bundle","type":"transaction","total":0,"entry":[]}', NviSearchPage::class,
            ],
            'boolean total' => [
                '{"resourceType":"Bundle","type":"searchset","total":false,"entry":[]}', NviSearchPage::class,
            ],
            'string total' => [
                '{"resourceType":"Bundle","type":"searchset","total":"0","entry":[]}', NviSearchPage::class,
            ],
        ];
    }

    public function testFhirExtensionMatchingUsesConfiguredNamespaces(): void
    {
        config([
            'gfmodules.nvi.custodian_extension_url' => 'urn:test:custodian',
            'gfmodules.nvi.custodian_identifier_system' => 'urn:test:ura',
            'gfmodules.nvi.source_identifier_system' => 'urn:test:source',
        ]);
        $resource = $this->nviRegistration('registration-1', '00000042', 'ehr-a');
        $resource['extension'][0]['url'] = 'urn:test:custodian';
        $resource['extension'][0]['valueReference']['identifier']['system'] = 'urn:test:ura';
        $resource['source']['identifier']['system'] = 'urn:test:source';
        array_unshift($resource['extension'], ['url' => 'urn:other', 'valueString' => 'not-the-ura']);

        $page = $this->app->make(PayloadSerializer::class)->decode(
            (string) $this->nviBundle([$resource], 1)->getBody(),
            NviSearchPage::class,
        );

        self::assertSame('00000042', $page->registrations[0]->ura);
        self::assertSame('ehr-a', $page->registrations[0]->sourceId);
    }

    /** @param array{'subject:identifier'?: string, _count?: int, _offset?: int} $expected */
    #[DataProvider('searchQueries')]
    public function testQueryKeepsZeroOffsetAndOmitsAbsentFields(
        ?string $subjectIdentifier,
        ?int $count,
        ?int $offset,
        array $expected,
    ): void {
        config(['gfmodules.nvi.subject_identifier_system' => 'urn:test:subject']);
        $request = $this->app->make(NviSearchRequestFactory::class)->create($subjectIdentifier, $count, $offset);

        self::assertSame($expected, $request->toQuery());
    }

    /**
     * @return array<string, array{
     *     ?string, ?int, ?int, array{'subject:identifier'?: string, _count?: int, _offset?: int}
     * }>
     */
    public static function searchQueries(): array
    {
        return [
            'no filter or pagination' => [null, null, null, []],
            'first unfiltered page' => [null, 100, 0, ['_count' => 100, '_offset' => 0]],
            'subject without pagination' => [
                'encoded-subject', null, null, ['subject:identifier' => 'urn:test:subject|encoded-subject'],
            ],
            'leading zeros on a later page' => [
                '00000001', 25, 100, [
                    'subject:identifier' => 'urn:test:subject|00000001',
                    '_count' => 25,
                    '_offset' => 100,
                ],
            ],
            'zero subject and offset' => [
                '0', null, 0, ['subject:identifier' => 'urn:test:subject|0', '_offset' => 0],
            ],
        ];
    }

    public function testOauthFormMappingPreservesConfiguredSource(): void
    {
        $request = new OAuthTokenRequest('https://nvi.example.test/api/', 'nvi:read', 'client-id', '00000042', 'ehr-a');

        self::assertSame([
            'target_audience' => 'https://nvi.example.test/api',
            'grant_type' => 'client_credentials',
            'scope' => 'nvi:read',
            'client_id' => 'client-id',
            'organization_external_id' => '00000042',
            'source_id' => 'ehr-a',
        ], $request->toFormParameters());
        self::assertArrayNotHasKey(
            'source_id',
            (new OAuthTokenRequest('https://prs.example.test/api', 'prs:pseudonym', 'client-id', 'caller'))
                ->toFormParameters(),
        );
    }

    public function testAmbiguousExchangeRequestsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PrsExchangeRequest(
            PrsExchangeType::Reversible,
            'receiver',
            'scope',
            personalId: 'pid',
            reversiblePseudonym: 'pseudo',
        );
    }

    #[DataProvider('invalidPagination')]
    public function testInvalidPaginationIsRejected(?int $count, ?int $offset): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->app->make(NviSearchRequestFactory::class)->create(count: $count, offset: $offset);
    }

    /** @return array<string, array{?int, ?int}> */
    public static function invalidPagination(): array
    {
        return [
            'zero count' => [0, null],
            'negative count' => [-1, null],
            'negative offset' => [null, -1],
        ];
    }
}
