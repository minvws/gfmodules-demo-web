<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\NviService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Throwable;

#[Signature('nvi:registrations')]
#[Description('List all NVI registrations for the configured organization')]
class NviRegistrationsCommand extends GfmodulesCommand
{
    public function handle(NviService $nviService): int
    {
        try {
            return $this->outputRegistrations($nviService->retrieveRegistrations());
        } catch (Throwable $exception) {
            return $this->operationFailed('NVI registrations lookup', $exception);
        }
    }
}
