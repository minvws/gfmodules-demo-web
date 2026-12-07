<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use LogicException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\TestCase;
use Throwable;

abstract class GfmodulesTestCase extends TestCase
{
    protected const JWE = 'eyJhbGciOiJSU0EtT0FFUCIsImVuYyI6IkEyNTZHQ00ifQ.a2V5.aXY.Y2lwaGVydGV4dA.dGFn';

    /** @var list<array{request: \Psr\Http\Message\RequestInterface, response: mixed, error: mixed, options: array<string, mixed>}> */
    protected array $history = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'gfmodules.prs.url' => 'https://prs.example.test/api/',
            'gfmodules.prs.oauth_url' => 'https://prs-auth.example.test/oauth/',
            'gfmodules.prs.client_id' => 'prs-client',
            'gfmodules.prs.client_organization_external_id' => 'caller-organization',
            'gfmodules.prs.recipient_organization' => 'ura:90000201',
            'gfmodules.prs.recipient_scope' => 'configured-domain',
            'gfmodules.nvi.url' => 'https://nvi.example.test/api/',
            'gfmodules.nvi.oauth_url' => 'https://nvi-auth.example.test/oauth/',
            'gfmodules.nvi.client_id' => 'nvi-client',
            'gfmodules.nvi.client_organization_external_id' => 'caller-organization',
            'gfmodules.nvi.subject_identifier_system' =>
                'http://minvws.github.io/generiekefuncties-docs/NamingSystem/nvi-identifier',
            'gfmodules.nvi.custodian_extension_url' =>
                'http://minvws.github.io/generiekefuncties-docs/StructureDefinition/nl-gf-localization-custodian',
            'gfmodules.nvi.custodian_identifier_system' => 'http://fhir.nl/fhir/NamingSystem/ura',
            'gfmodules.nvi.custodian_identifier_value' => '90000201',
            'gfmodules.nvi.source_identifier_system' => 'urn:ietf:rfc:3986',
            'gfmodules.nvi.source_identifier_value' => 'EHR-SYS-2024-001',
            'gfmodules.nvi.list_code' => 'LaboratoryTestResult',
            'gfmodules.nvi.list_code_system' =>
                'http://minvws.github.io/generiekefuncties-docs/CodeSystem/nl-gf-data-categories-cs',
            'gfmodules.nvi.list_code_display' => 'Laboratorium Uitslagen',
        ]);

        foreach (['prs', 'prs_oauth', 'nvi', 'nvi_oauth'] as $name) {
            $client = $this->app->make("gfmodules.{$name}_client");
            $client->getConfig('handler')->setHandler(new MockHandler());
            $client->getConfig('handler')->push(Middleware::history($this->history));
        }

        $this->app->instance(Client::class, new Client(['handler' => new MockHandler()]));
    }

    protected function queueResponses(string $binding, Response|Throwable ...$responses): void
    {
        $this->app->make($binding)->getConfig('handler')->setHandler(new MockHandler($responses));
    }

    protected function queuePrs(Response $response): void
    {
        $this->queueResponses('gfmodules.prs_oauth_client', new Response(200, [], '{"access_token":"prs-token"}'));
        $this->queueResponses('gfmodules.prs_client', $response);
    }

    /** @return array<string, mixed> */
    protected function nviRegistration(string $id, string $ura, string $source): array
    {
        return [
            'resourceType' => 'List',
            'id' => $id,
            'extension' => [[
                'url' => 'http://minvws.github.io/generiekefuncties-docs/StructureDefinition/'
                    . 'nl-gf-localization-custodian',
                'valueReference' => [
                    'identifier' => ['system' => 'http://fhir.nl/fhir/NamingSystem/ura', 'value' => $ura],
                ],
            ]],
            'source' => [
                'identifier' => ['system' => 'urn:ietf:rfc:3986', 'value' => $source],
                'type' => 'Device',
            ],
            'status' => 'current',
            'mode' => 'working',
            'emptyReason' => ['coding' => [[
                'system' => 'http://terminology.hl7.org/CodeSystem/list-empty-reason',
                'code' => 'withheld',
            ]]],
        ];
    }

    /** @param list<array<string, mixed>> $resources */
    protected function nviBundle(array $resources, int $total): Response
    {
        return new Response(200, ['Content-Type' => 'application/fhir+json'], json_encode([
            'resourceType' => 'Bundle',
            'type' => 'searchset',
            'total' => $total,
            'link' => [['relation' => 'self', 'url' => 'https://nvi.example.test/api/fhir/List']],
            'entry' => array_map(static fn (array $resource): array => ['resource' => $resource], $resources),
        ], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $arguments
     *  @return array{exit: int, stdout: string, stderr: string}
     */
    protected function runCommand(string $command, array $arguments = [], bool $decorated = false): array
    {
        return $this->captureConsoleOutput(
            static fn (OutputInterface $output): int => Artisan::call($command, $arguments, $output),
            $decorated,
        );
    }

    /**
     * @param list<string> $arguments
     * @return array{exit: int, stdout: string, stderr: string}
     */
    protected function runCli(array $arguments): array
    {
        return $this->captureConsoleOutput(
            fn (OutputInterface $output): int => $this->app->make(Kernel::class)->handle(
                new ArgvInput(['artisan', '--no-interaction', ...$arguments]),
                $output,
            ),
        );
    }

    /**
     * @param callable(OutputInterface): int $run
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function captureConsoleOutput(callable $run, bool $decorated = false): array
    {
        $stderr = new BufferedOutput();
        $stdout = new class ($stderr) extends BufferedOutput implements ConsoleOutputInterface {
            public function __construct(private OutputInterface $errorOutput)
            {
                parent::__construct();
            }

            public function getErrorOutput(): OutputInterface
            {
                return $this->errorOutput;
            }

            public function setErrorOutput(OutputInterface $error): void
            {
                $this->errorOutput = $error;
            }

            public function section(): ConsoleSectionOutput
            {
                throw new LogicException('Console sections are not supported by this test output.');
            }
        };
        $stdout->setDecorated($decorated);
        $stderr->setDecorated($decorated);

        $exit = $run($stdout);

        return ['exit' => $exit, 'stdout' => $stdout->fetch(), 'stderr' => $stderr->fetch()];
    }
}
