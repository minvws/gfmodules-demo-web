<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Services\PrsService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GfmodulesTestCase;

class NviRegistrationsCommandTest extends GfmodulesTestCase
{
    public function testShowsEveryPageAndSourceInATable(): void
    {
        $client = $this->app->make('gfmodules.nvi_client');
        $originalConfig = $client->getConfig();
        $this->queueNvi(
            $this->nviBundle([$this->nviRegistration('registration-1', '90000201', 'ehr-a')], 2),
            $this->nviBundle([$this->nviRegistration('registration-2', '90000201', 'ehr-b')], 2),
        );

        $result = $this->runCommand('nvi:registrations');

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        $expectedValues = [
            'Registration ID', 'URA', 'Source', 'registration-1', 'registration-2', 'ehr-a', 'ehr-b', 'Total: 2',
        ];
        foreach ($expectedValues as $value) {
            self::assertStringContainsString($value, $result['stdout']);
        }
        self::assertCount(3, $this->history);
        parse_str((string) $this->history[0]['request']->getBody(), $token);
        self::assertSame('nvi:read', $token['scope']);
        self::assertSame($originalConfig, $client->getConfig());
        foreach ($this->history as $transaction) {
            self::assertSame(30, $transaction['options']['timeout']);
            self::assertSame(10, $transaction['options']['connect_timeout']);
            self::assertFalse($transaction['options']['allow_redirects']);
        }
        foreach (['cert', 'ssl_key', 'verify'] as $option) {
            self::assertSame($originalConfig[$option], $this->history[1]['options'][$option]);
        }
    }

    public function testEmptyResultsAreASuccessWithAnExplicitZeroCount(): void
    {
        $this->queueNvi($this->nviBundle([], 0));

        $result = $this->runCommand('nvi:registrations');

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString('No registrations found.', $result['stdout']);
        self::assertStringContainsString('Total: 0', $result['stdout']);
    }

    public function testListingDoesNotRequireOrResolvePrs(): void
    {
        config(['gfmodules.prs.recipient_organization' => null, 'gfmodules.prs.recipient_scope' => null]);
        $this->app->bind(PrsService::class, static fn () => throw new LogicException('PRS must not be resolved.'));
        $this->queueNvi($this->nviBundle([], 0));

        $result = $this->runCommand('nvi:registrations');

        self::assertSame(0, $result['exit']);
        self::assertCount(2, $this->history);
        self::assertSame('nvi.example.test', $this->history[1]['request']->getUri()->getHost());
    }

    public function testFailedLaterPageKeepsRowsAndMarksTheTableIncomplete(): void
    {
        $this->queueNvi(
            $this->nviBundle([$this->nviRegistration('registration-1', '90000201', 'ehr-a')], 2),
            new Response(403, [], 'private-response-body'),
        );

        $result = $this->runCommand('nvi:registrations');

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('registration-1', $result['stdout']);
        self::assertStringNotContainsString('Total:', $result['stdout']);
        self::assertStringContainsString('Incomplete results: 1 registrations shown.', $result['stderr']);
        self::assertStringContainsString('403', $result['stderr']);
        self::assertStringNotContainsString('private-response-body', $result['stderr']);
    }

    public function testTransportFailuresDoNotLeakCredentials(): void
    {
        $this->queueResponses('gfmodules.nvi_oauth_client', new Response(200, [], '{"access_token":"private-token"}'));
        $this->queueResponses('gfmodules.nvi_client', new ConnectException(
            'private-token secret-cert-path',
            new Request('GET', 'https://nvi.example.test/api/fhir/List'),
        ));

        $result = $this->runCommand('nvi:registrations');

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertStringNotContainsString('private-token', $result['stderr']);
        self::assertStringNotContainsString('secret-cert-path', $result['stderr']);
    }

    #[DataProvider('unexpectedStatuses')]
    public function testUnexpectedStatusesCannotProduceATable(int $status): void
    {
        $this->queueNvi(new Response($status, ['Location' => 'https://untrusted.example.test/receive'], '{}'));

        $result = $this->runCommand('nvi:registrations');

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString((string) $status, $result['stderr']);
        self::assertCount(2, $this->history);
    }

    /** @return array<string, array{int}> */
    public static function unexpectedStatuses(): array
    {
        return ['created instead of OK' => [201], 'redirect' => [302], 'temporary redirect' => [307]];
    }

    public function testMalformedResponseIsNotPresentedAsNoRegistrations(): void
    {
        $this->queueNvi(new Response(200, [], '{"resourceType":"OperationOutcome"}'));

        $result = $this->runCommand('nvi:registrations');

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
    }

    public function testRemoteValuesAreInertInDecoratedTerminalOutput(): void
    {
        $this->queueNvi($this->nviBundle([
            $this->nviRegistration('registration-1', '90000201', "<error>ehr-a</error>\x1b]52;c;payload\x07\r\nnext"),
        ], 1));

        $result = $this->runCommand('nvi:registrations', [], true);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('<error>ehr-a</error>', $result['stdout']);
        self::assertStringNotContainsString("\x1b]52", $result['stdout']);
        self::assertStringNotContainsString("\x07", $result['stdout']);
        self::assertStringNotContainsString("\r", $result['stdout']);
        self::assertStringContainsString('Total: 1', $result['stdout']);
    }

    #[DataProvider('unicodeRowPositions')]
    public function testOversizedUnicodeMatchesDoNotFailTheRegistrationStream(bool $afterFirstRow): void
    {
        $rows = $afterFirstRow ? [$this->nviRegistration('registration-1', '90000201', 'ehr-a')] : [];
        $rows[] = $this->nviRegistration('emoji-registration', '00000042', str_repeat('😀', 13));
        $this->queueNvi($this->nviBundle($rows, count($rows)));

        $result = $this->runCommand('nvi:registrations');

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString('emoji-registration', $result['stdout']);
        self::assertSame(13, substr_count($result['stdout'], '😀'));
        self::assertStringContainsString('Total: ' . count($rows), $result['stdout']);
    }

    /** @return array<string, array{bool}> */
    public static function unicodeRowPositions(): array
    {
        return ['first registration' => [false], 'later registration' => [true]];
    }

    private function queueNvi(Response ...$responses): void
    {
        $this->queueResponses('gfmodules.nvi_oauth_client', new Response(200, [], '{"access_token":"nvi-token"}'));
        $this->queueResponses('gfmodules.nvi_client', ...$responses);
    }
}
