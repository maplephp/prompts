<?php

namespace MaplePHP\Prompts;

use MaplePHP\Prompts\Exceptions\InputExhaustedException;
use MaplePHP\Prompts\Exceptions\InputInterruptedException;
use MaplePHP\Prompts\Exceptions\PromptException;

/** @internal */
final class NavigationInput
{
    private const ESCAPE_WAIT = 50000;

    private string $pending = '';

    public function __construct(private Command $command)
    {
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withMode(callable $callback, string ...$settings): mixed
    {
        // Read Ctrl+C as a byte so an interrupt follows the same restoration path as EOF.
        return $this->command->getStty()->withTerminalMode(
            $callback, '-echo', '-echonl', '-icanon', '-isig', '-iexten', '-ixon',
            '-igncr', '-inlcr', '-icrnl', 'min', '1', 'time', '0', ...$settings
        );
    }

    public function readByte(): string
    {
        if ($this->pending !== '') {
            $byte = $this->pending;
            $this->pending = '';
            return $byte;
        }

        $input = $this->command->getInput();
        return match ($byte = $this->command->readInputByte()) {
            "\x03" => throw new InputInterruptedException(),
            "\x04" => throw new InputExhaustedException(),
            '' => throw ($input->eof() ? new InputExhaustedException() :
                new PromptException('The input stream did not return any data.')),
            default => $byte,
        };
    }

    /**
     * Read a search key as typed, assembling a complete UTF-8 code point.
     * An empty result represents an ignored key or malformed input.
     */
    public function readSearchKey(): string
    {
        $key = $this->readByte();
        if ($key === "\033") {
            return $this->readEscape();
        }
        if (in_array($key, ["\r", "\n", "\x08", "\x7f"], true)) {
            return $key;
        }

        $first = ord($key);
        $length = match (true) {
            $first >= 0xc2 && $first <= 0xdf => 2,
            $first >= 0xe0 && $first <= 0xef => 3,
            $first >= 0xf0 && $first <= 0xf4 => 4,
            default => 1,
        };
        for ($i = 1; $i < $length; $i++) {
            $byte = $this->readByte();
            if ((ord($byte) & 0xc0) !== 0x80) {
                $this->pending = $byte;
                return '';
            }
            $key .= $byte;
        }
        return preg_match('/\A[[:print:]]\z/u', $key) === 1 ? $key : '';
    }

    private function readEscape(): string
    {
        $prefix = $this->readEscapeByte();
        if (in_array($prefix, [']', 'P', 'X', '^', '_'], true)) {
            // Terminal control strings end at BEL or ST. Their payload is not text input.
            $previous = '';
            while (($byte = $this->readEscapeByte()) !== '' && $byte !== "\x07") {
                if ($previous === "\033" && $byte === '\\') {
                    break;
                }
                $previous = $byte;
            }
            return '';
        }
        if ($prefix !== '[' && $prefix !== 'O') {
            // Some Escape sequences have intermediate bytes before their final byte.
            while ($prefix !== '' && ord($prefix) >= 0x20 && ord($prefix) <= 0x2f) {
                $prefix = $this->readEscapeByte();
            }
            if ($prefix === "\033") {
                $this->pending = $prefix;
            }
            return '';
        }

        $sequence = "\033" . $prefix;
        while (($byte = $this->readEscapeByte()) !== '') {
            // Linux console function keys also use a second '[' before the final byte.
            if ($sequence === "\033[" && $byte === '[') {
                $sequence .= $byte;
                continue;
            }
            $code = ord($byte);
            if ($code >= 0x40 && $code <= 0x7e) {
                return $sequence . $byte;
            }
            if ($code < 0x20 || $code > 0x3f) {
                if ($byte === "\033") {
                    $this->pending = $byte;
                }
                return '';
            }
            $sequence .= $byte;
        }
        return '';
    }

    private function readEscapeByte(): string
    {
        if (!$this->command->inputIsReady(self::ESCAPE_WAIT)) {
            return '';
        }
        $byte = $this->readByte();
        if (in_array($byte, ["\r", "\n", "\x08", "\x7f"], true)) {
            $this->pending = $byte;
            return '';
        }
        return $byte;
    }
}
