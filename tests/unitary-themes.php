<?php

declare(strict_types=1);

use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;
use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Navigation;
use MaplePHP\Prompts\Themes\Ansi;
use MaplePHP\Prompts\Themes\Blocks;
use MaplePHP\Unitary\Config\TestConfig;
use MaplePHP\Unitary\TestCase;

function promptsThemeWithoutSgr(string $text): string
{
    return preg_replace('/\x1b\[[0-9;:]*m/', '', $text);
}

function promptsThemeStyledSegments(string $text): array
{
    $segments = [];
    $styles = [];
    foreach (preg_split('/(\x1b\[[0-9]*m)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
        if (preg_match('/^\x1b\[([0-9]*)m$/D', $part, $sgr) === 1) {
            $code = (int)$sgr[1];
            if ($code === 0) {
                $styles = [];
            } elseif ($code >= 30 && $code <= 37) {
                $styles['foreground'] = $code;
            } elseif ($code >= 40 && $code <= 47) {
                $styles['background'] = $code;
            } else {
                $styles[$code] = $code;
            }
        } else {
            $active = array_values($styles);
            sort($active);
            $segments[] = [$part, $active];
        }
    }
    return $segments;
}

group('Ansi exposes text attributes through its helpers and dispatcher', static function (TestCase $case) {
    $ansi = new Ansi();
    foreach (['dim' => 2, 'underline' => 4, 'reverse' => 7, 'strikethrough' => 9] as $style => $code) {
        $expected = $ansi->isSupported() ? "\033[{$code}mText\033[0m" : 'Text';
        $case->expect($ansi->{$style}('Text') === $expected)->isTrue()->validate($style);
        $case->expect($ansi->style($style, 'Text') === $expected)->isTrue()->validate($style);
    }

    $ansi->disableAnsi(true);
    $suppliedStyle = "\033[3mExisting\033[0m";
    $case->expect($ansi->style(['dim', 'underline', 'reverse', 'strikethrough'], $suppliedStyle) === $suppliedStyle)
        ->isTrue()->validate();
    $case->expect($ansi->style(['greenBg', 'underline'], $ansi->dim('Text')) === '[Text]')->isTrue()->validate();
});

group('Ansi restores enclosing attributes after adjacent and nested spans', static function (TestCase $case) {
    $term = getenv('TERM');
    try {
        putenv('TERM=xterm-256color');
        $ansi = new Ansi();
        $adjacent = $ansi->style(
            ['blueBg', 'dim'],
            'a' . $ansi->green('b') . $ansi->style(['underline', 'strikethrough'], 'c') . 'd'
        ) . 'e';
        if (!$ansi->isSupported()) {
            $case->expect($adjacent === '[abcd]e')->isTrue()->validate();
            return;
        }

        $case->expect(promptsThemeStyledSegments($adjacent) === [
            ['a', [2, 44]], ['b', [2, 32, 44]], ['c', [2, 4, 9, 44]], ['d', [2, 44]], ['e', []]
        ])->isTrue()->validate($adjacent);

        $nested = $ansi->red('a' . $ansi->green('b' . $ansi->blue('c') . 'd') . 'e') . 'f';
        $case->expect(promptsThemeStyledSegments($nested) === [
            ['a', [31]], ['b', [32]], ['c', [34]], ['d', [32]], ['e', [31]], ['f', []]
        ])->isTrue()->validate($nested);

        $defaultReset = $ansi->reverse("a\033[4mb\033[mc") . 'd';
        $case->expect(promptsThemeStyledSegments($defaultReset) === [
            ['a', [7]], ['b', [4, 7]], ['c', [7]], ['d', []]
        ])->isTrue()->validate($defaultReset);

        $case->expect($ansi->strikethrough($ansi->reverse($ansi->dim('Text'))) ===
            "\033[9m\033[7m\033[2mText\033[0m\033[0m\033[0m")->isTrue()->validate();
    } finally {
        putenv($term === false ? 'TERM' : "TERM=$term");
    }
});

group('Ansi dispatches to named styles and existing subclass hooks', static function (TestCase $case) {
    $ansi = new class extends Ansi {
        public function ansiStyle(int $ansiNum, string $message): string
        {
            return "style($ansiNum,$message)";
        }

        public function underline(string $message): string
        {
            return "underline($message)";
        }

        public function bg(int $int, string $message): string
        {
            return "background($int,$message)";
        }
    };
    $actual = $ansi->style(['strikethrough', 'blueBg', 'underline', 'reverse', 'dim'], 'Text');
    $case->expect($actual === 'style(2,style(7,underline(background(44,style(9,Text)))))')->isTrue()->validate();
});

group('Ansi disabling is reversible without treating response streams as terminals', static function (TestCase $case) {
    $term = getenv('TERM');
    try {
        putenv('TERM=xterm-256color');
        $standalone = new Ansi();
        $stream = new Stream('php://memory');
        $command = new Command(new Response($stream));
        $ansi = $command->getAnsi();
        $supportsAnsi = PHP_OS_FAMILY !== 'Windows';

        $case->expect($standalone->isSupported() === $supportsAnsi && !$command->hasCursorOutput())
            ->isTrue()->validate();
        $command->title('Styled response');
        $case->expect((string)$stream === ($supportsAnsi ? "\033[1mStyled response\033[0m\n" : "Styled response\n"))
            ->isTrue()->validate();

        $case->expect($ansi->disableAnsi(disableAnsi: true) === $ansi && !$ansi->isSupported())
            ->isTrue()->validate();
        $case->expect($ansi->greenBg(' PASS ') === '[ PASS ]')->isTrue()->validate();
        $case->expect(fn () => $ansi->cursorUp(lines: 3))->isThrowable(Exception::class)->validate();
        putenv('TERM=dumb');
        $case->expect(!$ansi->disableAnsi(disableAnsi: false)->isSupported())->isTrue()->validate();

        $ansi->disableAnsi(true);
        putenv('TERM=xterm-256color');
        $case->expect($ansi->disableAnsi(false)->isSupported() === $supportsAnsi)->isTrue()->validate();
        if ($supportsAnsi) {
            $case->expect($ansi->cursorUp(lines: 3) === "\033[3A")->isTrue()->validate();
            $case->expect($ansi->moveCursorTo(line: 3) === "\033[3A")->isTrue()->validate();
        }
        $before = (string)$stream;
        (new Navigation($command))->clearLines(3);
        $case->expect((string)$stream === $before)->isTrue()->validate();
    } finally {
        putenv($term === false ? 'TERM' : "TERM=$term");
    }
});

group('Navigation retains its cursor override contract', static function (TestCase $case) {
    $styles = new class extends Ansi {
        public function moveCursorTo(int $line): string
        {
            return "<up:$line>";
        }

        public function clearDown(): string
        {
            return '<clear and down>';
        }
    };
    $makeCommand = static fn (Ansi $styles): Command => new class ($styles) extends Command {
        public function __construct(private Ansi $styles)
        {
            parent::__construct(new Stream('php://memory'));
        }

        public function getAnsi(): Ansi
        {
            return $this->styles;
        }

        public function hasCursorOutput(): bool
        {
            return true;
        }
    };
    $command = $makeCommand($styles);
    (new Navigation($command))->clearLines(2);
    $case->expect((string)$command->getStream() === '<up:2><clear and down><clear and down><up:2>')
        ->isTrue()->validate();

    $newStyles = new class extends Ansi {
        public function cursorUp(int $lines): string
        {
            return "<cursor up:$lines>";
        }

        public function clearDown(): string
        {
            return '<clear and down>';
        }
    };
    $command = $makeCommand($newStyles);
    (new Navigation($command))->clearLines(1);
    $case->expect((string)$command->getStream() === '<cursor up:1><clear and down><cursor up:1>')
        ->isTrue()->validate();
});

group('Blocks aligns table columns using visible text width', static function (TestCase $case) {
    $term = getenv('TERM');
    try {
        putenv('TERM=xterm-256color');
        $output = new Stream('php://memory');
        $command = new Command($output);
        $blocks = new Blocks($command);
        $ansi = $command->getAnsi();
        $decomposed = "e\u{0301}";
        $styled = "\033[38:2::41:42:43m界\033[0m";
        $counted = new class implements Stringable {
            public int $casts = 0;

            public function __toString(): string
            {
                $this->casts++;
                return 'É';
            }
        };

        $headers = ['Key', 'Value', 'Flag'];
        $rows = [[$styled, $decomposed, true], [$counted, 0, false], ['漢字', 2.5, 'ok']];
        $blocks->table(headers: $headers, rows: $rows);

        $expected = "Key   Value  Flag\n界    $decomposed      1\nÉ     0      \n漢字  2.5    ok\n";
        $colored = (string)$output;
        $heading = $ansi->bold('Key') . '   ' . $ansi->bold('Value') . '  ' . $ansi->bold('Flag');
        $case->expect(str_starts_with($colored, $heading . "\n") && str_contains($colored, $styled))
            ->isTrue()->validate();
        $case->expect(promptsThemeWithoutSgr($colored) === $expected)->isTrue()->validate($colored);
        $case->expect($counted->casts === 1)->isTrue()->validate();

        $ansi->disableAnsi(true);
        $blocks->table(headers: [0], rows: []);
        $blocks->table(headers: $headers, rows: $rows);
        $case->expect((string)$output === $colored . "0\n" . str_replace('界 ', $styled . ' ', $expected))
            ->isTrue()->validate((string)$output);
    } finally {
        putenv($term === false ? 'TERM' : "TERM=$term");
    }
});

group('Blocks rejects invalid tables before any output', static function (TestCase $case) {
    $output = new Stream('php://memory');
    $blocks = new Blocks(new Command($output));
    $validRow = ['ok', 0];
    foreach ([
        [[], []],
        [[1 => 'Name'], []],
        [['Name'], [1 => ['Value']]],
        [['Name'], ['Value']],
        [['Name'], [['named' => 'Value']]],
        [['Name', 'Value'], [$validRow, ['Too short']]],
        [['Name', 'Value'], [$validRow, ['Too', 'many', 'cells']]],
        [['Name', 'Value'], [$validRow, ['Invalid', null]]],
        [['Name', 'Value'], [$validRow, ['Invalid', []]]],
        [['Name', 'Value'], [$validRow, ['Invalid', new stdClass()]]],
        [['Name', 'Value'], [$validRow, ["Two\nlines", 'Invalid']]],
        [['Name', 'Value'], [$validRow, ["Two\rlines", 'Invalid']]],
        [['Name', 'Value'], [$validRow, ["Two\u{2028}lines", 'Invalid']]],
        [['Name', 'Value'], [$validRow, ["Tab\tstop", 'Invalid']]],
        [['Name', 'Value'], [$validRow, ["\033[2K", 'Invalid']]],
        [['Name', 'Value'], [$validRow, ["\xff", 'Invalid']]],
    ] as [$headers, $rows]) {
        $case->expect(fn () => $blocks->table($headers, $rows))->isThrowable(InvalidArgumentException::class)
            ->validate();
    }
    $case->expect((string)$output === '')->isTrue()->validate();
});

$emojiWidth = TestConfig::make('Blocks measures common emoji sequences in terminal columns')
    ->withSkip(PCRE_VERSION_MAJOR === 10 && PCRE_VERSION_MINOR < 40);
group($emojiWidth, static function (TestCase $case) {
    $output = new Stream('php://memory');
    $command = new Command($output);
    $command->getAnsi()->disableAnsi(true);
    (new Blocks($command))->table(['A', 'B'], [
        ['🙂', 1], ['👩🏽‍💻', 2], ['🇸🇪', 3], ["1\u{fe0f}\u{20e3}", 4], ['🙂🙂', 5], ['☝🏽', 6],
    ]);
    $case->expect((string)$output === "A     B\n🙂    1\n👩🏽‍💻    2\n🇸🇪    3\n1️⃣    4\n🙂🙂  5\n☝🏽    6\n")
        ->isTrue()->validate((string)$output);
});

group('Blocks keeps literal section text and the legacy builder contracts', static function (TestCase $case) {
    $output = new Stream('php://memory');
    $command = new Command($output);
    $command->getAnsi()->disableAnsi(true);
    $blocks = new Blocks($command);
    $blocks->addSection(null, 'strlen');
    $blocks->addSection(null, 'DateTime::createFromFormat');

    $styled = "\033[3m界\033[0m";
    $decomposed = "e\u{0301}";
    $builder = new class ($styled, $decomposed) {
        public function __construct(private string $styled, private string $decomposed)
        {
        }

        public function section(Blocks $blocks): Blocks
        {
            return $blocks->addOption(option: $this->styled, description: 'First')
                ->addOption($this->decomposed, 'Second')
                ->addList($this->styled, 'Third')
                ->addList('A', 'Fourth')
                ->addExample(example: 'app new', description: '0')
                ->addExamples(example: 'app old');
        }
    };
    $blocks->addSection(null, [$builder, 'section']);
    $blocks->addSection(null, static fn (Blocks $section): Blocks => $section);
    $blocks->addRow(static function (Blocks $row) use ($case, $styled, $decomposed): Blocks {
        $case->expect($row->addCell(option: $styled, description: 'First') === $row)->isTrue()->validate();
        return $row->addCell($decomposed, 'Second');
    });
    $blocks->addRow(static fn (Blocks $row): Blocks => $row);

    $case->expect(promptsThemeWithoutSgr((string)$output) ===
        "  strlen\n  DateTime::createFromFormat\n  界     First\n  $decomposed      Second\n" .
        "界     Third\nA      Fourth\n  app new\n    0\n  app old\n[界     ] First\n[$decomposed      ] Second\n \n \n")
        ->isTrue()->validate((string)$output);
});

group('PHP highlighting preserves token text, whitespace and mixed HTML', static function (TestCase $case) {
    $term = getenv('TERM');
    try {
        putenv('TERM=xterm-256color');
        $output = new Stream('php://memory');
        $command = new Command($output);
        $blocks = new Blocks($command);
        $ansi = $command->getAnsi();
        $snippet = <<<'PHP'
            $value = factory  /* new Example('x') */  ('it\'s $safe');
            $other = <<<CODE
                Use new and call("a").
                CODE;
            PHP;
        $snippet = str_replace("\n", "\r\n", $snippet) . "\r\n\t";
        $tagged = "<p>new example() \$variable</p>\r\n<?php echo  \$value; ?>\r\n<p>new()</p>";
        $shortTag = '<?= strtoupper  ("hello") ?>';

        foreach ([$snippet, $tagged, $shortTag, '', '   ', '"\u{malformed}";'] as $code) {
            $case->expect(promptsThemeWithoutSgr($blocks->addCodeStyle($code, $ansi)) === $code)
                ->isTrue()->validate($code);
        }

        if ($ansi->isSupported() && function_exists('token_get_all')) {
            $colored = $blocks->addCodeStyle($snippet, $ansi);
            $case->expect(str_contains($colored, $ansi->brightMagenta('$value')) &&
                str_contains($colored, $ansi->brightBlue('factory') . '  ' . $ansi->grey("/* new Example('x') */")) &&
                str_contains($colored, $ansi->cyan("'it\\'s \$safe'")) &&
                str_contains($colored, $ansi->cyan("    Use new and call(\"a\").\r\n")))
                ->isTrue()->validate($colored);
            $colored = $blocks->addCodeStyle($tagged, $ansi);
            $case->expect(str_starts_with($colored, "<p>new example() \$variable</p>\r\n") &&
                str_ends_with($colored, '<p>new()</p>') &&
                str_contains($colored, $ansi->blue('echo') . '  ' . $ansi->brightMagenta('$value')))
                ->isTrue()->validate($colored);
        }

        $ansi->disableAnsi(true);
        $case->expect($blocks->addCodeStyle($snippet, $ansi) === $snippet &&
            $blocks->addCodeStyle($tagged, $ansi) === $tagged)->isTrue()->validate();
        $blocks->addCode($snippet);
        $case->expect((string)$output === "\n$snippet\n\n")->isTrue()->validate();
    } finally {
        putenv($term === false ? 'TERM' : "TERM=$term");
    }
});

group('PHP highlighting falls back to the source when tokenizer is unavailable', static function (TestCase $case) {
    $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('TERM=xterm-256color');
        $ansi = new \MaplePHP\Prompts\Themes\Ansi();
        $blocks = new \MaplePHP\Prompts\Themes\Blocks(new \MaplePHP\Prompts\Command());
        $source = "\$example = new  Example();\n";
        echo $blocks->addCodeStyle($source, $ansi);
        PHP;
    $process = proc_open([PHP_BINARY, '-d', 'disable_functions=token_get_all', '-r', $code],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start PHP without tokenizer');
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $case->expect(proc_close($process) === 0 && $stderr === '')->isTrue()->validate($stderr);
    $case->expect($stdout === "\$example = new  Example();\n")->isTrue()->validate($stdout);
});
