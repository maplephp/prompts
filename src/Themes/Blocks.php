<?php

namespace MaplePHP\Prompts\Themes;

use InvalidArgumentException;
use MaplePHP\Prompts\Command;
use ParseError;
use Stringable;

/** @api */
class Blocks
{
    private const SGR = '/\x1b\[[0-9;:]*m/';

    private Command $command;
    private string $space;
    private array $options = [];
    private array $examples = [];
    private int $optionsLength = 0;
    private array $list = [];
    private int $listLength = 0;
    /** @var list<array{0: string, 1: string}> */
    private array $table = [];
    private int $tableLength = 0;


    /**
     * Initialize a new Blocks instance for command-line output formatting
     *
     * @param Command $command The Command instance to handle output
     * @return void
     */
    public function __construct(Command $command)
    {
        $this->command = $command;
        $this->space = str_repeat(" ", 2);
    }

    /**
     * Add a formatted headline with bold blue styling
     *
     * @param string $title The title text to display as a headline
     * @param string $addStyle
     * @return void
     */
    public function addHeadline(string $title, string $addStyle = "blue"): void
    {
        $this->command->message($this->command->getAnsi()->style(['bold', $addStyle], "{$title}"));
    }

    /**
     * Add a text
     *
     * @param string $title The title text to display as a headline
     * @param string|null $addStyle
     * @return void
     */
    public function addText(string $title, ?string $addStyle = null): void
    {
        if($addStyle === null) {
            $this->command->message($title);
        } else {
            $this->command->message($this->command->getAnsi()->style([$addStyle], "{$title}"));
        }
    }

    /**
     * Add vertical spacing of one line break
     *
     * @return void
     */
    public function addSpace(): void
    {
        $this->command->message("");
    }

    /**
     * Add padding around
     *
     * @param callable $content
     * @return void
     */
    public function addPadding(callable $content): void
    {
        $this->addSpace();
        $content($this);
        $this->addSpace();
    }

    /**
     * Add a new section with a title and description
     *
     * @param string|null $title The title of the section
     * @param string|callable $description Literal description text or a non-string callable returning a Blocks instance
     * @return void
     */
    public function addSection(?string $title, string|callable $description): void
    {

        if($title !== null) {
            $this->command->message("");
            $this->command->message($this->command->getAnsi()->bold("{$title}:"));
        }
        if (!is_string($description)) {
            $inst = $description($this);
            if ($inst instanceof self) {
                $inst->writeOptionLines();
                $inst->writeListLines();
                $inst->writeExampleLines();
            }
        } else {
            $this->command->message("{$this->space}{$description}");
        }
    }

    /**
     * Get severity in with a severity color
     *
     * @param string $severity
     * @param string|null $title
     * @return string
     */
    public function severityLevel(string $severity, ?string $title = null): string
    {
        switch (strtolower($severity)) {
            case 'low':
                return $this->command->getAnsi()->brightBlue($title ?? 'Low');
            case 'medium':
                return $this->command->getAnsi()->yellow($title ?? 'Medium');
        }

        return $this->command->getAnsi()->brightRed($title ?? 'High');
    }

    /**
     * Create a row for cell
     * @param callable(self): self $description
     * @return void
     */
    public function addRow(callable $description): void
    {
        $inst = clone $this;
        $inst = $description($inst);
        $inst->writeTableLines();
    }

    /**
     * Write a table with one line per row and two spaces between columns.
     *
     * @param array $headers A non-empty list of scalar or stringable column headings.
     * @param array $rows Lists with one single-line UTF-8 scalar or stringable value per heading.
     * @throws InvalidArgumentException If a row or cell cannot be rendered.
     */
    public function table(array $headers, array $rows): void
    {
        if ($headers === [] || !array_is_list($headers) || !array_is_list($rows)) {
            throw new InvalidArgumentException('A table requires a list of headings and a list of rows.');
        }

        $columnCount = count($headers);
        $columnWidths = array_fill(0, $columnCount, 0);
        $table = [];
        foreach (array_merge([$headers], $rows) as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== $columnCount) {
                throw new InvalidArgumentException('Every table row must be a list with one cell per heading.');
            }

            $cells = [];
            foreach ($row as $column => $cell) {
                if (!is_scalar($cell) && !$cell instanceof Stringable) {
                    throw new InvalidArgumentException('Table cells must be scalars or stringable objects.');
                }
                $text = (string)$cell;
                $visible = self::withoutStyles($text);
                if (preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $visible) !== 0) {
                    throw new InvalidArgumentException('Table cells must contain single-line printable UTF-8 text.');
                }
                $width = self::textWidth($visible);
                $columnWidths[$column] = max($columnWidths[$column], $width);
                $cells[] = [$text, $width];
            }
            $table[] = $cells;
        }

        $ansi = $this->command->getAnsi();
        foreach ($table as $index => $row) {
            $cells = [];
            foreach ($row as $column => [$text, $width]) {
                $cell = $index === 0 ? $ansi->bold($text) : $text;
                if ($column < $columnCount - 1) {
                    $cell .= str_repeat(' ', $columnWidths[$column] - $width);
                }
                $cells[] = $cell;
            }
            $this->command->message(implode($this->space, $cells));
        }
    }

    /**
     * Adds a code block
     *
     * @param string $code The description text or a callback function that returns an instance of this class
     * @return void
     */
    public function addCode(string $code): void
    {
        $this->command->message("");
        $this->command->message($this->addCodeStyle($code, $this->command->getAnsi()));
        $this->command->message("");
    }

    /**
     * Apply syntax highlighting styling to PHP code using ANSI color codes
     *
     * @param string $code The PHP code to style
     * @param Ansi $ansi The Ansi instance for color formatting
     * @return string The styled code with ANSI color codes
     */
    public function addCodeStyle(string $code, Ansi $ansi): string
    {
        if (!$ansi->isSupported() || !function_exists('token_get_all')) {
            return $code;
        }

        try {
            $tokens = token_get_all($code);
            if (count($tokens) === 1 && is_array($tokens[0]) && $tokens[0][0] === T_INLINE_HTML) {
                // Tokenize an untagged snippet as PHP, omitting the synthetic opening tag.
                $tokens = token_get_all('<?php ' . $code);
                array_shift($tokens);
            }
        } catch (ParseError) {
            return $code;
        }

        $highlighted = '';
        foreach ($tokens as $index => $token) {
            if (is_string($token)) {
                $highlighted .= $token === '"' || $token === '`' ? $ansi->cyan($token) : $token;
                continue;
            }
            [$type, $text] = $token;
            $highlighted .= match ($type) {
                T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_USE, T_NEW, T_FUNCTION,
                T_FN, T_CLASS, T_RETURN, T_ECHO, T_PRINT => $ansi->blue($text),
                T_VARIABLE => $ansi->brightMagenta($text),
                T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC,
                T_END_HEREDOC => $ansi->cyan($text),
                T_COMMENT, T_DOC_COMMENT => $ansi->grey($text),
                T_CALLABLE, T_ARRAY => $ansi->brightCyan($text),
                T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE =>
                    $this->highlightName($text, $tokens, $index, $ansi),
                default => $text,
            };
        }
        return $highlighted;
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
    private function highlightName(string $text, array $tokens, int $index, Ansi $ansi): string
    {
        if (in_array(strtolower($text), [
            'closure', 'null', 'string', 'bool', 'float', 'int', 'unit', 'testcase', 'testconfig', 'expect'
        ], true)) {
            return $ansi->brightCyan($text);
        }

        // Comments and whitespace between a function name and "(" remain separate tokens.
        do {
            $next = $tokens[++$index] ?? null;
        } while (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true));
        return $next === '(' ? $ansi->brightBlue($text) : $text;
    }

    /**
     * Write formatted option lines with cyan styling and proper spacing
     * Used internally to output the stored options with aligned formatting
     *
     * @return void
     */
    private function writeOptionLines(): void
    {
        foreach ($this->options as $key => $value) {
            $space2 = str_repeat(" ", $this->optionsLength - self::labelWidth((string)$key) + 5);
            $this->command->message(
                $this->command->getAnsi()->cyan("{$this->space}{$key}{$space2}{$value}")
            );
        }
    }

    /**
     * Write formatted option lines with cyan styling and proper spacing
     * Used internally to output the stored options with aligned formatting
     *
     * @return void
     */
    private function writeListLines(): void
    {
        foreach ($this->list as $key => $value) {
            $space2 = str_repeat(" ", $this->listLength - self::labelWidth((string)$key) + 5);
            $this->command->message(
                $this->command->getAnsi()->yellow("{$key}{$space2}{$value}")
            );
        }
    }

    /**
     * Write formatted option lines with cyan styling and proper spacing
     * Used internally to output the stored options with aligned formatting
     *
     * @return void
     */
    private function writeTableLines(): void
    {
        foreach ($this->table as [$label, $description]) {
            $padding = str_repeat(" ", $this->tableLength - self::labelWidth($label) + 5);
            $title = "{$label}{$padding}";
            $title = $this->command->getAnsi()->style(["greyBg", "bold"], $title);
            $this->command->message("{$title} {$description}");
        }
        $this->command->message(" ");
    }


    /**
     * Write formatted example lines with yellow styling for keys and grey italic for values
     * Used internally to output the stored examples with proper formatting and indentation
     *
     * @return void
     */
    private function writeExampleLines(): void
    {
        foreach ($this->examples as $key => $value) {
            $this->command->message(
                $this->command->getAnsi()->style(['yellow'], "{$this->space}{$key}")
            );
            if ($value !== null && $value !== '') {
                $this->command->message(
                    $this->command->getAnsi()->style(['grey', 'italic'], "{$this->space}{$this->space}{$value}")
                );
            }
        }
    }

    /**
     * Add an option with its description to the command help output
     * Returns a new instance of this class with the added option
     *
     * @param string $option The option name/flag to add
     * @param string $description The description text for this option
     * @return self New instance with the option added
     */
    public function addOption(string $option, string $description): self
    {
        $inst = clone $this;
        $length = self::labelWidth($option);
        $inst->options[$option] = $description;
        if ($length > $inst->optionsLength) {
            $inst->optionsLength = $length;
        }
        return $inst;
    }

    /**
     * Add an option with its description to the command help output
     * Returns a new instance of this class with the added option
     *
     * @param string $option The option name/flag to add
     * @param string $description The description text for this option
     * @return self New instance with the option added
     */
    public function addList(string $option, string $description): self
    {
        $inst = clone $this;
        $length = self::labelWidth($option);
        $inst->list[$option] = $description;
        if ($length > $inst->listLength) {
            $inst->listLength = $length;
        }
        return $inst;
    }

    /**
     * Add an option with its description to the command help output
     * Returns a new instance of this class with the added option
     *
     * @param string $option The option name/flag to add
     * @param string $description The description text for this option
     * @return self This instance with the cell added
     */
    public function addCell(string $option, string $description): self
    {
        $length = self::labelWidth($option);
        $this->table[] = [$option, $description];
        if ($length > $this->tableLength) {
            $this->tableLength = $length;
        }
        return $this;
    }

    /**
     * Add an example with optional description to the command help output
     * Returns a new instance of this class with the added example
     *
     * @param string $example The example text/command to add
     * @param string|null $description Optional description text for this example
     * @return self New instance with the example added
     */
    public function addExample(string $example, ?string $description = null): self
    {
        $inst = clone $this;
        $inst->examples[$example] = $description;
        return $inst;
    }

    /** @deprecated Use addExample(). */
    public function addExamples(string $example, ?string $description = null): self
    {
        return $this->addExample($example, $description);
    }

    private static function withoutStyles(string $text): string
    {
        return preg_replace(self::SGR, '', $text) ?? $text;
    }

    private static function labelWidth(string $label): int
    {
        return self::textWidth(self::withoutStyles($label));
    }

    private static function textWidth(string $text): int
    {
        $visible = $text;
        // Some PHP builds use older external PCRE versions without the emoji properties.
        if (PCRE_VERSION_MAJOR > 10 || PCRE_VERSION_MINOR >= 40) {
            $emoji = '(?:\p{Emoji_Presentation}|\p{Emoji}(?=[\x{fe0f}\x{20e3}]|\p{Emoji_Modifier}))';
            $suffix = '\x{fe0f}?(?:\x{20e3}|\p{Emoji_Modifier})?';
            // Group flags, skin tones and joined emoji without merging adjacent base emoji.
            $pattern = '/(?:\p{Regional_Indicator}{2}|' . $emoji . $suffix . '(?:\x{200d}\p{Emoji}' . $suffix . ')*)/u';
            $visible = preg_replace($pattern, '  ', $text) ?? $text;
        }

        // Combining marks, format characters and trailing Hangul Jamo do not advance the cursor.
        $visible = preg_replace('/[\p{M}\p{Cf}\x{1160}-\x{11ff}]/u', '', $visible);
        if ($visible === null) {
            // Older help builders also accept labels in byte-oriented encodings.
            return strlen($text);
        }

        // East Asian wide and fullwidth ranges occupy a second column.
        $wide = '/[\x{1100}-\x{115f}\x{2329}\x{232a}\x{2e80}-\x{303e}\x{3040}-\x{a4cf}' .
            '\x{ac00}-\x{d7a3}\x{f900}-\x{faff}\x{fe10}-\x{fe19}\x{fe30}-\x{fe6f}' .
            '\x{ff01}-\x{ff60}\x{ffe0}-\x{ffe6}\x{16fe0}-\x{18dff}\x{1aff0}-\x{1b2ff}' .
            '\x{1f200}-\x{1f251}\x{20000}-\x{3fffd}]/u';
        return (int)preg_match_all('/./su', $visible) + (int)preg_match_all($wide, $visible);
    }
}
