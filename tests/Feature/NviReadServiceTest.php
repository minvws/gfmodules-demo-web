<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\Nvi\NviRegistration;
use App\Services\DemoService;
use App\Services\NviSearchRequestFactory;
use App\Services\NviService;
use Generator;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GfmodulesTestCase;
use UnexpectedValueException;

class NviReadServiceTest extends GfmodulesTestCase
{
    public function testRetrievesAllOwnRegistrationsAcrossClampedPages(): void
    {
        $this->queueNvi(
            $this->nviBundle([
                $this->nviRegistration('registration-1', '90000201', 'ehr-a'),
                $this->nviRegistration('registration-2', '90000201', 'ehr-b'),
            ], 3),
            $this->nviBundle([$this->nviRegistration('registration-3', '90000201', 'ehr-c')], 3),
        );

        $result = iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations());

        self::assertEquals([
            new NviRegistration('registration-1', '90000201', 'ehr-a'),
            new NviRegistration('registration-2', '90000201', 'ehr-b'),
            new NviRegistration('registration-3', '90000201', 'ehr-c'),
        ], $result);
        self::assertCount(3, $this->history);
        parse_str((string) $this->history[0]['request']->getBody(), $token);
        self::assertSame('nvi:read', $token['scope']);
        self::assertSame('EHR-SYS-2024-001', $token['source_id']);

        foreach ([1 => '0', 2 => '2'] as $index => $offset) {
            $request = $this->history[$index]['request'];
            self::assertSame('GET', $request->getMethod());
            self::assertSame('nvi.example.test', $request->getUri()->getHost());
            self::assertSame('/api/fhir/List', $request->getUri()->getPath());
            self::assertSame('Bearer nvi-token', $request->getHeaderLine('Authorization'));
            self::assertSame('application/fhir+json', $request->getHeaderLine('Accept'));
            parse_str($request->getUri()->getQuery(), $query);
            self::assertSame(['_count' => '100', '_offset' => $offset], $query);
        }
    }

    public function testLocalizationPreservesItsSubjectAcrossPages(): void
    {
        $this->queueNvi(
            $this->nviBundle([$this->nviRegistration('registration-1', '90000201', 'ehr-a')], 2),
            $this->nviBundle([$this->nviRegistration('registration-2', '00000042', 'ehr-b')], 2),
        );

        $result = iterator_to_array($this->app->make(NviService::class)->localizeRegistrations('encoded-subject'));

        self::assertSame('00000042', $result[1]->ura);
        parse_str((string) $this->history[0]['request']->getBody(), $token);
        self::assertSame('nvi:localize', $token['scope']);
        foreach ([1 => '0', 2 => '1'] as $index => $offset) {
            parse_str($this->history[$index]['request']->getUri()->getQuery(), $query);
            self::assertSame([
                'subject:identifier' => 'http://minvws.github.io/generiekefuncties-docs/NamingSystem/'
                    . 'nvi-identifier|encoded-subject',
                '_count' => '100',
                '_offset' => $offset,
            ], $query);
        }
    }

    public function testWebAndLocalizedSearchesUseTheirInjectedFactory(): void
    {
        $this->app->instance(NviSearchRequestFactory::class, new NviSearchRequestFactory('urn:factory:subject'));
        $this->queueResponses(
            'gfmodules.nvi_oauth_client',
            new Response(200, [], '{"access_token":"web-token"}'),
            new Response(200, [], '{"access_token":"localized-token"}'),
        );
        $this->queueResponses('gfmodules.nvi_client', $this->nviBundle([], 0), $this->nviBundle([], 0));
        $service = $this->app->make(NviService::class);

        self::assertSame([], $service->retrieveList('web-subject')->registrations);
        self::assertSame([], iterator_to_array($service->localizeRegistrations('localized-subject')));

        self::assertCount(4, $this->history);
        parse_str($this->history[1]['request']->getUri()->getQuery(), $webQuery);
        self::assertSame(['subject:identifier' => 'urn:factory:subject|web-subject'], $webQuery);
        parse_str($this->history[3]['request']->getUri()->getQuery(), $localizedQuery);
        self::assertSame([
            'subject:identifier' => 'urn:factory:subject|localized-subject',
            '_count' => '100',
            '_offset' => '0',
        ], $localizedQuery);
    }

    public function testZeroResultsAreASuccessfulEmptyList(): void
    {
        $this->queueNvi($this->nviBundle([], 0));

        self::assertSame([], iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations()));
        self::assertCount(2, $this->history);
    }

    #[DataProvider('emptySubjects')]
    public function testEmptyLocalizationSubjectsStopBeforeOauth(string $subject): void
    {
        try {
            $this->app->make(NviService::class)->localizeRegistrations($subject);
            self::fail('An empty subject must not become an unfiltered read.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->history);
        }
    }

    /** @return array<string, array{string}> */
    public static function emptySubjects(): array
    {
        return ['empty' => [''], 'whitespace' => [' ']];
    }

    public function testCustodianIsMatchedByItsExtensionUrlRatherThanPosition(): void
    {
        $resource = $this->nviRegistration('registration-1', '00000042', '0001');
        array_unshift($resource['extension'], ['url' => 'urn:unrelated', 'valueString' => 'not-the-ura']);
        $this->queueNvi($this->nviBundle([$resource], 1));

        $result = iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations());
        self::assertSame('registration-1', $result[0]->id);
        self::assertSame('00000042', $result[0]->ura);
        self::assertSame('0001', $result[0]->sourceId);
    }

    #[DataProvider('malformedBundles')]
    public function testMalformedBundlesCannotLookLikeEmptySuccess(array $bundle): void
    {
        $this->queueNvi(new Response(200, [], json_encode($bundle, JSON_THROW_ON_ERROR)));

        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function malformedBundles(): array
    {
        $valid = ['resourceType' => 'Bundle', 'type' => 'searchset', 'total' => 0, 'entry' => []];

        return [
            'missing total' => [['resourceType' => 'Bundle', 'type' => 'searchset', 'entry' => []]],
            'negative total' => [array_replace($valid, ['total' => -1])],
            'string total' => [array_replace($valid, ['total' => '0'])],
            'boolean total' => [array_replace($valid, ['total' => false])],
            'wrong resource type' => [array_replace($valid, ['resourceType' => 'OperationOutcome'])],
            'wrong bundle type' => [array_replace($valid, ['type' => 'transaction'])],
            'missing entries' => [['resourceType' => 'Bundle', 'type' => 'searchset', 'total' => 0]],
            'non-list entries' => [array_replace($valid, ['entry' => ['unexpected' => []]])],
            'positive total without entries' => [array_replace($valid, ['total' => 1])],
            'entry without resource' => [array_replace($valid, ['total' => 1, 'entry' => [[]]])],
        ];
    }

    #[DataProvider('malformedResources')]
    public function testMalformedRowsAreNotSilentlyDropped(string $field): void
    {
        $resource = $this->nviRegistration('registration-1', '90000201', 'ehr-a');
        unset($resource[$field]);
        $this->queueNvi($this->nviBundle([$resource], 1));

        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations());
    }

    /** @return array<string, array{string}> */
    public static function malformedResources(): array
    {
        return ['missing id' => ['id'], 'missing custodian' => ['extension'], 'missing source' => ['source']];
    }

    public function testMalformedJsonIsAnErrorRatherThanAnEmptyList(): void
    {
        $this->queueNvi(new Response(200, [], '{invalid'));

        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations());
    }

    #[DataProvider('contradictoryPages')]
    public function testInconsistentPaginationIsRejected(string $condition): void
    {
        $first = $this->nviRegistration('registration-1', '90000201', 'ehr-a');
        $second = $this->nviRegistration('registration-2', '90000201', 'ehr-b');
        $this->queueNvi(
            $this->nviBundle([$first], 2),
            $this->nviBundle(
                match ($condition) {
                    'empty' => [],
                    'duplicate' => [$first],
                    'excess' => [$second, $this->nviRegistration('registration-3', '90000201', 'ehr-c')],
                    default => [$second],
                },
                $condition === 'changed-total' ? 3 : 2,
            ),
        );

        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations());
    }

    /** @return array<string, array{string}> */
    public static function contradictoryPages(): array
    {
        return [
            'empty intermediate page' => ['empty'], 'duplicate registration' => ['duplicate'],
            'too many rows' => ['excess'], 'changed total' => ['changed-total'],
        ];
    }

    public function testLaterPageFailureIsNotAnEmptyOrPartialSuccess(): void
    {
        $this->queueNvi(
            $this->nviBundle([$this->nviRegistration('registration-1', '90000201', 'ehr-a')], 2),
            new Response(403),
        );

        $this->expectException(ClientException::class);
        iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations());
    }

    #[DataProvider('unexpectedStatuses')]
    public function testUnexpectedStatusesAreRejectedWithoutFollowingRedirects(int $status): void
    {
        $this->queueNvi(new Response($status, ['Location' => 'https://untrusted.example.test/receive'], '{}'));

        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations());
    }

    /** @return array<string, array{int}> */
    public static function unexpectedStatuses(): array
    {
        return ['created' => [201], 'empty response' => [204], 'redirect' => [302]];
    }

    public function testPaginationNeverFetchesServerSuppliedUrls(): void
    {
        $first = json_decode((string) $this->nviBundle([
            $this->nviRegistration('registration-1', '90000201', 'ehr-a'),
        ], 2)->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $first['link'][] = ['relation' => 'next', 'url' => 'https://untrusted.example.test/collect-token'];
        $this->queueNvi(
            new Response(200, [], json_encode($first, JSON_THROW_ON_ERROR)),
            $this->nviBundle([$this->nviRegistration('registration-2', '90000201', 'ehr-b')], 2),
        );

        self::assertCount(2, iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations()));
        self::assertSame('nvi.example.test', $this->history[2]['request']->getUri()->getHost());
        self::assertSame('/api/fhir/List', $this->history[2]['request']->getUri()->getPath());
    }

    #[DataProvider('readOperations')]
    public function testGeneratorDoesNoOauthOrHttpUntilIteration(string $operation): void
    {
        $this->queueNvi($this->nviBundle([], 0));
        $this->queuePrs(new Response(200, [], '{"jwe":"encrypted-output"}'));
        $service = $this->app->make(NviService::class);
        $registrations = match ($operation) {
            'read' => $service->retrieveRegistrations(),
            'localize' => $service->localizeRegistrations('encoded-subject'),
            default => $this->app->make(DemoService::class)->localizeBsn('999990007'),
        };

        self::assertSame([], $this->history);
        self::assertInstanceOf(Generator::class, $registrations);
        self::assertSame([], iterator_to_array($registrations));
        self::assertCount($operation === 'bsn' ? 4 : 2, $this->history);
    }

    /** @return array<string, array{string}> */
    public static function readOperations(): array
    {
        return ['own registrations' => ['read'], 'subject localization' => ['localize'], 'BSN localization' => ['bsn']];
    }

    public function testStoppingAfterFirstRowDoesNotFetchTheNextPage(): void
    {
        $this->queueNvi(
            $this->nviBundle([$this->nviRegistration('registration-1', '90000201', 'ehr-a')], 2),
            new Response(403),
        );
        $registrations = $this->app->make(NviService::class)->retrieveRegistrations();

        foreach ($registrations as $registration) {
            self::assertSame('registration-1', $registration->id);
            break;
        }

        self::assertCount(2, $this->history);
    }

    public function testGeneratorKeysDoNotOverwriteRegistrations(): void
    {
        $this->queueNvi(
            $this->nviBundle([$this->nviRegistration('registration-1', '90000201', 'ehr-a')], 2),
            $this->nviBundle([$this->nviRegistration('registration-2', '90000201', 'ehr-b')], 2),
        );
        $registrations = iterator_to_array($this->app->make(NviService::class)->retrieveRegistrations());

        self::assertSame([0, 1], array_keys($registrations));
        self::assertSame('registration-1', $registrations[0]->id);
        self::assertSame('registration-2', $registrations[1]->id);
    }

    private function queueNvi(Response ...$responses): void
    {
        $this->queueResponses('gfmodules.nvi_oauth_client', new Response(200, [], '{"access_token":"nvi-token"}'));
        $this->queueResponses('gfmodules.nvi_client', ...$responses);
    }
}
