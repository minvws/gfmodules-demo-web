<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Data\Prs\PrsOprfRequest;
use App\Services\PrsService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GfmodulesTestCase;
use UnexpectedValueException;

class PrsPseudonymCommandTest extends GfmodulesTestCase
{
    /** @return array<string, string> */
    private function validOptions(string $type = 'oprf'): array
    {
        return [
            'bsn' => '999990007',
            '--type' => $type,
            '--recipient-organization' => 'oin:00000099000000001000',
            '--recipient-scope' => 'requested-domain',
        ];
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidInputStopsBeforeAnyNetworkRequest(array $changes, ?string $missing): void
    {
        $options = array_replace($this->validOptions(), $changes);
        if ($missing !== null) {
            unset($options[$missing]);
        }

        $result = $this->runCommand('prs:pseudonym', $options);

        self::assertSame(2, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertSame([], $this->history);
    }

    /** @return array<string, array{array<string, mixed>, ?string}> */
    public static function invalidInputs(): array
    {
        return [
            'no type' => [[], '--type'],
            'no organization' => [[], '--recipient-organization'],
            'no scope' => [[], '--recipient-scope'],
            'no identifier' => [[], 'bsn'],
            'unknown type' => [['--type' => 'automatic'], null],
            'blank organization' => [['--recipient-organization' => ' '], null],
            'blank scope' => [['--recipient-scope' => ' '], null],
            'scope separator' => [['--recipient-scope' => 'one|two'], null],
            'long scope' => [['--recipient-scope' => str_repeat('a', 101)], null],
            'OPRF short scope' => [['--recipient-scope' => 'a'], null],
            'short BSN' => [['bsn' => '99999000'], null],
            'non digits' => [['bsn' => 'abcdefghi'], null],
            'Unicode digits' => [['bsn' => '９９９９９０００７'], null],
            'zero BSN' => [['bsn' => '000000000'], null],
            'invalid eleven test' => [['bsn' => '999990008'], null],
            'integer BSN' => [['bsn' => 999990007], null],
            'array BSN' => [['bsn' => ['999990007']], null],
            'boolean BSN' => [['bsn' => true], null],
            'both identifiers' => [['--reversible-pseudonym' => 'pseudonym:reversible:value'], null],
            'OPRF from pseudonym' => [['--reversible-pseudonym' => 'pseudonym:reversible:value'], 'bsn'],
            'empty pseudonym' => [['--type' => 'reversible', '--reversible-pseudonym' => ' '], 'bsn'],
            'JWE instead of decrypted pseudonym' => [
                ['--type' => 'reversible', '--reversible-pseudonym' => self::JWE], 'bsn',
            ],
        ];
    }

    public function testOprfUsesExplicitContextEvenWithoutRecipientConfig(): void
    {
        config(['gfmodules.prs.recipient_organization' => null, 'gfmodules.prs.recipient_scope' => null]);
        $this->queuePrs(new Response(200, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)));

        $result = $this->runCommand('prs:pseudonym', $this->validOptions());

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        $output = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(self::JWE, $output['jwe']);
        self::assertSame(32, strlen(sodium_base642bin($output['blind_factor'], SODIUM_BASE64_VARIANT_URLSAFE)));
        self::assertArrayNotHasKey('bsn', $output);
        $request = $this->history[1]['request'];
        $payload = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('oin:00000099000000001000', $payload['recipientOrganization']);
        self::assertSame('requested-domain', $payload['recipientScope']);
        self::assertArrayNotHasKey('personalId', $payload);
        self::assertSame(32, strlen(sodium_base642bin($payload['encryptedPersonalId'], SODIUM_BASE64_VARIANT_URLSAFE)));
        self::assertSame(30, $this->history[1]['options']['timeout']);
        self::assertFalse($this->history[1]['options']['allow_redirects']);
    }

    #[DataProvider('directInputs')]
    public function testDirectModesReturnOnlyTheJwe(string $type, bool $fromPseudonym): void
    {
        $this->queuePrs(new Response(201, ['Content-Type' => 'application/jwe'], self::JWE));
        $options = $this->validOptions($type);
        if ($fromPseudonym) {
            unset($options['bsn']);
            $options['--reversible-pseudonym'] = 'pseudonym:reversible:value';
        }

        $result = $this->runCommand('prs:pseudonym', $options);

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        self::assertSame(['jwe' => self::JWE], json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR));
        $payload = json_decode((string) $this->history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            $fromPseudonym ? 'pseudonym:reversible:value' : 'NL:bsn:999990007',
            $payload[$fromPseudonym ? 'reversiblePseudonym' : 'personalId'],
        );
    }

    /** @return array<string, array{string, bool}> */
    public static function directInputs(): array
    {
        return [
            'reversible BSN' => ['reversible', false],
            'irreversible BSN' => ['irreversible', false],
            'reversible pseudonym' => ['reversible', true],
            'irreversible pseudonym' => ['irreversible', true],
        ];
    }

    #[DataProvider('badJwes')]
    public function testMalformedPrsOutputDoesNotAppearOnStdout(string $body): void
    {
        $this->queuePrs(new Response(200, [], $body));
        $result = $this->runCommand('prs:pseudonym', $this->validOptions());

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertStringNotContainsString($body, $result['stderr']);
    }

    /** @return array<string, array{string}> */
    public static function badJwes(): array
    {
        return [
            'malformed JSON' => ['{private-response'],
            'missing JWE' => ['{}'],
            'empty JWE' => ['{"jwe":""}'],
            'invalid compact JWE' => ['{"jwe":"private-response"}'],
            'invalid header' => ['{"jwe":"bm90LWpzb24.a2V5.aXY.Y2lwaGVydGV4dA.dGFn"}'],
        ];
    }

    public function testHttpErrorsDoNotLeakBodiesOrCredentials(): void
    {
        $this->queuePrs(new Response(403, [], 'private-token 999990007'));
        $result = $this->runCommand('prs:pseudonym', $this->validOptions());

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('403', $result['stderr']);
        self::assertStringNotContainsString('private-token', $result['stderr']);
        self::assertStringNotContainsString('999990007', $result['stderr']);
    }

    public function testTransportErrorsAreSanitized(): void
    {
        $this->queueResponses('gfmodules.prs_oauth_client', new ConnectException(
            'private-token 999990007',
            new Request('POST', 'https://auth.example.test/private-token'),
        ));

        $result = $this->runCommand('prs:pseudonym', $this->validOptions());

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringNotContainsString('private-token', $result['stderr']);
        self::assertStringNotContainsString('999990007', $result['stderr']);
        self::assertNotSame('', $result['stderr']);
    }

    #[DataProvider('unexpectedOprfStatuses')]
    public function testUnexpectedOprfStatusesCannotProduceSuccessfulOutput(int $status): void
    {
        $this->queuePrs(new Response(
            $status,
            ['Location' => 'https://untrusted.example.test/receive'],
            json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR),
        ));

        $result = $this->runCommand('prs:pseudonym', $this->validOptions());

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString((string) $status, $result['stderr']);
        self::assertCount(2, $this->history);
    }

    /** @return array<string, array{int}> */
    public static function unexpectedOprfStatuses(): array
    {
        return ['created instead of OK' => [201], 'accepted instead of OK' => [202], 'redirect' => [302]];
    }

    public function testCommandAndWebServiceBothRejectUnexpectedOprfStatuses(): void
    {
        $body = json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR);
        $this->queuePrs(new Response(201, [], $body));
        $result = $this->runCommand('prs:pseudonym', $this->validOptions());
        self::assertSame(1, $result['exit']);

        $this->queuePrs(new Response(201, [], $body));
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionCode(201);
        $this->app->make(PrsService::class)->evaluate(new PrsOprfRequest(
            'blinded-input',
            'receiver',
            'scope',
        ));
    }
}
