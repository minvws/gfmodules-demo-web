<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\StreamingRegistrationTable;
use App\Data\Nvi\NviRegistration;
use App\Services\BsnService;
use GuzzleHttp\Exception\ResponseException;
use Illuminate\Console\Command;
use LogicException;
use Override;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleInputException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use UnexpectedValueException;

abstract class GfmodulesCommand extends Command
{
    public function __construct(private BsnService $bsnService)
    {
        parent::__construct();
    }

    #[Override]
    public function run(InputInterface $input, OutputInterface $output): int
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('GFModules commands can only run from the command line.');
        }

        try {
            return parent::run($input, $output);
        } catch (ConsoleInputException) {
            return $this->invalidInput('Invalid command input. Run the command with --help for usage.');
        }
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('GFModules commands can only run from the command line.');
        }

        try {
            $validationResult = $this->validateInput();
            if ($validationResult !== null) {
                return $validationResult;
            }

            return parent::execute($input, $output);
        } catch (Throwable $exception) {
            return $this->operationFailed('Command initialization', $exception);
        }
    }

    protected function validateInput(): ?int
    {
        return null;
    }

    protected function isValidBsn(mixed $bsn): bool
    {
        return is_string($bsn)
            && preg_match('/\A[0-9]{9}\z/', $bsn) === 1
            && $bsn !== '000000000'
            && $this->bsnService->isValid($bsn);
    }

    protected function invalidInput(string $message): int
    {
        $this->output->getErrorStyle()->writeln($message);

        return self::INVALID;
    }

    /** @param array<string, mixed> $result */
    protected function outputJson(array $result): int
    {
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    /** @param iterable<NviRegistration> $registrations */
    protected function outputRegistrations(iterable $registrations): int
    {
        (new StreamingRegistrationTable($this->output, $this->output->getErrorStyle()))->render($registrations);

        return self::SUCCESS;
    }

    protected function operationFailed(string $operation, Throwable $exception, bool $uncertain = false): int
    {
        $message = "{$operation} failed.";

        $response = $exception instanceof ResponseException ? $exception->getResponse() : null;

        if ($response !== null) {
            $message .= ' HTTP ' . $response->getStatusCode() . '.';
        } elseif (
            $exception instanceof UnexpectedValueException
            && $exception->getCode() >= 100
            && $exception->getCode() <= 599
        ) {
            $message .= ' HTTP ' . $exception->getCode() . '.';
        }

        $message .= ' Check the input, service configuration and connectivity.';

        if ($uncertain) {
            $message .= ' Registration outcome may be unknown; verify it before retrying.';
        }

        $this->output->getErrorStyle()->writeln($message);

        return self::FAILURE;
    }
}
