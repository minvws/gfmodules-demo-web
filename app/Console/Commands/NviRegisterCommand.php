<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DemoService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Override;
use Throwable;

#[Signature('nvi:register {bsn? : Required: nine-digit BSN to register using the configured PRS/NVI context}')]
#[Description('Register an NVI reference using the existing OPRF and FHIR flow')]
class NviRegisterCommand extends GfmodulesCommand
{
    private string $bsn;

    #[Override]
    protected function validateInput(): ?int
    {
        $bsn = $this->argument('bsn');

        if (!is_string($bsn) || !$this->isValidBsn($bsn)) {
            return $this->invalidInput('The BSN must contain nine ASCII digits and pass the eleven-test.');
        }

        $this->bsn = $bsn;

        return null;
    }

    public function handle(DemoService $demoService): int
    {
        try {
            $demoService->createNviListEntry($this->bsn);

            return $this->outputJson(['registered' => true]);
        } catch (Throwable $exception) {
            return $this->operationFailed('NVI registration', $exception, true);
        }
    }
}
