<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\Prs\PrsOprfRequest;
use App\Services\NviService;
use App\Services\PrsService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

class ServiceBindingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'gfmodules.prs.url' => 'https://prs.example.test/api/',
            'gfmodules.prs.oauth_url' => 'https://prs-auth.example.test/oauth/',
            'gfmodules.prs.client_id' => 'prs-client',
            'gfmodules.prs.client_organization_external_id' => 'prs-organization',
            'gfmodules.prs.recipient_organization' => 'ura:90000201',
            'gfmodules.prs.recipient_scope' => 'nationale-verwijsindex',
            'gfmodules.nvi.url' => 'https://nvi.example.test/api/',
            'gfmodules.nvi.oauth_url' => 'https://nvi-auth.example.test/oauth/',
            'gfmodules.nvi.client_id' => 'nvi-client',
            'gfmodules.nvi.client_organization_external_id' => 'nvi-organization',
            'gfmodules.nvi.subject_identifier_system' => 'urn:test:subject',
            'gfmodules.nvi.custodian_extension_url' => 'urn:test:custodian',
            'gfmodules.nvi.custodian_identifier_system' => 'urn:test:ura',
            'gfmodules.nvi.custodian_identifier_value' => '90000201',
            'gfmodules.nvi.source_identifier_system' => 'urn:test:source',
            'gfmodules.nvi.source_identifier_value' => 'test-ehr',
            'gfmodules.nvi.list_code' => 'LaboratoryTestResult',
            'gfmodules.nvi.list_code_system' => 'urn:test:data-category',
            'gfmodules.nvi.list_code_display' => 'Laboratorium Uitslagen',
        ]);

        $bindings = [
            'gfmodules.prs_client',
            'gfmodules.prs_oauth_client',
            'gfmodules.nvi_client',
            'gfmodules.nvi_oauth_client',
        ];

        foreach ($bindings as $binding) {
            $this->app->make($binding)->getConfig('handler')->setHandler(new MockHandler());
        }

        $this->app->instance(Client::class, new Client(['handler' => new MockHandler()]));
    }

    public function testPrsContextualBindingsUseTheConfiguredClientsAndRecipient(): void
    {
        $history = [];
        $this->mockClient(
            'gfmodules.prs_oauth_client',
            new Response(200, [], '{"access_token":"prs-token"}'),
            $history,
        );
        $this->mockClient('gfmodules.prs_client', new Response(200, [], '{"jwe":"encrypted-output"}'), $history);

        $result = $this->app->make(PrsService::class)->evaluate(new PrsOprfRequest(
            'blinded-input',
            'ura:90000201',
            'nationale-verwijsindex',
        ));

        self::assertSame('encrypted-output', $result->jwe);
        self::assertCount(2, $history);
        self::assertSame('https://prs-auth.example.test/oauth/token', (string) $history[0]['request']->getUri());
        parse_str((string) $history[0]['request']->getBody(), $tokenParameters);
        self::assertSame([
            'target_audience' => 'https://prs.example.test/api',
            'grant_type' => 'client_credentials',
            'scope' => 'prs:oprf-pseudonym',
            'client_id' => 'prs-client',
            'organization_external_id' => 'prs-organization',
        ], $tokenParameters);
        self::assertSame('POST', $history[1]['request']->getMethod());
        self::assertSame('https://prs.example.test/api/oprf/eval', (string) $history[1]['request']->getUri());
        self::assertSame('Bearer prs-token', $history[1]['request']->getHeaderLine('Authorization'));
        self::assertSame([
            'encryptedPersonalId' => 'blinded-input',
            'recipientOrganization' => 'ura:90000201',
            'recipientScope' => 'nationale-verwijsindex',
        ], json_decode((string) $history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testNviContextualBindingsUseTheConfiguredSubjectAndOAuthParameters(): void
    {
        $history = [];
        $this->mockClient(
            'gfmodules.nvi_oauth_client',
            new Response(200, [], '{"access_token":"nvi-token"}'),
            $history,
        );
        $this->mockClient(
            'gfmodules.nvi_client',
            new Response(200, [], '{"resourceType":"Bundle","type":"searchset","total":0,"entry":[]}'),
            $history,
        );

        $result = $this->app->make(NviService::class)->retrieveList('encoded-subject');

        self::assertSame(0, $result->total);
        self::assertSame([], $result->registrations);
        self::assertCount(2, $history);
        self::assertSame('https://nvi-auth.example.test/oauth/token', (string) $history[0]['request']->getUri());
        parse_str((string) $history[0]['request']->getBody(), $tokenParameters);
        self::assertSame([
            'target_audience' => 'https://nvi.example.test/api',
            'grant_type' => 'client_credentials',
            'scope' => 'nvi:localize',
            'client_id' => 'nvi-client',
            'organization_external_id' => 'nvi-organization',
            'source_id' => 'test-ehr',
        ], $tokenParameters);
        self::assertSame('GET', $history[1]['request']->getMethod());
        self::assertSame('/api/fhir/List', $history[1]['request']->getUri()->getPath());
        self::assertSame('nvi.example.test', $history[1]['request']->getUri()->getHost());
        self::assertSame('Bearer nvi-token', $history[1]['request']->getHeaderLine('Authorization'));
        parse_str($history[1]['request']->getUri()->getQuery(), $query);
        self::assertSame(['subject:identifier' => 'urn:test:subject|encoded-subject'], $query);
    }

    public function testNviRegistrationIgnoresAnExistingReferenceConflict(): void
    {
        $history = [];
        $this->mockClient(
            'gfmodules.nvi_oauth_client',
            new Response(200, [], '{"access_token":"nvi-token"}'),
            $history,
        );
        $this->mockClient('gfmodules.nvi_client', new Response(409), $history);

        $this->app->make(NviService::class)->createListReference('encoded-subject');

        self::assertCount(2, $history);
        self::assertSame('POST', $history[1]['request']->getMethod());
        self::assertSame('https://nvi.example.test/api/fhir/List', (string) $history[1]['request']->getUri());
        self::assertSame('application/fhir+json', $history[1]['request']->getHeaderLine('Content-Type'));
        $payload = json_decode((string) $history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            ['system' => 'urn:test:subject', 'value' => 'encoded-subject'],
            $payload['subject']['identifier'],
        );
        self::assertSame('90000201', $payload['extension'][0]['valueReference']['identifier']['value']);
        self::assertSame('test-ehr', $payload['source']['identifier']['value']);
        parse_str((string) $history[0]['request']->getBody(), $tokenParameters);
        self::assertSame('nvi:create', $tokenParameters['scope']);
    }

    public function testNviRegistrationDoesNotHideAuthorizationFailures(): void
    {
        $history = [];
        $this->mockClient(
            'gfmodules.nvi_oauth_client',
            new Response(200, [], '{"access_token":"nvi-token"}'),
            $history,
        );
        $this->mockClient('gfmodules.nvi_client', new Response(403), $history);

        $this->expectException(ClientException::class);
        $this->expectExceptionCode(403);

        $this->app->make(NviService::class)->createListReference('encoded-subject');
    }

    /**
     * @param array<int, array{
     *     request: RequestInterface,
     *     response: ?ResponseInterface,
     *     error: mixed,
     *     options: array<string, mixed>
     * }> $history
     */
    private function mockClient(string $binding, Response $response, array &$history): void
    {
        $client = $this->app->make($binding);
        self::assertInstanceOf(Client::class, $client);

        $handler = $client->getConfig('handler');
        $handler->setHandler(new MockHandler([$response]));
        $handler->push(Middleware::history($history));
    }
}
