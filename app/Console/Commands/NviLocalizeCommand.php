<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DemoService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Override;
use Throwable;

#[Signature('nvi:localize {bsn? : Required: nine-digit BSN to localize using the configured PRS/NVI context}')]
#[Description('Find NVI registrations for a BSN across organizations and source systems')]
class NviLocalizeCommand extends GfmodulesCommand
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
            return $this->outputRegistrations($demoService->localizeBsn($this->bsn));
        } catch (Throwable $exception) {
            return $this->operationFailed('NVI localization', $exception);
        }
    }
}
