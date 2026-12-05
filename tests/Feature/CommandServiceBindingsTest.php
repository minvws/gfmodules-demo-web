<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\OAuth\OAuthTokenRequest;
use App\Data\Prs\PrsExchangeRequest;
use App\Data\Prs\PrsOprfRequest;
use App\Data\Prs\PrsRecipient;
use App\Services\DemoService;
use App\Services\NviService;
use App\Services\OAuthTokenService;
use App\Services\PrsService;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GfmodulesTestCase;
use UnexpectedValueException;

class CommandServiceBindingsTest extends GfmodulesTestCase
{
    public function testStandardServicesAreLazySingletons(): void
    {
        foreach ([PrsService::class, NviService::class, OAuthTokenService::class, DemoService::class] as $type) {
            self::assertSame($this->app->make($type), $this->app->make($type));
        }
        self::assertSame([], $this->history);
    }

    public function testDemoUsesItsInjectedNviRecipientWithoutReadingRecipientConfiguration(): void
    {
        config(['gfmodules.prs.recipient_organization' => null, 'gfmodules.prs.recipient_scope' => null]);
        $this->app->when(DemoService::class)->needs(PrsRecipient::class)->give(
            static fn (): PrsRecipient => new PrsRecipient('injected-receiver', 'injected-scope'),
        );
        $this->queuePrs(new Response(200, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)));

        $result = $this->app->make(DemoService::class)->prsEvaluate('blinded-input');

        self::assertSame(self::JWE, $result->jwe);
        $payload = json_decode((string) $this->history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('injected-receiver', $payload['recipientOrganization']);
        self::assertSame('injected-scope', $payload['recipientScope']);
    }

    public function testDemoKeepsTheNviRecipientProvidedAtResolution(): void
    {
        config([
            'gfmodules.prs.recipient_organization' => 'configured-receiver',
            'gfmodules.prs.recipient_scope' => 'configured-scope',
        ]);
        $demo = $this->app->make(DemoService::class);
        config([
            'gfmodules.prs.recipient_organization' => 'changed-receiver',
            'gfmodules.prs.recipient_scope' => 'changed-scope',
        ]);
        $this->queuePrs(new Response(200, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)));

        $demo->prsEvaluate('blinded-input');

        $payload = json_decode((string) $this->history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('configured-receiver', $payload['recipientOrganization']);
        self::assertSame('configured-scope', $payload['recipientScope']);
    }

    #[DataProvider('invalidNviRecipients')]
    public function testInvalidNviRecipientFailsDuringDemoResolutionWithoutHttp(mixed $organization, mixed $scope): void
    {
        config([
            'gfmodules.prs.recipient_organization' => $organization,
            'gfmodules.prs.recipient_scope' => $scope,
        ]);

        $this->expectException(LogicException::class);
        try {
            $this->app->make(DemoService::class);
        } finally {
            self::assertSame([], $this->history);
        }
    }

    /** @return array<string, array{mixed, mixed}> */
    public static function invalidNviRecipients(): array
    {
        return [
            'missing organization' => [null, 'scope'],
            'numeric organization' => [42, 'scope'],
            'blank organization' => [' ', 'scope'],
            'missing scope' => ['receiver', null],
            'numeric scope' => ['receiver', 42],
            'blank scope' => ['receiver', ' '],
        ];
    }

    #[DataProvider('commandServices')]
    public function testCommandsResolveTheStandardServiceBinding(string $command, array $arguments, string $type): void
    {
        $resolved = false;
        $this->app->bind($type, static function () use (&$resolved): never {
            $resolved = true;
            throw new LogicException('Private initialization details.');
        });

        $result = $this->runCommand($command, $arguments);

        self::assertTrue($resolved);
        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringNotContainsString('Private initialization details.', $result['stderr']);
        self::assertSame([], $this->history);
    }

    /** @return array<string, array{string, array<string, string>, class-string}> */
    public static function commandServices(): array
    {
        return [
            'PRS' => ['prs:pseudonym', [
                'bsn' => '999990007', '--type' => 'oprf',
                '--recipient-organization' => 'receiver', '--recipient-scope' => 'domain',
            ], PrsService::class],
            'registration' => ['nvi:register', ['bsn' => '999990007'], DemoService::class],
            'listing' => ['nvi:registrations', [], NviService::class],
            'localization' => ['nvi:localize', ['bsn' => '999990007'], DemoService::class],
        ];
    }

    #[DataProvider('invalidInvocations')]
    public function testInvalidInputStopsBeforeServiceResolutionEvenWithoutConfiguration(
        string $command,
        array $arguments,
    ): void {
        $this->removeConnectionConfiguration();
        foreach ([PrsService::class, NviService::class, DemoService::class] as $type) {
            $this->app->bind(
                $type,
                static fn () => throw new LogicException('A remote service was resolved before validation.'),
            );
        }

        $result = $this->runCommand($command, $arguments);

        self::assertSame(2, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertSame([], $this->history);
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function invalidInvocations(): array
    {
        return [
            'register' => ['nvi:register', ['bsn' => 'invalid']],
            'localize' => ['nvi:localize', ['bsn' => 'invalid']],
            'PRS missing options' => ['prs:pseudonym', []],
            'PRS invalid BSN' => ['prs:pseudonym', [
                'bsn' => 'invalid', '--type' => 'oprf',
                '--recipient-organization' => 'receiver', '--recipient-scope' => 'requested-domain',
            ]],
        ];
    }

    public function testValidInputWithMissingConfigurationProducesASanitizedOperationalFailure(): void
    {
        $this->removeConnectionConfiguration();

        $result = $this->runCommand('nvi:register', ['bsn' => '999990007']);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertStringNotContainsString('999990007', $result['stderr']);
        self::assertStringNotContainsString('TypeError', $result['stderr']);
        self::assertSame([], $this->history);
    }

    public function testHelpDoesNotRequireConnectionConfiguration(): void
    {
        $this->removeConnectionConfiguration();

        $result = $this->runCli(['nvi:localize', '--help']);

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString('nvi:localize', $result['stdout']);
        self::assertSame([], $this->history);
    }

    #[DataProvider('sharedClients')]
    public function testSharedClientDefaultsPreserveTlsAndBoundEveryRequest(
        string $clientName,
        string $expectedUrl,
    ): void {
        $client = $this->app->make("gfmodules.{$clientName}_client");
        self::assertInstanceOf(Client::class, $client);
        self::assertSame($client, $this->app->make("gfmodules.{$clientName}_client"));
        $this->queueResponses("gfmodules.{$clientName}_client", new Response(200));
        $client->get('probe');

        self::assertCount(1, $this->history);
        self::assertSame($expectedUrl, (string) $this->history[0]['request']->getUri());
        $options = $this->history[0]['options'];
        self::assertSame(30, $options['timeout'] ?? null);
        self::assertSame(10, $options['connect_timeout'] ?? null);
        self::assertFalse($options['allow_redirects']);
        self::assertTrue($options['http_errors']);
        $service = str_starts_with($clientName, 'prs') ? 'prs' : 'nvi';
        foreach (['cert' => 'client_cert', 'ssl_key' => 'client_key', 'verify' => 'client_verify'] as $option => $key) {
            self::assertSame(config("gfmodules.{$service}.{$key}"), $options[$option]);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function sharedClients(): array
    {
        return [
            'PRS' => ['prs', 'https://prs.example.test/api/probe'],
            'PRS OAuth' => ['prs_oauth', 'https://prs-auth.example.test/oauth/probe'],
            'NVI' => ['nvi', 'https://nvi.example.test/api/probe'],
            'NVI OAuth' => ['nvi_oauth', 'https://nvi-auth.example.test/oauth/probe'],
        ];
    }

    #[DataProvider('responsePolicies')]
    public function testSharedServicesEnforceOperationSpecificStatuses(
        string $operation,
        int $status,
        bool $accepted,
    ): void {
        $service = str_starts_with($operation, 'nvi') ? 'nvi' : 'prs';
        $isOauth = str_ends_with($operation, 'oauth');
        $binding = $isOauth ? "gfmodules.{$service}_oauth_client" : "gfmodules.{$service}_client";
        $response = match ($operation) {
            'prs-oauth', 'nvi-oauth' => new Response(200, [], '{"access_token":"access-token"}'),
            'prs-oprf' => new Response(200, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)),
            'prs-direct' => new Response(201, ['Content-Type' => 'application/jwe'], self::JWE),
            default => $this->nviBundle([], 0),
        };
        if (!$isOauth) {
            $this->queueResponses(
                "gfmodules.{$service}_oauth_client",
                new Response(200, [], '{"access_token":"token"}'),
            );
        }
        $this->queueResponses($binding, $response->withStatus($status));

        if (!$accepted) {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionCode($status);
        }

        match ($operation) {
            'prs-oprf' => $this->app->make(PrsService::class)->evaluate(new PrsOprfRequest(
                'input',
                'receiver',
                'scope',
            )),
            'prs-direct' => $this->app->make(PrsService::class)->exchangePseudonym(new PrsExchangeRequest(
                'reversible',
                'receiver',
                'scope',
                personalId: 'NL:bsn:999990007',
            )),
            'nvi-web-read' => $this->app->make(NviService::class)->retrieveList('encoded-subject'),
            'nvi-read' => iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations()),
            'nvi-register' => $this->app->make(NviService::class)->createListReference('encoded-subject'),
            default => $this->app->make(OAuthTokenService::class)->getAccessToken(
                $this->app->make($binding),
                new OAuthTokenRequest('https://service.example.test/api', 'scope', 'client', 'organization'),
            ),
        };

        self::assertCount($isOauth ? 1 : 2, $this->history);
    }

    /** @return array<string, array{string, int, bool}> */
    public static function responsePolicies(): array
    {
        return [
            'PRS OAuth accepts 200' => ['prs-oauth', 200, true],
            'PRS OAuth rejects 201' => ['prs-oauth', 201, false],
            'PRS OAuth rejects 204' => ['prs-oauth', 204, false],
            'PRS OAuth rejects redirect' => ['prs-oauth', 302, false],
            'NVI OAuth accepts 200' => ['nvi-oauth', 200, true],
            'NVI OAuth rejects 201' => ['nvi-oauth', 201, false],
            'NVI OAuth rejects 204' => ['nvi-oauth', 204, false],
            'NVI OAuth rejects redirect' => ['nvi-oauth', 302, false],
            'OPRF accepts 200' => ['prs-oprf', 200, true],
            'OPRF rejects 201' => ['prs-oprf', 201, false],
            'OPRF rejects redirect' => ['prs-oprf', 302, false],
            'direct accepts 201' => ['prs-direct', 201, true],
            'direct rejects 200' => ['prs-direct', 200, false],
            'direct rejects redirect' => ['prs-direct', 302, false],
            'web read accepts 200' => ['nvi-web-read', 200, true],
            'web read rejects 201' => ['nvi-web-read', 201, false],
            'web read rejects 204' => ['nvi-web-read', 204, false],
            'web read rejects redirect' => ['nvi-web-read', 302, false],
            'generator read accepts 200' => ['nvi-read', 200, true],
            'generator read rejects 201' => ['nvi-read', 201, false],
            'generator read rejects 204' => ['nvi-read', 204, false],
            'generator read rejects redirect' => ['nvi-read', 302, false],
            'registration accepts 200' => ['nvi-register', 200, true],
            'registration accepts 201' => ['nvi-register', 201, true],
            'registration accepts legacy 409' => ['nvi-register', 409, true],
            'registration rejects 202' => ['nvi-register', 202, false],
            'registration rejects 204' => ['nvi-register', 204, false],
            'registration rejects redirect' => ['nvi-register', 302, false],
        ];
    }

    private function removeConnectionConfiguration(): void
    {
        foreach (['prs', 'nvi'] as $service) {
            foreach (['url', 'oauth_url', 'client_id', 'client_organization_external_id'] as $key) {
                config(["gfmodules.{$service}.{$key}" => null]);
            }
        }
        config(['gfmodules.prs.recipient_organization' => null, 'gfmodules.prs.recipient_scope' => null]);
    }
}
