<?php

namespace MaplePHP\Prompts;

use InvalidArgumentException;
use MaplePHP\Http\Stream;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A progress display driven by completed work.
 * Retry an interrupted write with the same operation before recording more work.
 * @api
 */
final class ProgressBar
{
    private StreamInterface $stream;
    private ?string $redraw = null;
    private int $width = 0;
    private int $completed = 0;
    private bool $finished;
    private ?string $partialOutput = null;
    private int $outputOffset = 0;

    /** @internal Create a bar through Command::progressBar(). */
    public function __construct(Command $command, private readonly int $total, int $width)
    {
        if ($total < 0 || $width <= 0) {
            throw new InvalidArgumentException('Progress requires a nonnegative total and a positive width.');
        }

        $this->stream = $command->getStream();
        if ($command->hasCursorOutput()) {
            /** @var resource|closed-resource|null $terminal */
            $terminal = $this->stream instanceof Stream ? $this->stream->getResource() : null;
            [, $columns] = is_resource($terminal) ? $command->getStty()->outputTerminalSize($terminal) : [24, 80];

            // Reserve room for both counters, their slash and a spare column before allocating bar cells.
            $available = $columns - 2 * strlen((string)$total) - 2;
            if ($available >= 0) {
                $this->width = min($width, max(0, $available - 3));
                $this->redraw = "\r" . $command->getAnsi()->clearLine();
            }
        }

        $this->finished = $total === 0;
        $this->render(0, $this->finished);
    }

    /**
     * Record completed work and finish automatically when the total is reached.
     *
     * @throws InvalidArgumentException For negative steps.
     */
    public function advance(int $steps = 1): void
    {
        if ($steps < 0) {
            throw new InvalidArgumentException('Progress steps cannot be negative.');
        }
        if ($this->finished || $steps === 0) {
            return;
        }

        $completed = $this->completed + min($steps, $this->total - $this->completed);
        $finished = $completed === $this->total;
        $this->render($completed, $finished, redraw: true);
        $this->completed = $completed;
        $this->finished = $finished;
    }

    /** Finish at the current count. Repeated calls leave the output alone. */
    public function finish(): void
    {
        if ($this->finished) {
            return;
        }
        $this->write($this->redraw === null ? "$this->completed/$this->total\n" : "\n");
        $this->finished = true;
    }

    private function render(int $completed, bool $finished, bool $redraw = false): void
    {
        if ($this->redraw === null && !$finished) {
            // Check for a partial write even when this update emits no bytes.
            $this->write('');
            return;
        }

        $message = "$completed/$this->total";
        if ($this->width > 0) {
            $filled = $this->filledCells($completed);
            $message = '[' . str_repeat('=', $filled) . str_repeat('-', $this->width - $filled) . '] ' . $message;
        }
        $prefix = $redraw ? ($this->redraw ?? '') : '';
        $this->write($prefix . $message . ($finished ? "\n" : ''));
    }

    private function filledCells(int $completed): int
    {
        if ($completed === $this->total) {
            return $this->width;
        }
        $scaled = $completed * $this->width;
        if (is_int($scaled)) {
            return intdiv($scaled, $this->total);
        }

        // Accumulate the ratio one cell at a time when multiplying would overflow.
        $filled = $remainder = 0;
        $gap = $this->total - $completed;
        for ($cell = 0; $cell < $this->width; $cell++) {
            if ($remainder >= $gap) {
                $remainder -= $gap;
                $filled++;
            } else {
                $remainder += $completed;
            }
        }
        return $filled;
    }

    private function write(string $message): void
    {
        if ($this->partialOutput !== null && $this->partialOutput !== $message) {
            throw new RuntimeException('Retry the interrupted progress update before writing another.');
        }
        $length = strlen($message);
        while ($this->outputOffset < $length) {
            $written = $this->stream->write(substr($message, $this->outputOffset));
            if ($written <= 0) {
                throw new RuntimeException('Could not write progress output.');
            }
            $this->partialOutput = $message;
            $this->outputOffset += $written;
        }
        $this->partialOutput = null;
        $this->outputOffset = 0;
    }
}
