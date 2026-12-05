<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\StreamingRegistrationTable;
use App\Data\Nvi\NviRegistration;
use Generator;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\StreamOutput;
use UnexpectedValueException;

class StreamingRegistrationTableTest extends TestCase
{
    /** @var resource */
    private $stream;

    private StreamOutput $stdout;

    private BufferedOutput $stderr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stream = fopen('php://temp', 'w+');
        $this->stdout = new StreamOutput($this->stream);
        $this->stderr = new BufferedOutput();
    }

    protected function tearDown(): void
    {
        fclose($this->stream);
        parent::tearDown();
    }

    #[DataProvider('outputModes')]
    public function testEachRowIsWrittenBeforeTheGeneratorContinues(bool $decorated): void
    {
        $this->stdout->setDecorated($decorated);
        $registrations = function (): Generator {
            self::assertSame('', $this->readOutput());
            yield new NviRegistration('registration-1', '00000042', 'ehr-a');
            self::assertStringContainsString('registration-1', $this->readOutput());
            self::assertStringNotContainsString('Total:', $this->readOutput());
            yield new NviRegistration('registration-2', '90000201', 'ehr-b');
        };

        (new StreamingRegistrationTable($this->stdout, $this->stderr))->render($registrations());

        $output = $this->readOutput();
        self::assertStringContainsString('registration-2', $output);
        self::assertStringContainsString('00000042', $output);
        self::assertStringContainsString('Total: 2', $output);
        self::assertSame(1, substr_count($output, 'Registration ID'));
        self::assertSame(1, substr_count($output, 'registration-1'));
        self::assertStringNotContainsString("\x1b", $output);
        self::assertSame('', $this->stderr->fetch());
    }

    /** @return array<string, array{bool}> */
    public static function outputModes(): array
    {
        return ['plain/piped' => [false], 'decorated terminal' => [true]];
    }

    public function testEmptySuccessfulIterationHasAnExplicitZeroTotal(): void
    {
        (new StreamingRegistrationTable($this->stdout, $this->stderr))->render([]);

        self::assertSame("No registrations found.\nTotal: 0\n", $this->readOutput());
        self::assertSame('', $this->stderr->fetch());
    }

    public function testFailureAfterOneRowRetainsItAndRethrowsTheOriginalFailure(): void
    {
        $failure = new RuntimeException('private upstream details');
        $registrations = static function () use ($failure): Generator {
            yield new NviRegistration('registration-1', '00000042', 'ehr-a');
            throw $failure;
        };

        try {
            (new StreamingRegistrationTable($this->stdout, $this->stderr))->render($registrations());
            self::fail('A failed stream must not return success.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertStringContainsString('registration-1', $this->readOutput());
        self::assertStringNotContainsString('Total:', $this->readOutput());
        self::assertSame("Incomplete results: 1 registrations shown.\n", $this->stderr->fetch());
        self::assertStringNotContainsString('private upstream details', $this->readOutput());
    }

    public function testFailureBeforeFirstRowDoesNotPretendTheResultIsEmpty(): void
    {
        $registrations = static function (): Generator {
            throw new RuntimeException('private upstream details');
            yield new NviRegistration('unreachable', '00000042', 'ehr-a');
        };

        try {
            (new StreamingRegistrationTable($this->stdout, $this->stderr))->render($registrations());
            self::fail('A failed stream must not return success.');
        } catch (RuntimeException) {
            self::assertSame('', $this->readOutput());
            self::assertSame('', $this->stderr->fetch());
        }
    }

    #[DataProvider('wideCharacters')]
    public function testLongUnicodeValuesWrapWithoutTruncationOrResizingEarlierRows(string $character): void
    {
        $id = str_repeat('r', 36) . '-remaining-id';
        (new StreamingRegistrationTable($this->stdout, $this->stderr))->render([
            new NviRegistration('short', '00000042', 'ehr-a'),
            new NviRegistration($id, '90000201', str_repeat($character, 13)),
        ]);

        $output = $this->readOutput();
        self::assertSame(1, substr_count($output, 'short'));
        self::assertStringContainsString(str_repeat('r', 36), $output);
        self::assertStringContainsString('-remaining-id', $output);
        self::assertStringContainsString(str_repeat($character, 12), $output);
        self::assertSame(13, substr_count($output, $character));
        foreach (explode("\n", trim($output)) as $line) {
            if (str_starts_with($line, '|') || str_starts_with($line, '+')) {
                self::assertSame(78, mb_strwidth($line));
            }
        }
        self::assertStringContainsString('Total: 2', $output);
    }

    /** @return array<string, array{string}> */
    public static function wideCharacters(): array
    {
        return ['CJK characters' => ['界'], 'adjacent emoji' => ['😀']];
    }

    #[DataProvider('outputModes')]
    public function testRemoteMarkupAndControlsStayInert(bool $decorated): void
    {
        $this->stdout->setDecorated($decorated);
        (new StreamingRegistrationTable($this->stdout, $this->stderr))->render([
            new NviRegistration('<error>literal</error>', '00000042', "\x1b]52;c;payload\x07\r\nEHR"),
        ]);

        $output = $this->readOutput();
        self::assertStringContainsString('<error>literal</error>', $output);
        self::assertStringContainsString('EHR', $output);
        self::assertStringNotContainsString("\x1b", $output);
        self::assertStringNotContainsString("\x07", $output);
        self::assertStringNotContainsString("\r", $output);
        self::assertStringNotContainsString('\\<error>', $output);
    }

    public function testInvalidUtf8IsRejectedInsteadOfDroppingItsValue(): void
    {
        $this->expectException(UnexpectedValueException::class);
        (new StreamingRegistrationTable($this->stdout, $this->stderr))->render([
            new NviRegistration('registration-1', '00000042', "\xff"),
        ]);
    }

    private function readOutput(): string
    {
        rewind($this->stream);

        return stream_get_contents($this->stream);
    }
}
