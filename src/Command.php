<?php

namespace MaplePHP\Prompts;

use Exception;
use InvalidArgumentException;
use MaplePHP\Http\Stream;
use MaplePHP\Prompts\Exceptions\InputExhaustedException;
use MaplePHP\Prompts\Exceptions\InputInterruptedException;
use MaplePHP\Prompts\Exceptions\PromptException;
use MaplePHP\Prompts\Themes\Ansi;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Class Command
 * @package MaplePHP\Prompts
 */
class Command
{
    private StreamInterface $stream;
    private ?StreamInterface $input;
    private SttyWrapper $stty;
    private Ansi $ansi;

    public function __construct(
        StreamInterface|ResponseInterface|null $stream = null,
        ?StreamInterface $input = null
    ) {
        $stream = ($stream instanceof ResponseInterface) ? $stream->getBody() : $stream;
        $this->stream = $stream ?? new Stream(Stream::STDOUT);
        $this->input = $input;

        $this->stty = new SttyWrapper();
        $this->ansi = new Ansi();
    }

    /**
     * With stream
     *
     * @param StreamInterface $stream
     * @return $this
     */
    public function withStream(StreamInterface $stream): self
    {
        $new = clone $this;
        $new->stream = $stream;
        return $new;
    }

    /**
     * Get stream
     *
     * @return StreamInterface
     */
    public function getStream(): StreamInterface
    {
        return $this->stream;
    }

    /**
     * Get the input stream independently of the output stream.
     */
    public function getInput(): StreamInterface
    {
        return $this->input ??= (defined('STDIN') ? new Stream(STDIN) : new Stream(Stream::STDIN, 'rb'));
    }

    /**
     * Whether the input uses the process's terminal on standard input.
     */
    public function hasTerminalInput(): bool
    {
        return defined('STDIN') &&
            ($this->input === null || ($this->input instanceof Stream &&
                ($this->input->getResource() === STDIN || $this->input->getStream() === Stream::STDIN))) &&
            $this->standardInputIsTerminal();
    }

    /**
     * Get SttyWrapper
     *
     * @return SttyWrapper
     */
    public function getStty(): SttyWrapper
    {
        return $this->stty;
    }

    /**
     * Get Ansi
     *
     * @return Ansi
     */
    public function getAnsi(): Ansi
    {
        return $this->ansi;
    }

    /**
     * Read line
     *
     * @param string $message
     * @return string
     * @throws InputExhaustedException
     */
    public function readline(string $message): string
    {
        if (function_exists('readline') && defined('STDIN') && is_resource(STDIN) &&
            !stream_get_meta_data(STDIN)['unread_bytes'] && $this->hasTerminalInput() &&
            defined('STDOUT') && stream_isatty(STDOUT) &&
            $this->stream instanceof Stream &&
            ($this->stream->getResource() === STDOUT || $this->stream->getStream() === Stream::STDOUT) &&
            ($this->input === null || !$this->input->getMetadata('unread_bytes'))) {
            $line = readline("$message: ");
            if ($line === false) {
                throw new InputExhaustedException();
            }
            return $line;
        }

        $this->write("$message: ", false);
        return $this->readInputLine();
    }

    /**
     * Ask for a line of input.
     */
    public function ask(string $message): string
    {
        return $this->readline($message);
    }

    /**
     * Write a line of output.
     */
    public function line(string $message = '', bool $break = true): void
    {
        $this->write($message, $break);
    }

    /**
     * Display a message
     *
     * @param string $message
     * @param bool $getLine Stop and get line
     * @return string|false
     */
    public function message(string $message, bool $getLine = false): string|false
    {
        if ($getLine) {
            return $this->ask($message);
        }
        $this->line($message);
        return false;
    }

    /**
     * Display a title (bold message)
     *
     * @param string $message
     * @param bool $break Add new line
     * @return void
     */
    public function title(string $message, bool $break = true): void
    {
        $this->write($this->getAnsi()->bold($message), $break);
    }

    /**
     * Display an approval message
     *
     * @param string $message
     * @param bool $break Add new line
     * @return string|false
     * @deprecated Use success() to display a success message.
     */
    public function approve(string $message, bool $break = true): string|false
    {
        $this->write($this->getAnsi()->green($message), $break);
        return false;
    }

    /**
     * Display a success message.
     */
    public function success(string $message, bool $break = true): void
    {
        $this->approve($message, $break);
    }

    /**
     * Display a status message
     *
     * @param string $message
     * @param bool $break Add new line
     * @return string|false
     * @deprecated Use status() to display a status message.
     */
    public function statusMsg(string $message, bool $break = true): string|false
    {
        $this->write($this->getAnsi()->blue($message), $break);
        return false;
    }

    /**
     * Display a status message.
     */
    public function status(string $message, bool $break = true): void
    {
        $this->statusMsg($message, $break);
    }

    /**
     * Display a warning message.
     */
    public function warning(string $message, bool $break = true): void
    {
        $this->write($this->getAnsi()->yellow($message), $break);
    }

    /**
     * Display a error message
     *
     * @param string $message
     * @param bool $break Add new line
     * @return string|false
     */
    public function error(string $message, bool $break = true): string|false
    {
        $this->write($this->getAnsi()->red($message), $break);
        return false;
    }

    /**
     * Prompt for a comma-separated list
     *
     * @param string $message
     * @return array
     */
    public function list(string $message): array
    {
        $line = (string)$this->message("$message (comma separate)", true);
        return array_map("trim", explode(",", $line));
    }

    /**
     * Display an interactive prompt with multiple options
     * If interactive prompt is not supported, use "inputSelect"
     *
     * @param string $message
     * @param array $items
     * @return int|string
     * @throws Exception
     */
    public function select(string $message, array $items): int|string
    {
        if ($this->stty->hasSttySupport()) {
            $command = new Navigation($this);
            $command->setHelperText($command::HELPER_TEXT);
            $command->navigation($message, $items, function (int $index, array $items) {
                $this->showMenu($index, $items);
            });
            return $command->getValue();
        }
        return $this->inputSelect($message, $items);
    }

    /**
     * Display a non-interactive prompt with multiple options
     *
     * @param string $message
     * @param array $choices
     * @return int|string
     */
    public function inputSelect(string $message, array $choices): int|string
    {
        if (count($choices) === 0) {
            throw new InvalidArgumentException("You cannot input an empty array!", 1);
        }

        $keys = array_keys($choices);
        $length = count($choices);
        while (true) {
            $int = 1;
            $this->message($this->getAnsi()->bold($message . " (1-$length)"));
            foreach ($choices as $value) {
                $this->message($this->getAnsi()->style(["blue", "bold"], "$int:") . " $value");
                $int++;
            }
            $line = (int)$this->message("Input your answer", true);
            if ($line > 0 && $line <= $length) {
                return $keys[$line - 1];
            }
        }
    }

    /**
     * Interactive prompt, choose between yes or no
     *
     * @param string $message
     * @return int|string
     * @throws Exception
     */
    public function toggle(string $message): int|string
    {
        if ($this->stty->hasSttySupport()) {
            $items = [1 => "Yes", 0 => "No"];
            $command = new Navigation($this);
            $command->setHelperText(Navigation::HELPER_TEXT);
            $command->navigation($message, $items, function (int $index, array $items) {
                $this->showMenu($index, $items);
            });
            return $command->getValue();
        }
        return $this->inputToggle($message);
    }

    /**
     * Non-interactive prompt, choose between yes or no
     *
     * @param string $message
     * @return int|string
     * @throws Exception
     */
    public function inputToggle(string $message): int|string
    {
        do {
            $this->message($this->getAnsi()->bold($message));
            $line = strtolower((string)$this->message("Type 'yes' or 'no'", true));
        } while ($line !== "yes" && $line !== "no");
        return (int)($line === "yes");
    }

    /**
     * Read a line without echoing terminal input.
     *
     * @param string $message
     * @return string
     */
    public function mask(string $message): string
    {
        if (!$this->hasTerminalInput()) {
            if ($this->isUnverifiedTerminalInput()) {
                throw new PromptException('Masked input requires the terminal on standard input.');
            }
            return $this->readMaskedLine($message);
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return (new WindowsPasswordReader())->read(
                fn () => $this->write("$message (masked input): ", false),
                fn () => $this->write('')
            );
        }

        // Read Ctrl+C as a byte so that PHP builds without pcntl restore the terminal.
        return $this->getStty()->withTerminalMode(
            fn (): string => $this->readMaskedLine($message, terminal: true),
            '-echo', '-echonl', '-icanon', '-isig', '-iexten', '-ixon',
            '-igncr', '-inlcr', 'icrnl', 'min', '1', 'time', '0'
        );
    }

    /**
     * Display a confirmation prompt
     *
     * @param string $message
     * @return bool
     */
    public function confirm(string $message): bool
    {
        do {
            $this->message($this->getAnsi()->style(["yellow", "bold"], $message));
            $line = trim(strtolower((string)$this->message("Type 'yes' to continue and 'no' to abort'", true)));
        } while ($line !== "yes" && $line !== "no");
        return $line === "yes";
    }

    /**
     * Create a progress bar
     *
     * @param int $expectedRows The maximum expected rows
     * @param int $maxLength The maximum bar length
     * @param int|callable|null $sleep int for sleep in milliseconds (3000 ms = 1 second) or callback with returned int for sleep in milliseconds
     * @return void
     */
    public function progress(int $expectedRows, int $maxLength = 100, null|int|callable $sleep = null): void
    {
        $i = 0;
        $char = "-";
        $ratio = ($maxLength > $expectedRows) ? $expectedRows / $maxLength : $maxLength / $expectedRows;
        $length = ($maxLength - 0.5) * $ratio;
        $inc = round($ratio, 4);
        while ($i < $length) {
            if (is_callable($sleep)) {
                $sleep = $sleep($i, $length);
            }
            if (is_int($sleep) && $sleep >= 0) {
                usleep($sleep * 1000);
            }
            $this->stream->write($this->progAppear($char, $i, $length));
            $i += $inc;
        }
        $this->stream->write("\n");
    }

    private function standardInputIsTerminal(): bool
    {
        if (!defined('STDIN') || !is_resource(STDIN)) {
            return false;
        }
        if (!stream_get_meta_data(STDIN)['unread_bytes']) {
            return stream_isatty(STDIN);
        }

        // Older PHP versions can disturb buffered input when casting a stream for stream_isatty().
        $probe = new Stream(Stream::STDIN, 'rb');
        try {
            return stream_isatty($probe->getResource());
        } finally {
            $probe->close();
        }
    }

    private function isUnverifiedTerminalInput(): bool
    {
        if ($this->input === null) {
            return false;
        }
        $uri = $this->input->getMetadata('uri');
        if ($uri === Stream::STDIN || $uri === 'php://fd/0') {
            return $this->standardInputIsTerminal();
        }
        if ($this->input instanceof Stream) {
            $resource = $this->input->getResource();
            if (!is_resource($resource)) {
                return false;
            }
            if ($this->input->getMetadata('unread_bytes')) {
                // Avoid casting an input with pending bytes. TTYs are character devices.
                $stat = fstat($resource);
                return $stat === false || ($stat['mode'] & 0170000) === 0020000;
            }
            return stream_isatty($resource);
        }
        return is_string($uri) && preg_match('~^(?:/dev/(?:tty[^/]*|pts/[0-9]+)|CONIN\$)$~iD', $uri) === 1;
    }

    private function readInputLine(bool $maskedTerminal = false): string
    {
        $input = $this->getInput();
        $line = '';
        while (true) {
            // A PSR stream can be non-seekable. Stop at the line break without consuming the next answer.
            $byte = $input->read(1);
            if ($byte === '') {
                if (!$input->eof()) {
                    throw new PromptException('The input stream did not return any data.');
                }
                break;
            }
            if ($byte === "\n") {
                return str_ends_with($line, "\r") ? substr($line, 0, -1) : $line;
            }
            if ($maskedTerminal) {
                switch ($byte) {
                    case "\x03":
                        throw new InputInterruptedException();
                    case "\x04":
                        break 2;
                    case "\x08":
                    case "\x7f":
                        $line = $this->eraseLastCharacter($line);
                        continue 2;
                    case "\x15":
                        $line = '';
                        continue 2;
                }
            }
            $line .= $byte;
        }
        if ($line === '') {
            throw new InputExhaustedException();
        }
        return $line;
    }

    private function eraseLastCharacter(string $line): string
    {
        $index = strlen($line) - 1;
        // Include the leading byte when erasing a UTF-8 character.
        while ($index > 0 && (ord($line[$index]) & 0xc0) === 0x80) {
            $index--;
        }
        return substr($line, 0, max(0, $index));
    }

    private function readMaskedLine(string $message, bool $terminal = false): string
    {
        $this->write("$message (masked input): ", false);
        try {
            return $this->readInputLine($terminal);
        } finally {
            $this->write('');
        }
    }

    /**
     * Progress appearance
     *
     * @param string $char
     * @param float $i
     * @param float $length
     * @return string
     */
    private function progAppear(string $char, float $i, float $length): string
    {
        $dot = $this->getAnsi()->red($char);
        if ($i > ($length * 0.7)) {
            $dot = $this->getAnsi()->green($char);
        } elseif ($i > ($length * 0.3)) {
            $dot = $this->getAnsi()->yellow($char);
        }
        return $this->getAnsi()->bold($dot);
    }

    /**
     * Show interactive menu
     *
     * @param int $selIndex
     * @param array $items
     * @return void
     * @throws Exception
     */
    protected function showMenu(int $selIndex, array $items): void
    {
        foreach ($items as $index => $item) {
            if ($index === $selIndex) {
                $this->stream->write("[" . $this->ansi->style(["blue"], $this->ansi->checkbox()) . "] " . $this->ansi->selectedItem((string)$item) . "\n");
            } else {
                $this->stream->write("[ ] $item\n");
            }
        }
    }

    /**
     * Stream write
     *
     * @param string $message
     * @param bool $break
     * @return void
     */
    protected function write(string $message, bool $break = true): void
    {
        $this->stream->write($message);
        if ($break) {
            $this->stream->write("\n");
        }
    }
}
