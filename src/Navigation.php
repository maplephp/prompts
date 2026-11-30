<?php

namespace MaplePHP\Prompts;

use Exception;
use InvalidArgumentException;
use MaplePHP\Prompts\Exceptions\PromptException;

/**
 * Class Navigation
 * @package MaplePHP\Prompts
 * @api
 */
class Navigation
{
    public const HELPER_TEXT = "Use arrow keys to navigate and press (%s) to select item.";

    private const ARROW_UP = ["\033[A", "\033OA"];
    private const ARROW_DOWN = ["\033[B", "\033OB"];
    private const SEARCH_ROWS = 8;

    private Command $command;
    private NavigationInput $input;
    private int $index = 0;
    /** @var list<mixed> */
    private array $items = [];
    /** @var list<int|string> */
    private array $values = [];
    private string $acceptKey = "";
    private ?string $helperText = null;

    /**
     * Navigation constructor.
     *
     * @param Command $command
     */
    public function __construct(Command $command)
    {
        $this->command = $command;
        $this->input = new NavigationInput($command);
        $this->setAcceptKey($this->command->getAnsi()->keyEnter());
    }

    /**
     * Change exit key from default "Enter".
     *
     * @param string $key
     */
    public function setAcceptKey(string $key): void
    {
        $this->acceptKey = strtolower($key);
    }

    /**
     * Set a helper text that tells the user how it works.
     * You can add "%s" to your text which will represent the expected exit key.
     *
     * @example Text: Use arrow keys to navigate and press (%s) to select.
     * @example Usage: $this->setHelperText(self::HELPER_TEXT);
     *
     * @param string $text
     */
    public function setHelperText(string $text): void
    {
        $this->helperText = $text;
    }

    /**
     * Select an item with a caller-provided renderer.
     *
     * The renderer receives the zero-based index and a list of labels on the
     * initial render and whenever the selection moves. Render one row per
     * label so the cursor can return to the start of the menu. With numbered
     * input, the renderer runs before the menu and again if the choice changes.
     *
     * @psalm-suppress DeprecatedMethod Existing navigation() overrides handle this call.
     */
    public function navigate(string $message, array $items, callable $call): void
    {
        // Keep dispatching to existing subclasses that override navigation().
        $this->navigation($message, $items, $call);
    }

    /**
     * Navigate questions.
     *
     * @param string $message
     * @param array $items
     * @param callable $call
     * @return void
     * @throws Exception
     * @deprecated Use navigate() to select an item.
     */
    public function navigation(string $message, array $items, callable $call): void
    {
        $this->setItems($items);
        if (!$this->command->supportsNavigation()) {
            $call($this->index, $this->items);
            $key = $this->command->inputSelect($message, $items);
            $index = array_search($key, $this->values, true);
            if ($index === false) {
                throw new PromptException('The input selection did not return an available choice.');
            }
            if ($index !== $this->index) {
                $this->index = $index;
                $call($this->index, $this->items);
            }
            return;
        }

        $this->input->withMode(function () use ($message, $call): void {
            $render = function () use ($call): void {
                $call($this->index, $this->items);
                $this->streamHelperText();
            };
            $this->command->title($message);
            $render();
            $this->input($render);
        });
    }

    /**
     * @internal Use Command::selectWithSearch() to select a filtered item.
     * @param non-empty-array<int|string, string> $items
     * @param callable(int, list<string>): void $renderMenu
     */
    public function navigateSearch(
        string $message,
        array $items,
        int $rows,
        int $columns,
        callable $renderMenu
    ): int|string {
        $window = min(self::SEARCH_ROWS, $rows - 2);
        $width = $columns - 1;
        return $this->input->withMode(function () use ($message, $items, $renderMenu, $window, $width): int|string {
            $this->command->title($message);
            $this->command->line('Type to filter. Use arrows to move and Enter to select.');
            $query = '';
            $matches = $items;
            $index = $offset = $height = 0;
            while (true) {
                $this->clearLines($height);
                $this->command->line(SearchSelection::displayQuery($query, $width));
                $labels = array_values(array_slice($matches, $offset, $window));
                if ($labels === []) {
                    $this->command->line(SearchSelection::clip('No matches.', $width));
                } else {
                    $renderMenu($index - $offset, array_map(
                        static fn (string $label): string => SearchSelection::clip($label, $width - 5),
                        $labels
                    ));
                }
                $height = 1 + max(1, count($labels));

                do {
                    $key = $this->input->readSearchKey();
                    // A terminal or a paste can deliver CRLF in separate reads.
                    if ($key === "\r" && $this->command->inputIsReady(50000)) {
                        $this->command->finishInputEnter();
                    }
                    if (($key === "\r" || $key === "\n") && $matches !== []) {
                        return array_keys($matches)[$index];
                    }
                    $next = match (true) {
                        in_array($key, self::ARROW_UP, true) => max(0, $index - 1),
                        in_array($key, self::ARROW_DOWN, true) => max(0, min(count($matches) - 1, $index + 1)),
                        default => $index,
                    };
                    $filter = match (true) {
                        $key === "\x08" || $key === "\x7f" => preg_replace('/.\z/u', '', $query) ?? $query,
                        $key !== '' && ord($key[0]) >= 0x20 => $query . $key,
                        default => $query,
                    };
                } while ($next === $index && $filter === $query);

                if ($filter !== $query) {
                    $query = $filter;
                    $matches = SearchSelection::filter($items, $query);
                    $index = $offset = 0;
                } else {
                    $index = $next;
                    $offset = min($index, max($offset, $index - $window + 1));
                }
            }
        }, '-istrip');
    }

    /**
     * @internal Use Command::multiSelect() to select several items.
     * @param array<int|string> $defaults
     * @return list<int|string>
     */
    public function navigateMultiple(string $message, array $items, array $defaults): array
    {
        $this->setItems($items);
        $positions = array_flip($this->values);
        $selected = [];
        foreach ($defaults as $default) {
            if ((!is_int($default) && !is_string($default)) || !isset($positions[$default]) ||
                $this->values[$positions[$default]] !== $default) {
                throw new InvalidArgumentException('Each default must be an available choice key.');
            }
            $selected[$positions[$default]] = true;
        }

        if ($this->command->supportsNavigation()) {
            $selected = $this->selectMultipleInTerminal($message, $selected);
        } else {
            $selected = $this->selectMultipleByNumber($message, $selected);
        }

        return array_values(array_filter(
            $this->values,
            static fn (int $index): bool => isset($selected[$index]),
            ARRAY_FILTER_USE_KEY
        ));
    }

    /**
     * Get the interactive prompts value
     *
     * @return int|string
     */
    public function getValue(): int|string
    {
        return $this->values[$this->index] ?? 0;
    }

    /**
     * Get the interactive prompts item
     *
     * @return string
     */
    public function getItem(): string
    {
        return (string)($this->items[$this->index] ?? "");
    }

    /**
     * Interactive navigate between choices
     *
     * @param callable $call Will prompt to callable
     * @return void
     * @throws Exception
     */
    public function input(callable $call): void
    {
        $this->readKeys($call);
    }

    private function setItems(array $items): void
    {
        if ($items === []) {
            throw new InvalidArgumentException('You cannot input an empty array!', 1);
        }
        $this->index = 0;
        $this->items = array_values($items);
        $this->values = array_keys($items);
    }

    /**
     * @param array<int, true> $selected
     * @return array<int, true>
     */
    private function selectMultipleInTerminal(string $message, array $selected): array
    {
        $this->input->withMode(function () use ($message, &$selected): void {
            $this->command->title($message);
            $this->setHelperText('Use arrow keys to navigate, Space to toggle and (%s) to accept.');
            $render = function (int $index) use (&$selected): void {
                foreach ($this->items as $position => $item) {
                    $marker = isset($selected[$position]) ? 'x' : ' ';
                    $label = "[$marker] $item";
                    $this->command->line($position === $index ? $this->command->getAnsi()->selectedItem($label) : $label);
                }
                $this->streamHelperText();
            };
            $toggle = static function (int $index) use (&$selected): void {
                if (isset($selected[$index])) {
                    unset($selected[$index]);
                } else {
                    $selected[$index] = true;
                }
            };
            $render($this->index);
            $this->readKeys($render, $toggle);
        });
        return $selected;
    }

    /**
     * @param array<int, true> $defaults
     * @return array<int, true>
     */
    private function selectMultipleByNumber(string $message, array $defaults): array
    {
        $this->command->line($message);
        foreach ($this->items as $index => $item) {
            $number = $index + 1;
            $marker = isset($defaults[$index]) ? 'x' : ' ';
            $this->command->line("$number: [$marker] $item");
        }
        while (true) {
            $line = trim($this->command->ask("Enter comma-separated numbers, leave blank for defaults, or type 'none'"));
            if ($line === '') {
                return $defaults;
            }
            if (strtolower($line) === 'none') {
                return [];
            }
            $selected = [];
            foreach (explode(',', $line) as $choice) {
                $choice = trim($choice);
                $number = (int)$choice;
                if (!preg_match('/\A[0-9]+\z/', $choice) || $number < 1 || $number > count($this->items)) {
                    continue 2;
                }
                $selected[$number - 1] = true;
            }
            return $selected;
        }
    }

    private function readKeys(callable $render, ?callable $toggle = null): void
    {
        $enterKeys = in_array($this->acceptKey, ["\r", "\n", "\r\n"], true) ? ["\r", "\n"] : [$this->acceptKey];
        $knownKeys = array_merge(self::ARROW_UP, self::ARROW_DOWN, $enterKeys);
        while (true) {
            $key = $this->readKey($knownKeys);
            $previous = $this->index;
            if (in_array($key, self::ARROW_UP, true)) {
                $this->index = max(0, $this->index - 1);
            } elseif (in_array($key, self::ARROW_DOWN, true)) {
                $this->index = max(0, min(count($this->items) - 1, $this->index + 1));
            } elseif (in_array($key, $enterKeys, true)) {
                if ($key === "\r") {
                    $this->command->finishInputEnter();
                }
                return;
            } elseif ($key === ' ' && $toggle !== null) {
                $toggle($this->index);
            } else {
                continue;
            }
            if ($this->index !== $previous || $key === ' ') {
                $this->clearLines(count($this->items) + ($this->helperText === null ? 0 : 3));
                $render($this->index);
            }
        }
    }

    /** @param list<string> $knownKeys */
    private function readKey(array $knownKeys): string
    {
        $key = $this->input->readByte();
        // Assemble escape sequences even when the terminal delivers one byte at a time.
        while (true) {
            $key = $key[0] === "\033" ? $key : strtolower($key);
            foreach ($knownKeys as $known) {
                if ($known !== $key && str_starts_with($known, $key)) {
                    // A standalone Escape can also be the first byte of an arrow.
                    if (in_array($key, $knownKeys, true) && !$this->command->inputIsReady(50000)) {
                        return $key;
                    }
                    $byte = $this->input->readByte();
                    $key = in_array($byte, ["\033", "\r", "\n"], true) ? $byte : $key . $byte;
                    continue 2;
                }
            }
            return $key;
        }
    }

    /**
     * Get the expected navigation key
     *
     * @param string $key
     * @return string
     */
    protected function getKeyName(string $key): string
    {
        if ($key === "\033") {
            return 'escape';
        }
        if ($key === "\r" || $key === "\r\n") {
            return 'enter';
        }
        $check = $this->escBreaker($key);
        /** @var array<string, string> $nav */
        $nav = $this->command->getAnsi()::NAV;
        return ($nav[$check] ?? $key);
    }

    /**
     * Get helper text if set/enabled
     *
     * @return void
     */
    protected function streamHelperText(): void
    {
        if (is_string($this->helperText)) {
            $message = sprintf($this->helperText, ucfirst($this->getKeyName($this->acceptKey)));
            $output = $this->command->getAnsi()->style(["italic"], "\n" . $message) . "\n\n";
            $this->command->getStream()->write($output);
        }
    }

    /**
     * Will escape breaks so they are show-able
     *
     * @param string $string
     * @return string
     */
    protected function escBreaker(string $string): string
    {
        return str_replace(["\n", "\r", "\t"], ['\n', '\r', '\t'], $string);
    }

    /**
     * Clear lines
     *
     * @param int $lines Total lines to clear
     * @return void
     * @throws Exception
     */
    public function clearLines(int $lines): void
    {
        if ($lines <= 0 || !$this->command->hasCursorOutput()) {
            return;
        }
        // Move the cursor up to the start
        $this->command->getStream()->write($this->command->getAnsi()->cursorUp($lines));
        for ($i = 0; $i < $lines; $i++) {
            $this->command->getStream()->write($this->command->getAnsi()->clearDown());
        }
        // Move the cursor "back" up to the start
        $this->command->getStream()->write($this->command->getAnsi()->cursorUp($lines));
    }
}
