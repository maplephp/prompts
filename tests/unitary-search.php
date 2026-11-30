<?php

declare(strict_types=1);

use MaplePHP\Http\Stream;
use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Exceptions\InputExhaustedException;
use MaplePHP\Prompts\Prompt;
use MaplePHP\Unitary\Config\TestConfig;
use MaplePHP\Unitary\TestCase;

group('Search checks labels and stored workflow rows before prompting', static function (TestCase $case) {
    $input = new Stream('php://memory');
    $input->write("answer\n");
    $input->rewind();
    $command = new Command(new Stream('php://memory'), $input);
    $prompt = (new Prompt($command))->setTitle('Search');
    foreach ([[], [123], [null], [''], ["split\nline"], ["tab\there"], ["\033[31mred"], ["\xff"], ["\u{2028}"]] as $items) {
        $case->expect(fn () => $command->selectWithSearch('Invalid', $items))
            ->isThrowable(InvalidArgumentException::class)->validate();
    }

    foreach ([[], ['items' => []], ['items' => ["Invalid\rlabel"]]] as $fields) {
        $case->expect(fn () => $prompt->runDefinition([
            'first' => ['message' => 'First question'],
            'nested' => ['type' => 'continue', 'items' => [
                'choice' => ['type' => 'search', 'message' => 'Choose'] + $fields,
            ]],
        ]))->isThrowable(InvalidArgumentException::class)->validate();
    }
    $case->expect($input->tell() === 0 && (string)$command->getStream() === '')->isTrue()->validate();
    $case->expect(fn () => $prompt->promptLine(['type' => 'search', 'message' => 'Choose', 'items' => 'bad']))
        ->isThrowable(InvalidArgumentException::class)->validate();
});

group('Search handles long Unicode queries and reports exhaustion after no matches', static function (TestCase $case) {
    $label = str_repeat('É', 3000) . 'end';
    $query = str_repeat('é', 2500) . 'END';
    $input = new Stream('php://memory');
    $input->write("$query\n1\n" . str_repeat('z', 70000) . "\n");
    $input->rewind();
    $command = new Command(new Stream('php://memory'), $input);
    $case->expect($command->selectWithSearch('Long', [42 => $label]) === 42)->isTrue()->validate();
    $case->expect(fn () => $command->selectWithSearch('Exhausted', [42 => 'Short']))
        ->isThrowable(InputExhaustedException::class)->validate();
});

group('Piped search numbers all literal matches and preserves keys in direct and workflow prompts', static function (TestCase $case) {
    $code = <<<'PHP'
        require 'vendor/autoload.php';
        $command = new \MaplePHP\Prompts\Command();
        $command->getAnsi()->disableAnsi(true);
        $items = [5 => 'Regular label', 0 => 'Text [é].', 'duplicate' => 'Text [é].', '' => 'Empty key'];
        for ($i = 4; $i <= 10; $i++) {
            $items["key-$i"] = "Choice $i";
        }
        $row = ['type' => 'search', 'message' => 'Workflow', 'items' => $items];
        $prompt = (new \MaplePHP\Prompts\Prompt($command))->disableHeaderInfo(true);
        $results = [
            $command->selectWithSearch('Literal', $items),
            $command->selectWithSearch('All', $items),
            $prompt->set(['result' => $row + ['default' => 'unused']])->prompt(),
            $prompt->runDefinition(['result' => $row]),
            $command->ask('Next'),
        ];
        echo json_encode($results, JSON_THROW_ON_ERROR);
        PHP;
    $process = proc_open([PHP_BINARY, '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run the piped search fixture');
    }
    fwrite($pipes[0], "no results\r\n[É].\r\n2\r\n\r\n11\r\nempty key\r\n1\r\n[É].\r\n1\r\n next answer \r\n");
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $case->expect(proc_close($process) === 0 && $stderr === '')->isTrue()->validate($stderr);
    $case->expect(str_ends_with($stdout, '["duplicate","key-10",{"result":""},{"result":0}," next answer "]'))
        ->isTrue()->validate($stdout);
    $case->expect(str_contains($stdout, "No matches.\n") &&
        str_contains($stdout, "Literal (1-2)\n1: Text [é].\n2: Text [é].\n") &&
        str_contains($stdout, "11: Choice 10\n") && !str_contains($stdout, "\033"))
        ->isTrue()->validate($stdout);
});

$pty = TestConfig::make('A Unix pseudo-terminal edits and scrolls search choices and restores mode on every exit')
    ->withSkip(!in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) || !function_exists('exec'));
group($pty, static function (TestCase $case) {
    $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('TERM=xterm-256color');
        exec('stty rows 18 cols 32 -echo icanon isig istrip');
        $terminalState = static function (): string {
            $state = exec('stty -g');
            if (PHP_OS_FAMILY !== 'Darwin') {
                return $state;
            }
            // Darwin sets PENDIN until the next canonical-mode kernel read.
            return preg_replace_callback('/lflag=([0-9a-f]+)/', static function (array $match): string {
                return 'lflag=' . dechex(hexdec($match[1]) & ~0x20000000);
            }, $state);
        };
        $before = $terminalState();
        $verify = static function (bool $result) use ($before, $terminalState): void {
            $after = $terminalState();
            if (!$result || $after !== $before) {
                throw new RuntimeException("Unexpected selection or terminal mode\nBefore: $before\nAfter:  $after");
            }
        };
        $command = new \MaplePHP\Prompts\Command();
        $long = str_repeat('界', 24) . 'long-label-tail';
        $items = ['duplicate' => 'Label É', 0 => 'Label É', 'long' => $long];
        for ($i = 4; $i <= 12; $i++) {
            $items["key-$i"] = "Choice $i";
        }

        $verify($command->selectWithSearch('Edit session', $items) === 0);
        // Use the ordinary stream line reader independently of the installed readline extension.
        $command->getAnsi()->disableAnsi(true);
        $verify($command->ask('Next question') === 'next answer');
        $command->getAnsi()->disableAnsi(false);

        $prompt = new \MaplePHP\Prompts\Prompt($command);
        $verify($prompt->promptLine(['type' => 'search', 'message' => 'Scroll session', 'items' => $items]) === 'key-10');
        $verify($command->selectWithSearch('Long query session', $items) === 'long');
        exec('stty cols 13');
        $verify($command->selectWithSearch('Narrow session', [42 => '12345🙂']) === 42);
        exec('stty cols 32');

        try {
            $command->selectWithSearch('Interrupt session', $items);
            $verify(false);
        } catch (\MaplePHP\Prompts\Exceptions\InputInterruptedException) {
            $verify(true);
        }
        try {
            $command->selectWithSearch('EOF session', $items);
            $verify(false);
        } catch (\MaplePHP\Prompts\Exceptions\InputExhaustedException) {
            $verify(true);
        }
        $throwing = new class extends \MaplePHP\Prompts\Command {
            protected function showMenu(int $selIndex, array $items): void
            {
                throw new LogicException('Renderer failed');
            }
        };
        try {
            $throwing->selectWithSearch('Renderer session', $items);
            $verify(false);
        } catch (LogicException $exception) {
            $verify($exception->getMessage() === 'Renderer failed');
        }
        echo "Completed\n";
        PHP;

    $process = proc_open([PHP_BINARY, '-r', $code], [['pty'], ['redirect', 0], ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not open the Unix pseudo-terminal');
    }
    $answers = [
        ['Edit session', ["\033", '', '', '', '', '', "\033[D\033[3~\033OH\033OP\033(B\033]ignored\x07\t", "\xc3", "\x89", 'Z',
            "\xf0\x9f", "\xa7\xaa", "\r", "\n", "\x7f\x08", "\033", '[', 'B', "\r", "\n"]],
        ['Next question', ["next answer\n"]],
        ['Scroll session', [str_repeat("\033[B", 12), "\033OA\033[A\n"]],
        ['Long query session', [str_repeat('界', 24) . "long-label-taix\x7fl\n"]],
        ['Narrow session', ["12345🙂\n"]],
        ['Interrupt session', ["\033[", "\x03"]],
        ['EOF session', ["\xc3", "\x04"]],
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
                    if ($chunk !== '') {
                        fwrite($terminal, $chunk);
                    }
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
    $case->expect($answers === [] && str_contains($output, 'Completed') && str_contains($output, "\033[9A") &&
        str_contains($output, "\033[2A") && str_contains($output, 'Filter: ÉZ🧪') &&
        str_contains($output, 'No matches.') && str_contains($output, 'Filter: ...') &&
        str_contains($output, 'Filter: 🙂') &&
        !str_contains($output, 'Filter: ignored'))->isTrue()->validate($output);
});
