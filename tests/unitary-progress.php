<?php

declare(strict_types=1);

use MaplePHP\Http\Stream;
use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\ProgressBar;
use MaplePHP\Unitary\Config\TestConfig;
use MaplePHP\Unitary\TestCase;

group('Progress bars track separate batches and report each plain summary once', static function (TestCase $case) {
    $stream = new Stream('php://memory');
    $command = new Command(stream: $stream);
    $first = $command->progressBar(total: 5, width: 3);
    $second = $command->progressBar(7);
    $case->expect($first instanceof ProgressBar)->isTrue()->validate();

    $first->advance(steps: 2);
    $second->advance(0);
    $second->advance();
    $case->expect((string)$stream)->isEqualTo('')->validate();

    $second->finish();
    $case->expect((string)$stream)->isEqualTo("1/7\n")->validate();
    $first->advance(3);
    $first->advance(PHP_INT_MAX);
    $first->finish();
    $second->advance(5);
    $second->finish();
    $case->expect((string)$stream)->isEqualTo("1/7\n5/5\n")->validate();
});

group('Progress bars handle empty work and large steps without integer overflow', static function (TestCase $case) {
    $stream = new Stream('php://memory');
    $command = new Command(stream: $stream);
    $empty = $command->progressBar(0);
    $case->expect((string)$stream)->isEqualTo("0/0\n")->validate();
    $empty->advance();
    $empty->finish();

    $large = $command->progressBar(PHP_INT_MAX, PHP_INT_MAX);
    $large->advance(5);
    $large->advance(PHP_INT_MAX);
    $large->finish();
    $case->expect((string)$stream)->isEqualTo('0/0' . "\n" . PHP_INT_MAX . '/' . PHP_INT_MAX . "\n")->validate();
});

group('Progress bars reject invalid dimensions and steps before writing', static function (TestCase $case) {
    $stream = new Stream('php://memory');
    $command = new Command(stream: $stream);
    $case->expect(fn () => $command->progressBar(-1))->isThrowable(InvalidArgumentException::class)->validate();
    $case->expect(fn () => $command->progressBar(0, 0))->isThrowable(InvalidArgumentException::class)->validate();
    $case->expect(fn () => $command->progressBar(1, -1))->isThrowable(InvalidArgumentException::class)->validate();

    $bar = $command->progressBar(3);
    $case->expect(fn () => $bar->advance(-1))->isThrowable(InvalidArgumentException::class)->validate();
    $case->expect((string)$stream)->isEqualTo('')->validate();
    $bar->finish();
    $case->expect(fn () => $bar->advance(-1))->isThrowable(InvalidArgumentException::class)->validate();
    $case->expect((string)$stream)->isEqualTo("0/3\n")->validate();
});

group('Progress summaries handle short writes and report a stalled stream', static function (TestCase $case) {
    $stream = new class ('php://memory') extends Stream {
        public ?int $writesBeforeStall = null;

        public function write(string $string): int
        {
            if ($this->writesBeforeStall !== null) {
                if ($this->writesBeforeStall === 0) {
                    return 0;
                }
                $this->writesBeforeStall--;
            }
            return parent::write(substr($string, 0, 2));
        }
    };
    $command = new Command(stream: $stream);
    $command->progressBar(100)->advance(100);
    $case->expect((string)$stream)->isEqualTo("100/100\n")->validate();

    $bar = $command->progressBar(100);
    $bar->advance(5);
    $stream->writesBeforeStall = 1;
    $case->expect(fn () => $bar->finish())->isThrowable(RuntimeException::class)->validate();
    $case->expect((string)$stream)->isEqualTo("100/100\n5/")->validate();
    $case->expect(fn () => $bar->advance())->isThrowable(RuntimeException::class)->validate();
    $stream->writesBeforeStall = null;
    $bar->finish();
    $case->expect((string)$stream)->isEqualTo("100/100\n5/100\n")->validate();
});

$pty = TestConfig::make('A Unix output terminal redraws progress with redirected standard input')
    ->withSkip(!in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true));
group($pty, static function (TestCase $case) {
    $code = <<<'PHP'
        require 'vendor/autoload.php';
        $columns = static function (int $columns): void {
            $stty = proc_open(['stty', 'rows', '24', 'cols', (string)$columns], [STDOUT, STDOUT, STDERR], $pipes);
            if (!is_resource($stty) || proc_close($stty) !== 0) {
                throw new RuntimeException('Could not size the output terminal');
            }
        };

        putenv('TERM=xterm-256color');
        $command = new \MaplePHP\Prompts\Command();
        if ($command->hasTerminalInput() || !$command->hasCursorOutput()) {
            throw new RuntimeException('Expected an output terminal and redirected input');
        }

        $columns(80);
        $bar = $command->progressBar(4, 4);
        $bar->advance(0);
        $bar->advance(2);
        $bar->advance(PHP_INT_MAX);
        $bar->finish();
        $bar->advance();
        $command->progressBar(0, 2);

        $exact = $command->progressBar(22, 22);
        $exact->advance(15);
        $exact->finish();

        $large = $command->progressBar(PHP_INT_MAX, 4);
        $half = intdiv(PHP_INT_MAX, 2);
        $large->advance($half);
        $large->advance(PHP_INT_MAX - 1 - $half);
        $large->finish();
        $large->finish();

        $columns(14);
        $narrow = $command->progressBar(3, PHP_INT_MAX);
        $narrow->advance();
        $narrow->finish();

        $command->getAnsi()->disableAnsi(true);
        $plain = $command->progressBar(3);
        $plain->advance(2);
        $plain->finish();
        $command->line('Next line');
        PHP;
    $process = proc_open([PHP_BINARY, '-r', $code], [['pipe', 'r'], ['pty'], ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not open the Unix output pseudo-terminal');
    }
    fclose($pipes[0]);
    $stdout = (string)@stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $case->expect(proc_close($process) === 0 && $stderr === '')->isTrue()->validate($stderr);

    $redraw = "\r\033[2K";
    $max = PHP_INT_MAX;
    $half = intdiv($max, 2);
    $almost = $max - 1;
    $case->expect(str_replace("\r\n", "\n", $stdout))->isEqualTo(
        "[----] 0/4{$redraw}[==--] 2/4{$redraw}[====] 4/4\n[==] 0/0\n" .
        "[----------------------] 0/22{$redraw}[===============-------] 15/22\n" .
        "[----] 0/$max{$redraw}[=---] $half/$max{$redraw}[===-] $almost/$max\n" .
        "[-------] 0/3{$redraw}[==-----] 1/3\n2/3\nNext line\n"
    )->validate();
});
