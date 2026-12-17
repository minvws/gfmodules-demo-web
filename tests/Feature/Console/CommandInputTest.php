<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GfmodulesTestCase;
use Symfony\Component\Console\Output\StreamOutput;

class CommandInputTest extends GfmodulesTestCase
{
    /** @param list<string> $arguments */
    #[DataProvider('invalidInvocations')]
    public function testParserErrorsAreSanitizedValidationFailures(array $arguments): void
    {
        $result = $this->runCli($arguments);

        self::assertSame(2, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertNotSame('', $result['stderr']);
        self::assertStringNotContainsString('999990007', $result['stderr']);
        self::assertStringNotContainsString('secret-value', $result['stderr']);
        self::assertSame([], $this->history);
    }

    /** @return array<string, array{list<string>}> */
    public static function invalidInvocations(): array
    {
        return [
            'overview with an accidental BSN' => [['nvi:registrations', '999990007']],
            'localization with an unknown option' => [['nvi:localize', '999990007', '--soruce=secret-value']],
            'registration with an extra BSN' => [['nvi:register', '999990007', '999990007']],
            'PRS with an unknown option' => [['prs:pseudonym', '999990007', '--soruce=secret-value']],
            'PRS with an extra BSN' => [['prs:pseudonym', '999990007', '999990007']],
            'flag with a forbidden value' => [['nvi:registrations', '--no-interaction=secret-value']],
        ];
    }

    public function testValidCliInvocationStillReadsRegistrations(): void
    {
        $this->queueResponses('gfmodules.nvi_oauth_client', new Response(200, [], '{"access_token":"nvi-token"}'));
        $this->queueResponses('gfmodules.nvi_client', $this->nviBundle([], 0));

        $result = $this->runCli(['nvi:registrations']);

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString('Total: 0', $result['stdout']);
        self::assertCount(2, $this->history);
    }

    public function testOperationalCliFailuresKeepTheirFailureExitCode(): void
    {
        $this->queueResponses('gfmodules.nvi_oauth_client', new Response(403, [], 'private-response-body'));

        $result = $this->runCli(['nvi:registrations']);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('403', $result['stderr']);
        self::assertStringNotContainsString('private-response-body', $result['stderr']);
    }

    public function testRequestFailuresWithoutAResponseKeepTheirOperationContext(): void
    {
        $this->queueResponses('gfmodules.nvi_oauth_client', new RequestException(
            'private-token 999990007',
            new Request('POST', 'https://auth.example.test/private-token'),
        ));

        $result = $this->runCli(['nvi:registrations']);

        self::assertSame(1, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('NVI registrations lookup failed.', $result['stderr']);
        self::assertStringNotContainsString('HTTP', $result['stderr']);
        self::assertStringNotContainsString('private-token', $result['stderr']);
        self::assertStringNotContainsString('999990007', $result['stderr']);
    }

    public function testCliHelpRemainsAvailableWithoutNetworkRequests(): void
    {
        $result = $this->runCli(['nvi:localize', '--help']);

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString('nvi:localize', $result['stdout']);
        self::assertSame([], $this->history);
    }

    #[DataProvider('streamedReads')]
    public function testFirstPageIsVisibleBeforeTheSecondPageRequest(string $command, array $arguments): void
    {
        $this->queuePrs(new Response(200, [], '{"jwe":"encrypted-output"}'));
        $this->queueResponses('gfmodules.nvi_oauth_client', new Response(200, [], '{"access_token":"nvi-token"}'));
        $stream = fopen('php://temp', 'w+');
        $secondPage = $this->nviBundle([$this->nviRegistration('registration-2', '90000201', 'ehr-b')], 2);
        $handler = new MockHandler([
            $this->nviBundle([$this->nviRegistration('registration-1', '90000201', 'ehr-a')], 2),
            static function () use ($stream, $secondPage): Response {
                rewind($stream);
                $output = stream_get_contents($stream);
                self::assertStringContainsString('registration-1', $output);
                self::assertStringNotContainsString('Total:', $output);

                return $secondPage;
            },
        ]);
        $this->app->make('gfmodules.nvi_client')->getConfig('handler')->setHandler($handler);

        try {
            self::assertSame(0, Artisan::call($command, $arguments, new StreamOutput($stream)));
            rewind($stream);
            self::assertStringContainsString('Total: 2', stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function streamedReads(): array
    {
        return [
            'own registrations' => ['nvi:registrations', []],
            'BSN localization' => ['nvi:localize', ['bsn' => '999990007']],
        ];
    }
}
