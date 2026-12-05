<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GfmodulesTestCase;

class NviLocalizeCommandTest extends GfmodulesTestCase
{
    public function testLocalizesAcrossOrganizationsUsingTheExistingOprfFlow(): void
    {
        $this->queueLocalization(
            $this->nviBundle([$this->nviRegistration('registration-1', '90000201', 'ehr-a')], 2),
            $this->nviBundle([$this->nviRegistration('registration-2', '00000042', 'ehr-b')], 2),
        );

        $result = $this->runCommand('nvi:localize', ['bsn' => '999990007']);

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        $expectedValues = [
            'Registration ID', 'URA', 'Source', 'registration-1', 'registration-2',
            '90000201', '00000042', 'ehr-a', 'ehr-b', 'Total: 2',
        ];
        foreach ($expectedValues as $value) {
            self::assertStringContainsString($value, $result['stdout']);
        }
        self::assertStringNotContainsString(self::JWE, $result['stdout']);
        self::assertStringNotContainsString('999990007', $result['stdout']);
        self::assertCount(5, $this->history);
        parse_str((string) $this->history[0]['request']->getBody(), $prsToken);
        self::assertSame('prs:oprf-pseudonym', $prsToken['scope']);
        $prsPayload = json_decode((string) $this->history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ura:90000201', $prsPayload['recipientOrganization']);
        self::assertSame('configured-domain', $prsPayload['recipientScope']);
        parse_str((string) $this->history[2]['request']->getBody(), $nviToken);
        self::assertSame('nvi:localize', $nviToken['scope']);
        parse_str($this->history[3]['request']->getUri()->getQuery(), $firstQuery);
        parse_str($this->history[4]['request']->getUri()->getQuery(), $secondQuery);
        self::assertSame($firstQuery['subject:identifier'], $secondQuery['subject:identifier']);
        self::assertSame('0', $firstQuery['_offset']);
        self::assertSame('1', $secondQuery['_offset']);
        self::assertArrayNotHasKey('source:identifier', $firstQuery);
        [$system, $identifier] = explode('|', $firstQuery['subject:identifier'], 2);
        self::assertSame('http://minvws.github.io/generiekefuncties-docs/NamingSystem/nvi-identifier', $system);
        $subject = json_decode(
            sodium_base642bin($identifier, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame(self::JWE, $subject['evaluated_output']);
        self::assertSame(32, strlen(sodium_base642bin($subject['blind_factor'], SODIUM_BASE64_VARIANT_URLSAFE)));
        foreach ($this->history as $transaction) {
            self::assertStringNotContainsString('999990007', (string) $transaction['request']->getBody());
            self::assertStringNotContainsString('999990007', (string) $transaction['request']->getUri());
            self::assertSame(30, $transaction['options']['timeout']);
            self::assertSame(10, $transaction['options']['connect_timeout']);
            self::assertFalse($transaction['options']['allow_redirects']);
        }
    }

    public function testNoMatchesAreASuccessfulZeroResult(): void
    {
        $this->queueLocalization($this->nviBundle([], 0));

        $result = $this->runCommand('nvi:localize', ['bsn' => '999990007']);

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString('No registrations found.', $result['stdout']);
        self::assertStringContainsString('Total: 0', $result['stdout']);
    }

    #[DataProvider('invalidBsns')]
    public function testInvalidBsnsStopBeforeRequests(?string $bsn): void
    {
        $result = $this->runCommand('nvi:localize', $bsn === null ? [] : ['bsn' => $bsn]);

        self::assertSame(2, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertSame([], $this->history);
    }

    /** @return array<string, array{?string}> */
    public static function invalidBsns(): array
    {
        return [
            'missing' => [null], 'empty' => [''], 'short' => ['99999000'],
            'letters' => ['abcdefghi'], 'zero' => ['000000000'], 'checksum' => ['999990008'],
            'non-ASCII digits' => ['９９９９９０００７'],
        ];
    }

    #[DataProvider('invalidPrsResults')]
    public function testMalformedPrsResultStopsBeforeNvi(array $body): void
    {
        $this->queuePrs(new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR)));

        $result = $this->runCommand('nvi:localize', ['bsn' => '999990007']);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertCount(2, $this->history);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidPrsResults(): array
    {
        return [
            'missing JWE' => [[]], 'null JWE' => [['jwe' => null]],
            'numeric JWE' => [['jwe' => 42]], 'blank JWE' => [['jwe' => ' ']],
        ];
    }

    public function testPrsTransportErrorsAreSanitized(): void
    {
        $this->queueResponses('gfmodules.prs_oauth_client', new ConnectException(
            'private-token 999990007',
            new Request('POST', 'https://prs-auth.example.test/oauth/token'),
        ));

        $result = $this->runCommand('nvi:localize', ['bsn' => '999990007']);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertStringNotContainsString('private-token', $result['stderr']);
        self::assertStringNotContainsString('999990007', $result['stderr']);
        self::assertCount(1, $this->history);
    }

    public function testUnexpectedOprfStatusStopsBeforeNvi(): void
    {
        $this->queuePrs(new Response(201, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)));

        $result = $this->runCommand('nvi:localize', ['bsn' => '999990007']);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('201', $result['stderr']);
        self::assertCount(2, $this->history);
    }

    public function testLaterNviFailureKeepsRowsAndMarksLocalizationIncomplete(): void
    {
        $this->queueLocalization(
            $this->nviBundle([$this->nviRegistration('registration-1', '90000201', 'ehr-a')], 2),
            new Response(403, [], 'private-response-body'),
        );

        $result = $this->runCommand('nvi:localize', ['bsn' => '999990007']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('registration-1', $result['stdout']);
        self::assertStringNotContainsString('Total:', $result['stdout']);
        self::assertStringContainsString('Incomplete results: 1 registrations shown.', $result['stderr']);
        self::assertStringContainsString('403', $result['stderr']);
        self::assertStringNotContainsString('private-response-body', $result['stderr']);
        self::assertStringNotContainsString(self::JWE, $result['stderr']);
    }

    private function queueLocalization(Response ...$responses): void
    {
        $this->queuePrs(new Response(200, [], json_encode(['jwe' => self::JWE], JSON_THROW_ON_ERROR)));
        $this->queueResponses('gfmodules.nvi_oauth_client', new Response(200, [], '{"access_token":"nvi-token"}'));
        $this->queueResponses('gfmodules.nvi_client', ...$responses);
    }
}
