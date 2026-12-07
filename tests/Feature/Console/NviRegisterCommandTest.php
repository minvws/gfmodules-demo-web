<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GfmodulesTestCase;

class NviRegisterCommandTest extends GfmodulesTestCase
{
    #[DataProvider('registrationStatuses')]
    public function testRegistrationUsesTheExistingFhirFlow(int $status): void
    {
        $this->queuePrs(new Response(200, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)));
        $this->queueResponses('gfmodules.nvi_oauth_client', new Response(200, [], '{"access_token":"nvi-token"}'));
        $this->queueResponses('gfmodules.nvi_client', new Response($status));

        $result = $this->runCommand('nvi:register', ['bsn' => '999990007']);

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        self::assertSame(['registered' => true], json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR));
        self::assertCount(4, $this->history);
        $request = $this->history[3]['request'];
        self::assertSame('/api/fhir/List', $request->getUri()->getPath());
        $payload = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $subject = json_decode(
            sodium_base642bin($payload['subject']['identifier']['value'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame(self::JWE, $subject['evaluated_output']);
        self::assertSame(32, strlen(sodium_base642bin($subject['blind_factor'], SODIUM_BASE64_VARIANT_URLSAFE)));
        self::assertStringNotContainsString('999990007', (string) $request->getBody());
    }

    /** @return array<string, array{int}> */
    public static function registrationStatuses(): array
    {
        return ['created' => [201], 'already present' => [409]];
    }

    #[DataProvider('invalidBsns')]
    public function testInvalidBsnsStopBeforeRequests(string $bsn): void
    {
        $result = $this->runCommand('nvi:register', ['bsn' => $bsn]);

        self::assertSame(2, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertSame([], $this->history);
    }

    /** @return array<string, array{string}> */
    public static function invalidBsns(): array
    {
        return [
            'short' => ['99999000'], 'letters' => ['abcdefghi'],
            'zero' => ['000000000'], 'checksum' => ['999990008'],
        ];
    }

    public function testTimeoutReportsAnUnknownOutcomeWithoutLeakingTheRequest(): void
    {
        $this->queuePrs(new Response(200, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)));
        $this->queueResponses('gfmodules.nvi_oauth_client', new Response(200, [], '{"access_token":"nvi-token"}'));
        $this->queueResponses('gfmodules.nvi_client', new ConnectException(
            'private-token 999990007',
            new Request('POST', 'https://nvi.example.test/api/fhir/List'),
        ));

        $result = $this->runCommand('nvi:register', ['bsn' => '999990007']);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('unknown', $result['stderr']);
        self::assertStringNotContainsString('private-token', $result['stderr']);
        self::assertStringNotContainsString('999990007', $result['stderr']);
    }

    #[DataProvider('unexpectedRegistrationStatuses')]
    public function testUnexpectedRegistrationResponsesCannotReportSuccess(int $status): void
    {
        $this->queuePrs(new Response(200, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)));
        $this->queueResponses('gfmodules.nvi_oauth_client', new Response(200, [], '{"access_token":"nvi-token"}'));
        $this->queueResponses('gfmodules.nvi_client', new Response(
            $status,
            ['Location' => 'https://untrusted.example.test/receive'],
        ));

        $result = $this->runCommand('nvi:register', ['bsn' => '999990007']);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString((string) $status, $result['stderr']);
        self::assertStringContainsString('unknown', $result['stderr']);
        self::assertCount(4, $this->history);
    }

    /** @return array<string, array{int}> */
    public static function unexpectedRegistrationStatuses(): array
    {
        return ['redirect' => [302], 'temporary redirect' => [307], 'unexpected empty response' => [204]];
    }

    public function testMissingBsnIsAValidationFailure(): void
    {
        $result = $this->runCommand('nvi:register');

        self::assertSame(2, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertSame([], $this->history);
    }
}
