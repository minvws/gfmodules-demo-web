<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Data\Prs\PrsExchangeRequest;
use App\Data\Prs\PrsOprfRequest;
use App\Data\Prs\PrsRecipient;
use App\Enums\PrsExchangeType;
use App\Services\PrsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use JsonException;
use Override;
use SodiumException;
use Throwable;
use UnexpectedValueException;

#[Signature('prs:pseudonym
    {bsn? : Nine-digit BSN; omit when using --reversible-pseudonym}
    {--type= : Required: oprf, reversible, or irreversible}
    {--recipient-organization= : Required receiving organization identifier}
    {--recipient-scope= : Required recipient domain}
    {--reversible-pseudonym= : Decrypted reversible pseudonym, not its JWE; direct modes only}')]
#[Description('Request an encrypted PRS pseudonym for an explicitly chosen type and recipient')]
class PrsPseudonymCommand extends GfmodulesCommand
{
    private PrsRecipient $recipient;

    private ?PrsExchangeRequest $exchangeRequest = null;

    private string $bsn;

    #[Override]
    protected function validateInput(): ?int
    {
        $type = $this->option('type');
        $organization = $this->option('recipient-organization');
        $scope = $this->option('recipient-scope');
        $bsn = $this->argument('bsn');
        $reversiblePseudonym = $this->option('reversible-pseudonym');

        if (!is_string($type) || ($type !== 'oprf' && PrsExchangeType::tryFrom($type) === null)) {
            return $this->invalidInput('Specify --type=oprf, --type=reversible, or --type=irreversible.');
        }

        if (!is_string($organization) || trim($organization) === '') {
            return $this->invalidInput('Specify a non-empty --recipient-organization.');
        }

        if (
            !is_string($scope)
            || trim($scope) === ''
            || mb_strlen($scope) > 100
            || str_contains($scope, '|')
            || ($type === 'oprf' && mb_strlen($scope) < 2)
        ) {
            return $this->invalidInput('Specify --recipient-scope: 1–100 characters without |; at least 2 for OPRF.');
        }

        if (($bsn !== null) === ($reversiblePseudonym !== null)) {
            return $this->invalidInput('Provide exactly one BSN or --reversible-pseudonym.');
        }

        if ($bsn !== null && !$this->isValidBsn($bsn)) {
            return $this->invalidInput('The BSN must contain nine ASCII digits and pass the eleven-test.');
        }

        if (
            $reversiblePseudonym !== null
            && trim($reversiblePseudonym) === ''
        ) {
            return $this->invalidInput('The --reversible-pseudonym value must not be empty.');
        }

        if ($reversiblePseudonym !== null && str_contains($reversiblePseudonym, '.')) {
            return $this->invalidInput('Provide the decrypted reversible pseudonym, not its JWE.');
        }

        if ($type === 'oprf' && !is_string($bsn)) {
            return $this->invalidInput('OPRF requires a BSN, not a reversible pseudonym.');
        }

        $this->recipient = new PrsRecipient($organization, $scope);
        $this->exchangeRequest = null;
        if ($type === 'oprf') {
            $this->bsn = $bsn;
        } else {
            $this->exchangeRequest = new PrsExchangeRequest(
                PrsExchangeType::from($type),
                $organization,
                $scope,
                personalId: $reversiblePseudonym === null ? "NL:bsn:{$bsn}" : null,
                reversiblePseudonym: $reversiblePseudonym,
            );
        }

        return null;
    }

    public function handle(PrsService $prsService): int
    {
        try {
            if ($this->exchangeRequest !== null) {
                $jwe = $prsService->exchangePseudonym($this->exchangeRequest)->jwe;
                $output = ['jwe' => $jwe];
            } else {
                $input = $prsService->createInput($this->bsn, $this->recipient);
                $result = $prsService->evaluate(new PrsOprfRequest(
                    $input->blindedInput,
                    $this->recipient->organization,
                    $this->recipient->scope,
                ));
                $jwe = $result->jwe;
                $output = ['jwe' => $jwe, 'blind_factor' => $input->blindFactor];
            }

            if (!$this->isCompactJwe($jwe)) {
                throw new UnexpectedValueException('PRS did not return a compact JWE.');
            }

            return $this->outputJson($output);
        } catch (Throwable $exception) {
            return $this->operationFailed('PRS pseudonym request', $exception);
        }
    }

    private function isCompactJwe(string $jwe): bool
    {
        $parts = explode('.', $jwe);

        if (count($parts) !== 5) {
            return false;
        }

        try {
            foreach ($parts as $part) {
                if ($part === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $part) !== 1) {
                    return false;
                }

                $decoded = sodium_base642bin($part, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

                if (sodium_bin2base64($decoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING) !== $part) {
                    return false;
                }
            }

            $header = json_decode(
                sodium_base642bin($parts[0], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (SodiumException | JsonException) {
            return false;
        }

        return is_array($header)
            && isset($header['alg'], $header['enc'])
            && is_string($header['alg']) && trim($header['alg']) !== ''
            && is_string($header['enc']) && trim($header['enc']) !== '';
    }
}
