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
 * @api
 */
class Command
{
    private StreamInterface $stream;
    private ?StreamInterface $input;
    /** @var object{byte: string} Shared by copies that use the same input. */
    private object $inputLookahead;
    private SttyWrapper $stty;
    private Ansi $ansi;

    public function __construct(
        StreamInterface|ResponseInterface|null $stream = null,
        ?StreamInterface $input = null
    ) {
        $stream = ($stream instanceof ResponseInterface) ? $stream->getBody() : $stream;
        $this->stream = $stream ?? new Stream(Stream::STDOUT);
        $this->input = $input;
        $this->inputLookahead = (object)['byte' => ''];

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

    /** @internal Read one byte from the input shared by line and key readers. */
    public function readInputByte(): string
    {
        $byte = $this->inputLookahead->byte;
        if ($byte !== '') {
            $this->inputLookahead->byte = '';
            return $byte;
        }
        return $this->getInput()->read(1);
    }

    /** @internal Whether native input has a byte ready within the given microseconds. */
    public function inputIsReady(int $microseconds): bool
    {
        if ($this->inputLookahead->byte !== '') {
            return true;
        }
        $input = $this->getInput();
        $resource = $input instanceof Stream ? $this->nativeResource($input) : null;
        if ($input instanceof Stream && $resource === null) {
            return false;
        }
        if ($this->hasUnreadBytes($input->getMetadata('unread_bytes'))) {
            return true;
        }
        if (!function_exists('stream_select') || $resource === null) {
            return false;
        }
        $read = [$resource];
        $write = $except = null;
        return stream_select($read, $write, $except, 0, $microseconds) === 1;
    }

    /** @internal Consume the LF in a terminal CRLF while retaining unrelated input. */
    public function finishInputEnter(): void
    {
        if ($this->inputIsReady(0)) {
            $byte = $this->readInputByte();
            if ($byte !== "\n") {
                $this->inputLookahead->byte = $byte;
            }
        }
    }

    /**
     * Whether the input uses the process's terminal on standard input.
     */
    public function hasTerminalInput(): bool
    {
        $stdin = $this->standardInputResource();
        if ($stdin === null) {
            return false;
        }
        if ($this->input !== null) {
            if (!$this->input instanceof Stream || ($resource = $this->nativeResource($this->input)) === null) {
                return false;
            }
            if ($resource !== $stdin && $this->input->getStream() !== Stream::STDIN) {
                return false;
            }
        }
        return $this->standardInputIsTerminal($stdin);
    }

    /**
     * Whether this command can write cursor controls to its output terminal.
     */
    public function hasCursorOutput(): bool
    {
        $output = $this->getStream();
        if (!$this->getAnsi()->isSupported() || !$output instanceof Stream) {
            return false;
        }
        $resource = $this->nativeResource($output);
        return $resource !== null && stream_isatty($resource);
    }

    /**
     * Whether cursor-based navigation can use this command's input and output.
     */
    public function supportsNavigation(): bool
    {
        return $this->hasCursorOutput() && $this->hasTerminalInput() && $this->getStty()->hasSttySupport();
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
        $stdin = $this->standardInputResource();
        /** @var resource|closed-resource|null $stdout The CLI handle can have been closed. */
        $stdout = defined('STDOUT') ? STDOUT : null;
        if (function_exists('readline') && $this->hasCursorOutput() && $stdin !== null &&
            $this->inputLookahead->byte === '' && !$this->hasUnreadBytes(stream_get_meta_data($stdin)['unread_bytes']) &&
            $this->hasTerminalInput() && is_resource($stdout) && stream_isatty($stdout) &&
            $this->stream instanceof Stream &&
            ($this->stream->getResource() === $stdout || $this->stream->getStream() === Stream::STDOUT) &&
            ($this->input === null || !$this->hasUnreadBytes($this->input->getMetadata('unread_bytes')))) {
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
     * Ask until a checked rule map or a trusted callable accepts the input.
     * A callable receives the answer as a string and returns true to accept or false to retry.
     *
     * @throws InvalidArgumentException For an invalid rule map or a callable returning a non-boolean.
     * @throws InputExhaustedException If input ends before an answer is accepted.
     */
    public function askValidated(string $message, array|callable $validator, string $error = 'Please try again.'): string
    {
        $validate = InputValidator::prepare($validator);
        while (true) {
            $answer = $this->ask($message);
            if ($validate($answer)) {
                return $answer;
            }
            $this->error($error);
        }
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
     * @api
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
        // Keep dispatching to existing overrides of approve().
        /** @psalm-suppress DeprecatedMethod */
        $this->approve($message, $break);
    }

    /**
     * Display a status message
     *
     * @param string $message
     * @param bool $break Add new line
     * @return string|false
     * @deprecated Use status() to display a status message.
     * @api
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
        // Keep dispatching to existing overrides of statusMsg().
        /** @psalm-suppress DeprecatedMethod */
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
        if ($this->supportsNavigation()) {
            return $this->selectMenu($message, $items);
        }
        return $this->inputSelect($message, $items);
    }

    /**
     * Filter choices by a case-insensitive substring and return the original choice key.
     *
     * Type to filter on a terminal. Other streams read a filter line, then a choice number.
     *
     * @param array<int|string, string> $items Printable single-line UTF-8 labels.
     * @throws InvalidArgumentException If the choices are empty or a label is invalid.
     */
    public function selectWithSearch(string $message, array $items): int|string
    {
        $items = SearchSelection::checkItems($items);
        if ($this->supportsNavigation()) {
            [$rows, $columns] = $this->getStty()->terminalSize();
            if ($rows >= 3 && $columns >= 6) {
                return (new Navigation($this))->navigateSearch(
                    $message,
                    $items,
                    $rows,
                    $columns,
                    fn (int $index, array $labels) => $this->showMenu($index, $labels)
                );
            }
        }
        while (true) {
            $matches = SearchSelection::filter($items, $this->ask("$message (filter, or leave blank for all)"));
            if ($matches !== []) {
                return $this->inputSelect($message, $matches);
            }
            $this->line('No matches.');
        }
    }

    /**
     * Select zero or more items. The original keys are returned in declaration order.
     *
     * On a terminal, use Up/Down to move, Space to toggle and Enter to accept.
     * Other streams accept comma-separated positions starting at 1. An empty
     * line keeps the defaults and `none` clears them.
     *
     * @param array<int|string, mixed> $items
     * @param array<int|string> $defaults Original keys selected initially.
     * @return list<int|string>
     */
    public function multiSelect(string $message, array $items, array $defaults = []): array
    {
        return (new Navigation($this))->navigateMultiple($message, $items, $defaults);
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
            $line = trim((string)$this->message("Input your answer", true));
            $position = (int)$line;
            if (preg_match('/\A[0-9]+\z/', $line) && $position > 0 && $position <= $length) {
                return $keys[$position - 1];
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
        if ($this->supportsNavigation()) {
            return $this->selectMenu($message, [1 => "Yes", 0 => "No"]);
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
     * Show progress as the caller completes work. Terminal output updates the current line.
     * Other streams receive a single completed/total summary when the bar finishes.
     *
     * @throws InvalidArgumentException For a negative total or nonpositive width.
     */
    public function progressBar(int $total, int $width = 40): ProgressBar
    {
        return new ProgressBar($this, $total, $width);
    }

    /**
     * Create a progress bar
     *
     * With positive dimensions, each frame renders one cell up to $maxLength.
     * The callback receives the zero-based frame scaled by the ratio of the
     * smaller dimension to the larger, and ($maxLength - 0.5) at the same scale.
     * A zero dimension produces an empty line.
     *
     * @param int $expectedRows The maximum expected rows
     * @param int $maxLength The maximum bar length
     * @param int|callable|null $sleep Sleep in milliseconds, or a per-cell callback returning the delay.
     * @return void
     */
    public function progress(int $expectedRows, int $maxLength = 100, null|int|callable $sleep = null): void
    {
        if ($expectedRows < 0 || $maxLength < 0) {
            throw new InvalidArgumentException('Progress dimensions cannot be negative.');
        }
        if ($expectedRows > 0 && $maxLength > 0) {
            // The animation uses the full bar width. Keep the callback's original scale.
            $ratio = (float)(min($expectedRows, $maxLength) / max($expectedRows, $maxLength));
            $length = ((float)$maxLength - 0.5) * $ratio;
            for ($frame = 0; $frame < $maxLength; $frame++) {
                $i = $frame === 0 ? 0 : (float)$frame * $ratio;
                $delay = is_callable($sleep) ? $sleep($i, $length) : $sleep;
                if (is_int($delay) && $delay > 0) {
                    usleep($delay * 1000);
                }
                $this->stream->write($this->progAppear('-', $i, $length));
            }
        }
        $this->stream->write("\n");
    }

    private function selectMenu(string $message, array $items): int|string
    {
        $navigation = new Navigation($this);
        $navigation->setHelperText(Navigation::HELPER_TEXT);
        $navigation->navigate($message, $items, function (int $index, array $items): void {
            $this->showMenu($index, $items);
        });
        return $navigation->getValue();
    }

    /** @return resource|null */
    private function standardInputResource()
    {
        /** @var resource|closed-resource|null $stdin The CLI handle can have been closed. */
        $stdin = defined('STDIN') ? STDIN : null;
        return is_resource($stdin) ? $stdin : null;
    }

    /** @return resource|null */
    private function nativeResource(Stream $stream)
    {
        /** @var resource|closed-resource|null $resource The underlying handle can be closed or detached. */
        $resource = $stream->getResource();
        return is_resource($resource) ? $resource : null;
    }

    private function hasUnreadBytes(mixed $unreadBytes): bool
    {
        return is_int($unreadBytes) && $unreadBytes > 0;
    }

    /** @param resource $stdin */
    private function standardInputIsTerminal($stdin): bool
    {
        if (!$this->hasUnreadBytes(stream_get_meta_data($stdin)['unread_bytes'])) {
            return stream_isatty($stdin);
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
        $input = $this->input;
        if ($input === null) {
            return false;
        }
        $resource = $input instanceof Stream ? $this->nativeResource($input) : null;
        if ($input instanceof Stream && $resource === null) {
            return false;
        }
        $uri = $input->getMetadata('uri');
        if ($uri === Stream::STDIN || $uri === 'php://fd/0') {
            $stdin = $this->standardInputResource();
            return $stdin !== null && $this->standardInputIsTerminal($stdin);
        }
        if ($resource !== null) {
            if ($this->hasUnreadBytes($input->getMetadata('unread_bytes'))) {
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
            $byte = $this->readInputByte();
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
