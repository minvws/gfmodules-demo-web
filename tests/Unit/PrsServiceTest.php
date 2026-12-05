<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\OAuthTokenService;
use App\Services\PrsService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use Noxlogic\Oprf\BlindResult;
use Noxlogic\Oprf\OprfClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PrsServiceTest extends TestCase
{
    #[DataProvider('bsnProfiles')]
    public function testCreateInputUsesLowercaseBsnProfile(string $bsn, string $expectedInputHex): void
    {
        // OPRF cryptography is outside this unit test; real blinding is randomized.
        // Use a fixed binary fixture; with() below verifies the actual HKDF input.
        $fixedBlindResult = new BlindResult(
            "\xfb" . str_repeat("\x00", 31),
            sodium_hex2bin('aa1dc82de2484a5448330dfb9a44131adf6078b100f037627a12c2acb81c3441'),
        );

        $oprfClient = $this->createMock(OprfClient::class);
        $oprfClient->expects($this->once())
            ->method('blind')
            ->with(sodium_hex2bin($expectedInputHex))
            ->willReturn($fixedBlindResult);

        $httpClient = new Client(['handler' => new MockHandler()]);
        $service = new PrsService(
            $httpClient,
            $httpClient,
            new OAuthTokenService(),
            $oprfClient,
            'https://prs.example.test',
            'demo-client',
            'ura:90000000',
            'ura:90000201',
            'nationale-verwijsindex',
        );

        // Verify PrsService encodes the fixed binary result as padded URL-safe base64.
        self::assertSame([
            'blind_factor' => '-wAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'blinded_input' => 'qh3ILeJISlRIMw37mkQTGt9geLEA8DdiehLCrLgcNEE=',
        ], $service->createInput($bsn));
    }

    /** @return array<string, array{string, string}> */
    public static function bsnProfiles(): array
    {
        // HKDF-SHA256 vectors for compact JSON with landCode NL, type bsn and a string value.
        // Info: ura:90000201|nationale-verwijsindex|v1; length: 32 bytes; salt: empty.
        return [
            'standard BSN' => [
                '999990007',
                'd3335d925bc60a794e8fd3b5e8ac23ae460cd91d783514e02a8263abac70808f',
            ],
            'BSN with leading zeros' => [
                '000000012',
                '00311a149a81810b177d662859e1159471d5005d6293249df803b02e2571ac5f',
            ],
        ];
    }
}
