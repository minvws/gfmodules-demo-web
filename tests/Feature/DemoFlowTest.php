<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\Nvi\NviRegistration;
use App\Data\Nvi\NviSearchPage;
use App\Data\Prs\OprfInput;
use App\Data\Prs\PrsPseudonym;
use App\Services\DemoService;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DemoFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['app.key' => str_repeat('t', 32), 'app.debug' => false]);
        $this->mock(DemoService::class);
    }

    public function testIndexRegistersTheDemoPatientAndRendersTheForm(): void
    {
        $this->mock(DemoService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createNviListEntry')->once()->with('999990007');
        });

        $this->get(route('index', [], false))
            ->assertOk()
            ->assertViewIs('index')
            ->assertViewHas('organisation_types', [
                'ziekenhuis' => 'Ziekenhuis',
                'kliniek' => 'Kliniek',
                'praktijk' => 'Praktijk',
            ])
            ->assertSee('name="bsn"', false)
            ->assertSee('value="999990007"', false)
            ->assertSee('value="laboratory"', false);
    }

    public function testLocatePageRendersWithoutCallingExternalServices(): void
    {
        $this->post(route('locate', [], false))
            ->assertOk()
            ->assertViewIs('locate');
    }

    #[DataProvider('dataDomains')]
    public function testStepOneStoresPatientDataAndDisplaysTheDomain(string $domain, string $label): void
    {
        $patient = [
            'bsn' => '999990007',
            'datadomain' => $domain,
            'organisation_type' => 'praktijk',
        ];

        $this->post(route('step_1', [], false), $patient)
            ->assertOk()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('patient', $patient)
            ->assertViewIs('step_1')
            ->assertViewHas('bsn', '999990007')
            ->assertViewHas('data_domain', $label)
            ->assertViewHas('organisation_type', 'praktijk')
            ->assertSee($label);
    }

    /** @return array<string, array{string, string}> */
    public static function dataDomains(): array
    {
        return [
            'laboratory' => ['laboratory', 'Laboratorium Uitslagen'],
            'imaging' => ['imaging', 'Beeldvormende Diagnostiek'],
            'medication' => ['medication', 'Medicatiegegevens'],
            'allergy' => ['allergy', 'Allergiegegevens'],
            'diagnosis' => ['diagnosis', 'Diagnosegegevens'],
            'treatment' => ['treatment', 'Behandelgegevens'],
        ];
    }

    public function testStepOneAllowsAnOmittedOrganizationType(): void
    {
        $this->post(route('step_1', [], false), ['bsn' => '000000001', 'datadomain' => 'laboratory'])
            ->assertOk()
            ->assertSessionHas('patient', [
                'bsn' => '000000001',
                'datadomain' => 'laboratory',
                'organisation_type' => null,
            ])
            ->assertViewHas('organisation_type', null)
            ->assertViewHas('bsn', '000000001');
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $errors
     */
    #[DataProvider('invalidPatientData')]
    public function testInvalidInputDoesNotReplaceThePatientSession(array $input, array $errors): void
    {
        $patient = ['bsn' => '999990007', 'datadomain' => 'medication', 'organisation_type' => 'kliniek'];

        $this->withSession(['patient' => $patient])
            ->from(route('index', [], false))
            ->post(route('step_1', [], false), $input)
            ->assertRedirect(route('index', [], false))
            ->assertSessionHasErrors($errors)
            ->assertSessionHas('patient', $patient);
    }

    /** @return array<string, array{array<string, mixed>, list<string>}> */
    public static function invalidPatientData(): array
    {
        return [
            'empty input' => [[], ['bsn', 'datadomain']],
            'missing BSN' => [['datadomain' => 'laboratory'], ['bsn']],
            'missing domain' => [['bsn' => '999990007'], ['datadomain']],
            'long BSN' => [['bsn' => '9999900070', 'datadomain' => 'laboratory'], ['bsn']],
            'array BSN' => [['bsn' => ['999990007'], 'datadomain' => 'laboratory'], ['bsn']],
            'array domain' => [['bsn' => '999990007', 'datadomain' => ['laboratory']], ['datadomain']],
            'array organization' => [
                ['bsn' => '999990007', 'datadomain' => 'laboratory', 'organisation_type' => ['praktijk']],
                ['organisation_type'],
            ],
        ];
    }

    public function testWizardCarriesPatientAndPrsStateToNviResults(): void
    {
        $organizations = [new NviRegistration('registration-1', '90000201', 'ehr-a', 'Ziekenhuis')];

        $this->mock(DemoService::class, function (MockInterface $mock) use ($organizations): void {
            $mock->shouldReceive('createPrsInput')->once()->with('999990007')
                ->andReturn(new OprfInput('blinded-input', 'blind-factor'));
            $mock->shouldReceive('prsEvaluate')->once()->with('blinded-input')
                ->andReturn(new PrsPseudonym('encrypted-output'));
            $mock->shouldReceive('retrieveFromNVI')->once()->with('encrypted-output', 'blind-factor')
                ->andReturn(new NviSearchPage(1, $organizations));
        });

        $patient = ['bsn' => '999990007', 'datadomain' => 'laboratory', 'organisation_type' => 'praktijk'];

        $this->post(route('step_1', [], false), $patient)->assertOk();

        $this->post(route('step_2', [], false))
            ->assertOk()
            ->assertViewIs('step_2')
            ->assertViewHas('bsn', '999990007')
            ->assertSessionHas('patient', $patient)
            ->assertSessionHas('eval_output', ['jwe' => 'encrypted-output'])
            ->assertSessionHas('blind_factor', 'blind-factor');

        $this->post(route('step_3', [], false))
            ->assertOk()
            ->assertViewIs('step_3')
            ->assertViewHas('data_domain', 'Laboratorium Uitslagen')
            ->assertSessionHas('patient', $patient);

        $this->get(route('step_4', [], false))
            ->assertOk()
            ->assertViewIs('step_4')
            ->assertViewHas('organizations', $organizations)
            ->assertSee('90000201')
            ->assertSee('Ziekenhuis');
    }

    public function testEmptyNviResultsRenderTheEmptyState(): void
    {
        $this->mock(DemoService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveFromNVI')->once()->with('encrypted-output', 'blind-factor')
                ->andReturn(new NviSearchPage(0, []));
        });

        $this->withSession([
            'patient' => ['bsn' => '999990007', 'datadomain' => 'laboratory', 'organisation_type' => null],
            'eval_output' => ['jwe' => 'encrypted-output'],
            'blind_factor' => 'blind-factor',
        ])->get(route('step_4', [], false))
            ->assertOk()
            ->assertViewHas('organizations', [])
            ->assertSee('Geen resultaten');
    }

    public function testNviFailuresAreNotPresentedAsEmptyResults(): void
    {
        $this->mock(DemoService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveFromNVI')->once()->with('encrypted-output', 'blind-factor')
                ->andThrow(new RuntimeException('NVI unavailable'));
        });

        $this->withSession([
            'patient' => ['bsn' => '999990007', 'datadomain' => 'laboratory', 'organisation_type' => null],
            'eval_output' => ['jwe' => 'encrypted-output'],
            'blind_factor' => 'blind-factor',
        ])->get(route('step_4', [], false))
            ->assertStatus(500)
            ->assertDontSee('Geen resultaten');
    }
}
