<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;
use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Prompt;
use MaplePHP\Prompts\SttyWrapper;
use MaplePHP\Prompts\Themes\Ansi;
use MaplePHP\Prompts\Themes\Blocks;
use MaplePHP\Unitary\TestCase;

final class PromptsCompatibilityCommand extends Command
{
    private array $answers;

    public function __construct(Stream $output, string ...$answers)
    {
        parent::__construct(stream: $output);
        $this->getAnsi()->disableAnsi(disableAnsi: true);
        $this->answers = $answers;
    }

    public function readline(string $message): string
    {
        $this->getStream()->write("$message: ");
        return array_shift($this->answers) ?? throw new LogicException('The scripted input is exhausted');
    }
}

group('Composer loads Prompts from the checkout under test', static function (TestCase $case) {
    $root = dirname(__DIR__);
    $case->expect(realpath(InstalledVersions::getInstallPath('maplephp/prompts')) === $root)
        ->isTrue()->validate();

    foreach ([Command::class, Prompt::class, SttyWrapper::class, Ansi::class, Blocks::class] as $class) {
        $relativeName = substr($class, strlen('MaplePHP\\Prompts\\'));
        $expectedPath = "$root/src/" . str_replace('\\', '/', $relativeName) . '.php';
        $case->expect((new ReflectionClass($class))->getFileName() === realpath($expectedPath))
            ->isTrue()->validate($class);
    }
});

group('A piped Command session validates input, selects keyed work and reports completion', static function (TestCase $case) {
    $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('TERM=dumb');
        $command = new \MaplePHP\Prompts\Command();
        $name = $command->askValidated('Report name', ['length' => [3, 10]], 'Use 3 to 10 characters.');
        $preset = $command->selectWithSearch('Preset', [
            'preview' => 'Daily preview', 'full' => 'Daily archive', 'weekly' => 'Weekly archive',
        ]);
        $note = $command->ask('Note');
        $sections = ['preview' => ['summary'], 'full' => ['summary', 'details', 'totals'], 'weekly' => ['totals']][$preset];
        $progress = $command->progressBar(count($sections));
        $report = [];
        foreach ($sections as $section) {
            $report[] = "$name/$section";
            $progress->advance();
        }
        $progress->finish();
        $command->line(implode(', ', $report) . " [$note]");
        PHP;
    $process = proc_open([PHP_BINARY, '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run the piped Command fixture');
    }
    fwrite($pipes[0], "x\r\nSales\r\nDAILY\r\n2\r\n keep spaces \r\n");
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $case->expect(proc_close($process) === 0 && $stderr === '')->isTrue()->validate($stderr);
    $case->expect($stdout)->isEqualTo(
        "Report name: Use 3 to 10 characters.\nReport name: Preset (filter, or leave blank for all): " .
        "Preset (1-2)\n1: Daily preview\n2: Daily archive\nInput your answer: Note: 3/3\n" .
        "Sales/summary, Sales/details, Sales/totals [ keep spaces ]\n"
    )->validate();
});

group('Command preserves named stream and output parameters', static function (TestCase $case) {
    $original = new Stream('php://memory');
    $output = new Stream('php://memory');
    $command = new Command(stream: new Response($original));
    $copy = $command->withStream(stream: $output);
    $copy->getAnsi()->disableAnsi(disableAnsi: true);

    $case->expect($copy !== $command && $command->getStream() === $original && $copy->getStream() === $output)
        ->isTrue()->validate();
    $case->expect($copy->getStty() instanceof SttyWrapper)->isTrue()->validate();
    $case->expect($command->message(message: 'original', getLine: false))->isFalse()->validate();
    $case->expect($copy->message(message: 'message'))->isFalse()->validate();
    $copy->title(message: 'title', break: false);
    $case->expect($copy->approve(message: ' approved'))->isFalse()->validate();
    $case->expect($copy->statusMsg(message: 'status', break: false))->isFalse()->validate();
    $case->expect($copy->error(message: ' error'))->isFalse()->validate();
    $copy->progress(expectedRows: 5, maxLength: 5, sleep: 0);

    $case->expect((string) $original)->isEqualTo("original\n")->validate();
    $case->expect((string) $output)->isEqualTo("message\ntitle approved\nstatus error\n-----\n")->validate();
});

group('Command keeps fallback prompts and returns the original option key', static function (TestCase $case) {
    $output = new Stream('php://memory');
    $command = new PromptsCompatibilityCommand($output, '0', '2', 'no', ' YES ', ' one, two ');

    $case->expect($command->inputSelect(message: 'Choose', choices: [4 => 'First', 'second' => 'Second']))
        ->isEqualTo('second')->validate();
    $case->expect($command->inputToggle(message: 'Toggle') === 0)->isTrue()->validate();
    $case->expect($command->confirm(message: 'Confirm'))->isTrue()->validate();
    $case->expect($command->list(message: 'List'))->isEqualTo(['one', 'two'])->validate();
    $case->expect(fn () => $command->inputSelect(message: 'Choose', choices: []))
        ->isThrowable(InvalidArgumentException::class)->validate();

    $menu = "Choose (1-2)\n1: First\n2: Second\nInput your answer: ";
    $case->expect((string) $output)->isEqualTo(
        $menu . $menu . "Toggle\nType 'yes' or 'no': Confirm\n" .
        "Type 'yes' to continue and 'no' to abort': List (comma separate): "
    )->validate();
});

group('Ansi preserves plain and terminal output for legacy styles', static function (TestCase $case) {
    $ansi = new Ansi();
    $dashed = $ansi->supportsUnicode() ? "─\u{200A}─\u{200A}" : '──';
    $styles = $ansi->isSupported() ? "\033[34m\033[1mTitle\033[0m\033[0m" : 'Title';
    $line = $ansi->isSupported() ? "\033[1;34m───\033[0m" : '───';

    $case->expect($ansi->style(styles: ['bold', 'blue'], message: 'Title'))->isEqualTo($styles)->validate();
    $case->expect($ansi->line(lineLength: 3, color: 34))->isEqualTo($line)->validate();
    $case->expect($ansi->middot())->isEqualTo($ansi->isSupported() ? '•' : '.')->validate();
    $case->expect(fn () => $ansi->style(styles: 'absent', message: 'Title'))
        ->isThrowable(InvalidArgumentException::class)->validate();
    $ansi->disableAnsi(disableAnsi: true);
    $case->expect($ansi->style(styles: 'bold', message: 'Title'))->isEqualTo('Title')->validate();
    $case->expect($ansi->dashedLine(lineLength: 4, color: 34))->isEqualTo($dashed)->validate();
    $case->expect($ansi->middot())->isEqualTo('.')->validate();
});

group('Blocks preserves the legacy section, row and example layout', static function (TestCase $case) {
    $output = new Stream('php://memory');
    $command = new Command(stream: $output);
    $command->getAnsi()->disableAnsi(disableAnsi: true);
    $blocks = new Blocks(command: $command);

    $blocks->addHeadline(title: 'Help', addStyle: 'blue');
    $blocks->addSection(title: 'Summary', description: 'Run a command.');
    $blocks->addSection(title: 'Usage', description: static function (Blocks $section) use ($case): Blocks {
        $copy = $section->addOption(option: '-h', description: 'Short help')
            ->addOption(option: '--help', description: 'Show help')
            ->addList(option: 'run', description: 'Run tests')
            ->addList(option: 'test', description: 'Test locally')
            ->addExamples(example: 'app run', description: 'Run all tests');
        $case->expect($copy !== $section)->isTrue()->validate();
        return $copy;
    });
    $blocks->addRow(description: static function (Blocks $row) use ($case): Blocks {
        $cell = $row->addCell(option: 'A', description: 'First');
        $case->expect($cell === $row)->isTrue()->validate();
        return $row->addCell(option: 'BB', description: 'Second');
    });
    $blocks->addPadding(content: static function (Blocks $content): void {
        $content->addText(title: 'End', addStyle: 'grey');
    });
    $blocks->addCode(code: 'new Command();');

    $case->expect($blocks->severityLevel(severity: 'LOW', title: 'Low risk'))->isEqualTo('Low risk')->validate();
    $case->expect($blocks->severityLevel(severity: 'medium'))->isEqualTo('Medium')->validate();
    $case->expect((string) $output)->isEqualTo(
        "Help\n\nSummary:\n  Run a command.\n\nUsage:\n" .
        "  -h         Short help\n  --help     Show help\nrun      Run tests\ntest     Test locally\n" .
        "  app run\n    Run all tests\n[A      ] First\n[BB     ] Second\n \n\nEnd\n\n\nnew Command();\n\n"
    )->validate();
});

group('Prompt renders its legacy header before processing rows', static function (TestCase $case) {
    $output = new Stream('php://memory');
    $prompt = new Prompt(new PromptsCompatibilityCommand($output));
    $case->expect($prompt->setTitle(title: 'Title')->setDescription(description: 'Details') === $prompt)
        ->isTrue()->validate();
    $case->expect($prompt->prompt())->isEqualTo([])->validate();
    $case->expect((string) $output)->isEqualTo("\nExit the prompt with [CTRL + C]\n\nTitle\nDetails\n\n")
        ->validate();
});

group('Prompt consumes completed rows and retains an aborted row for the next run', static function (TestCase $case) {
    $output = new Stream('php://memory');
    $command = new PromptsCompatibilityCommand($output, '0', 'no', 'yes', '');
    $prompt = new Prompt($command);
    $previous = [];
    $case->expect($prompt->disableHeaderInfo(disable: true)->set(data: [
        'notice' => ['type' => 'message', 'message' => 'Notice'],
        'first' => ['message' => 'First', 'default' => 'unused'],
        'skip' => [
            'type' => 'continue',
            'items' => static function (mixed $value, int $index) use (&$previous): bool {
                $previous = [$value, $index];
                return false;
            },
        ],
        'confirm' => ['type' => 'confirm', 'message' => 'Continue?'],
    ])->add(name: 'last', data: ['message' => 'Last', 'default' => 'default']) === $prompt)
        ->isTrue()->validate();

    $case->expect($prompt->getCommand() === $command)->isTrue()->validate();
    $case->expect($prompt->prompt())->isFalse()->validate();
    $case->expect($previous)->isEqualTo(['0', 2])->validate();
    $case->expect($prompt->prompt() === ['confirm' => 1, 'last' => 'default'])->isTrue()->validate();
    $case->expect($prompt->prompt())->isEqualTo([])->validate();
    $case->expect((string) $output)->isEqualTo(
        "Notice\nFirst (unused): Continue?\nType 'yes' to continue and 'no' to abort': Aborted...\n" .
        "Continue?\nType 'yes' to continue and 'no' to abort': Last (default): "
    )->validate();
});

group('Prompt keeps callable validation polarity and built-in rule names', static function (TestCase $case) {
    $output = new Stream('php://memory');
    $prompt = new Prompt(new PromptsCompatibilityCommand($output, 'rejected', 'accepted', 'x', 'long'));
    $errors = [];
    $report = static function (?string $reason, mixed $value, array $row) use (&$errors): string {
        $errors[] = [$reason, $value, $row['message']];
        return 'Try again';
    };

    $case->expect($prompt->promptLine(row: [
        'message' => 'Callable',
        'validate' => static fn (string $value): bool => $value === 'rejected',
        'error' => $report,
    ]))->isEqualTo('accepted')->validate();
    $case->expect($prompt->promptLine(row: [
        'message' => 'Rule',
        'validate' => ['length' => [2, 10]],
        'error' => $report,
    ]))->isEqualTo('long')->validate();
    $case->expect($errors === [[null, 'rejected', 'Callable'], ['length', 'x', 'Rule']])->isTrue()->validate();
    $case->expect((string) $output)->isEqualTo("Callable: Try again\nCallable: Rule: Try again\nRule: ")->validate();
});
