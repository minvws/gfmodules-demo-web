<?php

declare(strict_types=1);

namespace App\Console;

use App\Data\Nvi\NviRegistration;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use UnexpectedValueException;

class StreamingRegistrationTable
{
    private const WIDTHS = [36, 8, 24];

    public function __construct(private OutputInterface $stdout, private OutputInterface $stderr)
    {
    }

    /** @param iterable<NviRegistration> $registrations */
    public function render(iterable $registrations): void
    {
        $shown = 0;

        try {
            foreach ($registrations as $registration) {
                $lines = $this->row([$registration->id, $registration->ura, $registration->sourceId]);
                if ($shown === 0) {
                    $this->border();
                    $this->stdout->writeln(
                        $this->row(['Registration ID', 'URA', 'Source']),
                        OutputInterface::OUTPUT_RAW,
                    );
                    $this->border();
                }

                $this->stdout->writeln($lines, OutputInterface::OUTPUT_RAW);
                $shown++;
            }
        } catch (Throwable $exception) {
            if ($shown > 0) {
                $this->border();
                $this->stderr->writeln(
                    "Incomplete results: {$shown} registrations shown.",
                    OutputInterface::OUTPUT_RAW,
                );
            }

            throw $exception;
        }

        if ($shown === 0) {
            $this->stdout->writeln('No registrations found.', OutputInterface::OUTPUT_RAW);
        } else {
            $this->border();
        }

        $this->stdout->writeln("Total: {$shown}", OutputInterface::OUTPUT_RAW);
    }

    private function border(): void
    {
        $segments = array_map(static fn (int $width): string => str_repeat('-', $width + 2), self::WIDTHS);
        $this->stdout->writeln('+' . implode('+', $segments) . '+', OutputInterface::OUTPUT_RAW);
    }

    /**
     * @param array{string, string, string} $values
     * @return list<string>
     */
    private function row(array $values): array
    {
        $columns = [];
        foreach ($values as $index => $value) {
            $columns[] = $this->wrap($value, self::WIDTHS[$index]);
        }

        $lines = [];
        $height = max(array_map(count(...), $columns));
        for ($line = 0; $line < $height; $line++) {
            $cells = [];
            foreach ($columns as $index => $column) {
                $text = $column[$line] ?? '';
                $cells[] = $text . str_repeat(' ', self::WIDTHS[$index] - Helper::width($text));
            }
            $lines[] = '| ' . implode(' | ', $cells) . ' |';
        }

        return $lines;
    }

    /** @return non-empty-list<string> */
    private function wrap(string $value, int $width): array
    {
        $text = preg_replace('/\p{C}/u', ' ', $value);
        if ($text === null || preg_match_all('/\X/u', $text, $matches) === false) {
            throw new UnexpectedValueException('Invalid registration display value.');
        }

        $lines = [];
        $line = '';
        $lineWidth = 0;
        foreach ($matches[0] as $character) {
            $units = Helper::width($character) > $width ? mb_str_split($character) : [$character];
            foreach ($units as $unit) {
                $unitWidth = Helper::width($unit);
                if ($lineWidth + $unitWidth > $width) {
                    $lines[] = $line;
                    $line = '';
                    $lineWidth = 0;
                }
                $line .= $unit;
                $lineWidth += $unitWidth;
            }
        }
        $lines[] = $line;

        return $lines;
    }
}
