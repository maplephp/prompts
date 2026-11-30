<?php

declare(strict_types=1);

use MaplePHP\Http\Stream;
use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Exceptions\InputExhaustedException;
use MaplePHP\Prompts\Navigation;
use MaplePHP\Unitary\Config\TestConfig;
use MaplePHP\Unitary\TestCase;

function promptsNavigationCommands(string $answers): Command
{
    $input = new Stream('php://memory');
    $input->write($answers);
    $input->rewind();
    return new Command(stream: new Stream('php://memory'), input: $input);
}

group('Single selection validates numbered input and direct navigation preserves keys and callbacks', static function (TestCase $case) {
    $command = promptsNavigationCommands("1.9\n2xyz\n 2 \nno\n2\n1\n");
    $items = [40 => 'First', 'second' => 'Second'];
    $navigation = new Navigation($command);
    $renders = [];
    $render = static function (int $index, array $labels) use (&$renders, $navigation): void {
        $navigation->clearLines(2);
        $renders[] = [$index, $labels];
    };

    $case->expect($command->select('Numbered', $items) === 'second')->isTrue()->validate();
    $case->expect($command->toggle('Toggle') === 0)->isTrue()->validate();
    $navigation->navigate(message: 'Choose', items: $items, call: $render);
    $case->expect($navigation->getValue() === 'second' && $navigation->getItem() === 'Second')->isTrue()->validate();
    $navigation->navigation(message: 'Choose again', items: ['start' => 'New'], call: $render);
    $case->expect($navigation->getValue() === 'start' && $navigation->getItem() === 'New')->isTrue()->validate();
    $case->expect($renders === [[0, ['First', 'Second']], [1, ['First', 'Second']], [0, ['New']]])->isTrue()->validate();
    $case->expect(!str_contains((string)$command->getStream(), "\033[2K"))->isTrue()->validate();
    $case->expect(fn () => $navigation->navigate('Empty', [], $render))->isThrowable(InvalidArgumentException::class)->validate();
    $case->expect(fn () => $navigation->navigate('EOF', $items, $render))->isThrowable(InputExhaustedException::class)->validate();

    $legacy = new class ($command) extends Navigation {
        public function navigation(string $message, array $items, callable $call): void
        {
            $call($message, $items);
        }
    };
    $received = [];
    $legacy->navigate(message: 'Legacy', items: $items, call: static function (...$args) use (&$received): void {
        $received = $args;
    });
    $case->expect($received === ['Legacy', $items])->isTrue()->validate();
});

group('Numbered multi-select retries entire invalid lines and returns unique original keys in order', static function (TestCase $case) {
    $command = promptsNavigationCommands("3, 0\n2,\n1x,3\n 3, 1, 3 \n\nnone\n2\n");
    $items = [40 => 'First', 'second' => 'Second', 2 => 'Third'];
    $case->expect($command->multiSelect(message: 'Choose', items: $items, defaults: ['second']) === [40, 2])
        ->isTrue()->validate();
    $case->expect($command->multiSelect('Defaults', $items, [2, 40, 2]) === [40, 2])->isTrue()->validate();
    $case->expect($command->multiSelect('Clear defaults', $items, ['second']) === [])->isTrue()->validate();
    $case->expect($command->multiSelect('Replace defaults', $items, [40]) === ['second'])->isTrue()->validate();
    $case->expect(fn () => $command->multiSelect('Exhausted', $items))->isThrowable(InputExhaustedException::class)->validate();
    $case->expect(fn () => $command->multiSelect('Empty', []))->isThrowable(InvalidArgumentException::class)->validate();
    foreach ([['missing'], ['40'], [null]] as $invalid) {
        $case->expect(fn () => $command->multiSelect('Invalid default', $items, $invalid))
            ->isThrowable(InvalidArgumentException::class)->validate();
    }
});

group('Progress uses the bar width for frame count and retains the callback scale', static function (TestCase $case) {
    foreach ([[1, 100], [5, 5], [PHP_INT_MAX, 3]] as [$rows, $width]) {
        $command = promptsNavigationCommands('');
        $command->getAnsi()->disableAnsi(true);
        $frames = [];
        $command->progress(expectedRows: $rows, maxLength: $width, sleep: static function ($i, $length) use (&$frames): int {
            $frames[] = [$i, $length];
            return 0;
        });
        $ratio = (float)(min($rows, $width) / max($rows, $width));
        $total = ($width - 0.5) * $ratio;
        $case->expect((string)$command->getStream())->isEqualTo(str_repeat('-', $width) . "\n")->validate();
        $case->expect(count($frames) === $width && $frames[0] === [0, $total] &&
            $frames[$width - 1] === [($width - 1) * $ratio, $total])->isTrue()->validate();
    }
    $command = promptsNavigationCommands('');
    $unexpected = static function (): never {
        throw new LogicException('An empty progress bar cannot render a frame');
    };
    $command->progress(0, 100, $unexpected);
    $command->progress(1, 0, $unexpected);
    $command->progress(0, 0, $unexpected);
    $case->expect((string)$command->getStream())->isEqualTo("\n\n\n")->validate();
    $case->expect(fn () => $command->progress(-1, 5))->isThrowable(InvalidArgumentException::class)->validate();
    $case->expect(fn () => $command->progress(1, -5))->isThrowable(InvalidArgumentException::class)->validate();
});

group('Redirected standard input exhausts without entering terminal navigation', static function (TestCase $case) {
    $code = <<<'PHP'
        require 'vendor/autoload.php';
        $command = new \MaplePHP\Prompts\Command();
        $command->getAnsi()->disableAnsi(true);
        $items = [20 => 'First', 'second' => 'Second'];
        if ($command->select('Single', $items) !== 'second') {
            exit(1);
        }
        try {
            $command->multiSelect('Multiple', $items);
        } catch (\MaplePHP\Prompts\Exceptions\InputExhaustedException) {
            exit(0);
        }
        exit(2);
        PHP;
    $process = proc_open([PHP_BINARY, '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run the redirected selection fixture');
    }
    fwrite($pipes[0], "2\n");
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $case->expect(proc_close($process) === 0 && $stderr === '')->isTrue()->validate($stderr);
    $case->expect(str_contains($stdout, "Single (1-2)\n1: First\n2: Second\n") &&
        str_contains($stdout, "Multiple\n1: [ ] First\n2: [ ] Second\n") && !str_contains($stdout, "\033"))
        ->isTrue()->validate($stdout);
});

$pty = TestConfig::make('A Unix pseudo-terminal restores exact state after selection, Ctrl+C, Ctrl+D and callback errors')
    ->withSkip(!in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) || !function_exists('exec'));
group($pty, static function (TestCase $case) {
    $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('TERM=xterm-256color');
        exec('stty -echo icanon isig');
        $terminalState = static function (): string {
            $state = exec('stty -g');
            if (PHP_OS_FAMILY !== 'Darwin') {
                return $state;
            }
            // Darwin sets PENDIN on canonical-mode transitions until the next kernel read.
            return preg_replace_callback('/lflag=([0-9a-f]+)/', static function (array $match): string {
                return 'lflag=' . dechex(hexdec($match[1]) & ~0x20000000);
            }, $state);
        };
        $before = $terminalState();
        $verify = static function (bool $result) use ($before, $terminalState): void {
            if (!$result) {
                throw new RuntimeException('Unexpected selection');
            }
            $after = $terminalState();
            if ($after !== $before) {
                throw new RuntimeException("Unrestored terminal mode\nBefore: $before\nAfter:  $after");
            }
        };
        $command = new \MaplePHP\Prompts\Command();
        $items = [29 => 'First', 'middle' => 'Middle', 7 => 'Last'];
        $nav = new \MaplePHP\Prompts\Navigation($command);
        $render = static function (int $index, array $labels) use ($command, $before, $terminalState): void {
            if ($terminalState() === $before) {
                throw new RuntimeException('Navigation did not configure the terminal');
            }
            foreach ($labels as $position => $label) {
                $command->line($index === $position ? "[x] $label" : "[ ] $label");
            }
        };

        $nav->navigate('First session', $items, $render);
        $verify($nav->getValue() === 'middle');
        $nav->navigate('Second session', $items, $render);
        $verify($nav->getValue() === 7);
        $nav->setAcceptKey("\033");
        $nav->navigation('Escape session', $items, $render);
        $verify($nav->getValue() === 'middle');
        $nav->setAcceptKey('x');
        $nav->navigate('Custom session', $items, $render);
        $verify($nav->getValue() === 29);

        $verify($command->multiSelect('Multiple session', $items, ['middle']) === [29, 7]);
        $verify($command->toggle('Toggle session') === 0);

        try {
            $command->select('Interrupt session', $items);
            throw new RuntimeException('Ctrl+C did not interrupt selection');
        } catch (\MaplePHP\Prompts\Exceptions\InputInterruptedException) {
            $verify(true);
        }
        try {
            $command->select('EOF session', $items);
            throw new RuntimeException('Ctrl+D did not exhaust selection');
        } catch (\MaplePHP\Prompts\Exceptions\InputExhaustedException) {
            $verify(true);
        }
        $failure = new LogicException('Renderer failed');
        try {
            $nav->navigate('Throwing session', $items, static function () use ($failure): never {
                throw $failure;
            });
            throw new RuntimeException('Renderer did not run');
        } catch (LogicException $exception) {
            $verify($exception === $failure);
        }

        $memory = new \MaplePHP\Http\Stream('php://memory');
        $copy = $command->withStream($memory);
        $command->line('Redirected output session');
        $verify($copy->select('Numbered fallback', $items) === 'middle');
        $verify(str_contains((string)$memory, '(1-3)') && !str_contains((string)$memory, "\033[2K"));

        $injected = new \MaplePHP\Http\Stream('php://memory');
        $injected->write("3\n");
        $injected->rewind();
        $verify((new \MaplePHP\Prompts\Command(input: $injected))->select('Injected input', $items) === 7);

        $commandWithoutCursor = new \MaplePHP\Prompts\Command();
        $commandWithoutCursor->getAnsi()->disableAnsi(true);
        $verify($commandWithoutCursor->toggle('Plain session') === 0);
        echo "Completed\n";
        PHP;
    $process = proc_open([PHP_BINARY, '-r', $code], [['pty'], ['redirect', 0], ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not open the Unix pseudo-terminal');
    }

    $answers = [
        ['First session', ["\033", '[', 'B', "\r\n"]],
        ['Second session', ["\033[B\033OB\n"]],
        ['Escape session', ["\033", '[', 'B', "\033"]],
        ['Custom session', ["\r", 'x']],
        ['Multiple session', ["\033[A \033[B \033[B\033[B \r"]],
        ['Toggle session', ["\033[B\n"]],
        ['Interrupt session', ["\033[", "\x03"]],
        ['EOF session', ["\x04"]],
        ['Redirected output session', ["2\n"]],
        ['Plain session', ["no\n"]],
    ];
    $terminal = $pipes[0];
    stream_set_blocking($terminal, false);
    $output = '';
    $deadline = microtime(true) + 8;
    try {
        do {
            $output .= (string)@stream_get_contents($terminal);
            if ($answers !== [] && str_contains($output, $answers[0][0])) {
                [, $chunks] = array_shift($answers);
                foreach ($chunks as $chunk) {
                    fwrite($terminal, $chunk);
                    usleep(12000);
                }
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                $output .= (string)@stream_get_contents($terminal);
                break;
            }
            usleep(5000);
        } while (microtime(true) < $deadline);
    } finally {
        if ($status['running'] ?? true) {
            proc_terminate($process, 9);
        }
        fclose($terminal);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        proc_close($process);
    }
    $case->expect(($status['exitcode'] ?? -1) === 0 && $errors === '')->isTrue()->validate($output . $errors);
    $case->expect($answers === [] && str_contains($output, 'Completed') && str_contains($output, "\033[2K"))
        ->isTrue()->validate($output);
});
