<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\Prs\PrsExchangeRequest;
use App\Data\Prs\PrsOprfRequest;
use App\Data\Prs\PrsRecipient;
use App\Services\PrsService;
use Error;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Noxlogic\Oprf\BlindResult;
use Noxlogic\Oprf\OprfClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GfmodulesTestCase;
use Throwable;
use TypeError;
use UnexpectedValueException;

class PrsExchangeServiceTest extends GfmodulesTestCase
{
    #[DataProvider('exchanges')]
    public function testDirectExchangesUseTheirOwnScopeAndTextResponse(string $type, string $inputKey): void
    {
        $this->queuePrs(new Response(201, ['Content-Type' => 'application/jwe'], self::JWE));
        $identifier = [$inputKey => $inputKey === 'personalId' ? 'NL:bsn:999990007' : 'pseudonym:reversible:value'];

        $service = $this->app->make(PrsService::class);
        $input = new PrsExchangeRequest($type, 'oin:00000099000000001000', 'requested-domain', ...$identifier);

        self::assertSame(self::JWE, $service->exchangePseudonym($input)->jwe);
        self::assertCount(2, $this->history);
        parse_str((string) $this->history[0]['request']->getBody(), $token);
        self::assertSame('prs:pseudonym', $token['scope']);
        self::assertSame('caller-organization', $token['organization_external_id']);
        $request = $this->history[1]['request'];
        self::assertSame("/api/exchange/{$type}-pseudonym", $request->getUri()->getPath());
        self::assertSame('application/jwe', $request->getHeaderLine('Accept'));
        self::assertSame('Bearer prs-token', $request->getHeaderLine('Authorization'));
        self::assertSame([
            'recipientOrganization' => 'oin:00000099000000001000',
            'recipientScope' => 'requested-domain',
        ] + $identifier, json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{string, string}> */
    public static function exchanges(): array
    {
        return [
            'reversible BSN' => ['reversible', 'personalId'],
            'irreversible BSN' => ['irreversible', 'personalId'],
            'reversible input' => ['reversible', 'reversiblePseudonym'],
            'irreversible input' => ['irreversible', 'reversiblePseudonym'],
        ];
    }

    #[DataProvider('invalidExchanges')]
    public function testInvalidExchangesStopBeforeOAuth(string $type, array $identifier, string $exception): void
    {
        $this->expectException($exception);
        try {
            $request = new PrsExchangeRequest($type, 'receiver', 'scope', ...$identifier);
            $this->app->make(PrsService::class)->exchangePseudonym($request);
        } finally {
            self::assertSame([], $this->history);
        }
    }

    /** @return array<string, array{string, array<string, mixed>, class-string<Throwable>}> */
    public static function invalidExchanges(): array
    {
        return [
            'OPRF is not a direct exchange' => [
                'oprf', ['personalId' => 'NL:bsn:999990007'], InvalidArgumentException::class,
            ],
            'missing identifier' => ['reversible', [], InvalidArgumentException::class],
            'ambiguous identifier' => [
                'reversible',
                ['personalId' => 'NL:bsn:999990007', 'reversiblePseudonym' => 'value'],
                InvalidArgumentException::class,
            ],
            'empty identifier' => ['reversible', ['personalId' => ''], InvalidArgumentException::class],
            'unknown identifier' => ['reversible', ['bsn' => '999990007'], Error::class],
            'non-string identifier' => ['reversible', ['personalId' => 999990007], TypeError::class],
        ];
    }

    #[DataProvider('invalidResponses')]
    public function testUnexpectedDirectResponsesAreRejected(int $status, string $contentType, string $body): void
    {
        $this->queuePrs(new Response($status, ['Content-Type' => $contentType], $body));
        $this->expectException(UnexpectedValueException::class);
        $this->app->make(PrsService::class)->exchangePseudonym(new PrsExchangeRequest(
            'reversible',
            'receiver',
            'scope',
            personalId: 'NL:bsn:999990007',
        ));
    }

    /** @return array<string, array{int, string, string}> */
    public static function invalidResponses(): array
    {
        return [
            'wrong status' => [200, 'application/jwe', self::JWE],
            'redirect' => [302, 'application/jwe', self::JWE],
            'JSON is not a compact response' => [201, 'application/json', '{"jwe":"value"}'],
            'empty JWE' => [201, 'application/jwe', ''],
        ];
    }

    public function testExplicitContextOverridesConfigWithoutChangingTheLegacyOprfProfile(): void
    {
        config(['gfmodules.prs.recipient_organization' => null, 'gfmodules.prs.recipient_scope' => null]);
        $expected = hash_hkdf(
            'sha256',
            '{"landCode":"NL","type":"BSN","value":"999990007"}',
            32,
            'oin:00000099000000001000|requested-domain|v1',
            '',
        );
        $oprf = $this->createMock(OprfClient::class);
        $oprf->expects(self::once())->method('blind')->with($expected)
            ->willReturn(new BlindResult(str_repeat("\x01", 32), str_repeat("\x02", 32)));
        $this->app->instance(OprfClient::class, $oprf);
        $service = $this->app->make(PrsService::class);

        $input = $service->createInput('999990007', new PrsRecipient('oin:00000099000000001000', 'requested-domain'));

        self::assertSame(
            sodium_bin2base64(str_repeat("\x01", 32), SODIUM_BASE64_VARIANT_URLSAFE),
            $input->blindFactor,
        );
        self::assertSame(
            sodium_bin2base64(str_repeat("\x02", 32), SODIUM_BASE64_VARIANT_URLSAFE),
            $input->blindedInput,
        );
    }

    public function testOneInjectedServiceKeepsConsecutiveRecipientContextsIndependent(): void
    {
        config(['gfmodules.prs.recipient_organization' => null, 'gfmodules.prs.recipient_scope' => null]);
        $seenInputs = [];
        $oprf = $this->createStub(OprfClient::class);
        $oprf->method('blind')->willReturnCallback(static function (string $input) use (&$seenInputs): BlindResult {
            $seenInputs[] = $input;

            return new BlindResult(str_repeat("\x01", 32), str_repeat("\x02", 32));
        });
        $this->app->instance(OprfClient::class, $oprf);
        $service = $this->app->make(PrsService::class);
        $this->queueResponses(
            'gfmodules.prs_oauth_client',
            new Response(200, [], '{"access_token":"token-a"}'),
            new Response(200, [], '{"access_token":"token-b"}'),
        );
        $this->queueResponses(
            'gfmodules.prs_client',
            new Response(200, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)),
        );

        foreach ([['receiver-a', 'scope-a'], ['receiver-b', 'scope-b']] as [$organization, $scope]) {
            $input = $service->createInput('999990007', new PrsRecipient($organization, $scope));
            $service->evaluate(new PrsOprfRequest($input->blindedInput, $organization, $scope));
        }

        self::assertSame([
            hash_hkdf('sha256', '{"landCode":"NL","type":"BSN","value":"999990007"}', 32, 'receiver-a|scope-a|v1', ''),
            hash_hkdf('sha256', '{"landCode":"NL","type":"BSN","value":"999990007"}', 32, 'receiver-b|scope-b|v1', ''),
        ], $seenInputs);
        $recipients = [1 => ['receiver-a', 'scope-a'], 3 => ['receiver-b', 'scope-b']];
        foreach ($recipients as $index => [$organization, $scope]) {
            $payload = json_decode(
                (string) $this->history[$index]['request']->getBody(),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
            self::assertSame($organization, $payload['recipientOrganization']);
            self::assertSame($scope, $payload['recipientScope']);
        }
        self::assertNull(config('gfmodules.prs.recipient_organization'));
        self::assertNull(config('gfmodules.prs.recipient_scope'));
    }
}
