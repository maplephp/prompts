<?php

declare(strict_types=1);

use MaplePHP\Http\Stream;
use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Exceptions\InputExhaustedException;
use MaplePHP\Prompts\Exceptions\PromptException;
use MaplePHP\Prompts\Prompt;
use MaplePHP\Unitary\TestCase;
use Psr\Http\Message\StreamInterface;

final class PromptsPsrInput implements StreamInterface
{
    private int $offset = 0;

    public function __construct(private string $data, private bool $blocked = false)
    {
    }

    public function __toString(): string
    {
        return '';
    }

    public function close(): void
    {
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->offset;
    }

    public function eof(): bool
    {
        return !$this->blocked && $this->offset === strlen($this->data);
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('The input stream is not seekable');
    }

    public function rewind(): void
    {
        throw new RuntimeException('The input stream is not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('The input stream is not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        if ($this->blocked) {
            return '';
        }
        $chunk = substr($this->data, $this->offset, $length);
        $this->offset += strlen($chunk);
        return $chunk;
    }

    public function getContents(): string
    {
        throw new RuntimeException('The test requires incremental reads');
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }
}

group('Command reads a generic PSR input separately from write-only output', static function (TestCase $case) {
    $path = tempnam(sys_get_temp_dir(), 'prompts-output-');
    $output = new Stream($path, 'wb');
    try {
        $input = new PromptsPsrInput("\r\n0\n  two spaces \t\r\nfinal\r");
        $command = new Command(stream: $output, input: $input);
        $command->getAnsi()->disableAnsi(true);
        $case->expect($command->getInput() === $input && !$output->isReadable())->isTrue()->validate();
        $case->expect($command->ask(message: 'Blank') === '')->isTrue()->validate();
        $case->expect($command->message(message: 'Zero', getLine: true) === '0')->isTrue()->validate();
        $case->expect($command->readline(message: 'Whitespace') === "  two spaces \t")->isTrue()->validate();
        $copy = $command->withStream(new Stream('php://memory'));
        $case->expect($copy->getInput() === $input && $copy->ask('Final') === "final\r")->isTrue()->validate();
        $case->expect(fn () => $command->ask('Exhausted'))->isThrowable(InputExhaustedException::class)->validate();
        $command->line('!');
        $command->line();
        $command->success(message: 'Success', break: false);
        $command->status(message: ' Status');
        $command->warning(message: 'Warning');
    } finally {
        $output->close();
        $written = file_get_contents($path);
        unlink($path);
    }
    $case->expect($written)->isEqualTo("Blank: Zero: Whitespace: Exhausted: !\n\nSuccess Status\nWarning\n")->validate();
});

group('Command line fallbacks retry and stop when input is exhausted', static function (TestCase $case) {
    $output = new Stream('php://memory');
    $command = new Command(stream: $output, input: new PromptsPsrInput(str_repeat("invalid\n", 10000) . "no\n"));
    $command->getAnsi()->disableAnsi(true);
    $case->expect($command->inputToggle('Toggle') === 0)->isTrue()->validate();

    foreach ([
        static fn (Command $command) => $command->confirm('Confirm'),
        static fn (Command $command) => $command->inputSelect('Choose', ['key' => 'Option']),
        static fn (Command $command) => $command->list('List'),
    ] as $read) {
        $empty = new Command(stream: $output, input: new PromptsPsrInput(''));
        $case->expect(fn () => $read($empty))->isThrowable(InputExhaustedException::class)->validate();
    }
    $blocked = new Command(stream: $output, input: new PromptsPsrInput('', blocked: true));
    $case->expect(fn () => $blocked->ask('Blocked'))->isThrowable(PromptException::class)->validate();
});

group('Command capability checks handle closed and detached native streams', static function (TestCase $case) {
    $resource = fopen('php://memory', 'r+');
    $input = new Stream($resource);
    $output = new Stream('php://memory');
    $command = new Command(stream: $output, input: $input);

    fclose($resource);
    $output->detach();
    $case->expect($command->inputIsReady(0))->isFalse()->validate();
    $case->expect($command->hasTerminalInput())->isFalse()->validate();
    $case->expect($command->hasCursorOutput())->isFalse()->validate();
});

group('Command success and status retain legacy subclass overrides', static function (TestCase $case) {
    $output = new Stream('php://memory');
    $command = new class ($output) extends Command {
        public function approve(string $message, bool $break = true): string|false
        {
            $this->line("Approved $message", $break);
            return false;
        }

        public function statusMsg(string $message, bool $break = true): string|false
        {
            $this->line("Status $message", $break);
            return false;
        }
    };
    $command->success(message: 'result', break: false);
    $command->status(message: 'ready');
    $case->expect((string)$output)->isEqualTo("Approved resultStatus ready\n")->validate();
});

group('Masked input preserves whitespace and keeps passwords out of output', static function (TestCase $case) {
    $output = new Stream('php://memory');
    $command = new Command(stream: $output, input: new PromptsPsrInput("  secret \\ \t\r\n\n"));
    $prompt = new Prompt(command: $command);
    $case->expect($command->mask('Password') === "  secret \\ \t")->isTrue()->validate();
    $case->expect($prompt->promptLine([
        'type' => 'password',
        'message' => 'Use default',
        'default' => 'default secret',
    ]) === 'default secret')->isTrue()->validate();
    $case->expect(fn () => $command->mask('Exhausted'))->isThrowable(InputExhaustedException::class)->validate();
    $case->expect((string)$output)
        ->isEqualTo("Password (masked input): \nUse default (masked input): \nExhausted (masked input): \n")->validate();
});

group('Nested prompts consume the same input and propagate aborts', static function (TestCase $case) {
    $row = ['type' => 'continue', 'items' => [
        'first' => ['message' => 'First'],
        'confirm' => ['type' => 'confirm', 'message' => 'Confirm'],
    ]];
    $data = ['nested' => $row, 'last' => ['message' => 'Last']];

    $output = new Stream('php://memory');
    $command = new Command(stream: $output, input: new PromptsPsrInput("inside\nyes\n0"));
    $command->getAnsi()->disableAnsi(true);
    $prompt = (new Prompt($command))->disableHeaderInfo(true);
    $case->expect($prompt->set($data)->prompt() === [
        'nested' => ['first' => 'inside', 'confirm' => 1],
        'last' => '0',
    ])->isTrue()->validate();
    $case->expect((string)$output)
        ->isEqualTo("First: Confirm\nType 'yes' to continue and 'no' to abort': Last: ")->validate();

    foreach (["inside\nno\n", "inside\n"] as $answers) {
        $output = new Stream('php://memory');
        $prompt = (new Prompt(new Command(stream: $output, input: new PromptsPsrInput($answers))))
            ->disableHeaderInfo(true);
        $case->expect($prompt->set($data)->prompt())->isFalse()->validate();
        $case->expect(str_contains((string)$output, 'Last: '))->isFalse()->validate();
    }

    $prompt = new Prompt(new Command(stream: new Stream('php://memory'), input: new PromptsPsrInput('')));
    $case->expect(fn () => $prompt->promptLine($row))->isThrowable(InputExhaustedException::class)->validate();
    $case->expect(fn () => $prompt->promptLine(['message' => 'Default', 'default' => 'unused']))
        ->isThrowable(InputExhaustedException::class)->validate();
});

group('Commands share real stdin when switching output streams', static function (TestCase $case) {
    $code = <<<'PHP'
        require 'vendor/autoload.php';

        $command = new \MaplePHP\Prompts\Command();
        $output = new \MaplePHP\Http\Stream('php://memory');
        $copy = $command->withStream($output);
        if ($command->ask('First') !== '0' ||
            $copy->ask('Second') !== 'second' ||
            $command->mask('Masked') !== "  private\t" ||
            (string)$output !== 'Second: ') {
            exit(1);
        }
        try {
            $copy->ask('Exhausted');
        } catch (\MaplePHP\Prompts\Exceptions\InputExhaustedException) {
            fclose(STDIN);
            exit((int)($copy->hasTerminalInput() || $copy->inputIsReady(0)));
        }
        exit(1);
        PHP;
    $process = proc_open([PHP_BINARY, '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run the stdin fixture');
    }
    fwrite($pipes[0], "0\r\nsecond\n  private\t");
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $case->expect(proc_close($process) === 0)->isTrue()->validate($stderr);
    $case->expect($stdout)->isEqualTo("First: Masked (masked input): \n")->validate();
    $case->expect($stderr === '')->isTrue()->validate();
});
