# Prompts guide

## Ask a question with Command

Save this as `command.php` next to your project's `vendor` directory. Run `TERM=dumb php command.php` in a terminal to try the numbered menu shown below. On Windows, run `php command.php`. The examples use the API in this checkout. See the [installation instructions](../README.md#installation) to try it locally.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Exceptions\PromptException;

$command = new Command();
$command->title('Export report');

try {
    $name = $command->ask('Report name');
    $format = $command->select('Output format', ['text' => 'Plain text', 'json' => 'JSON']);
    $command->success("Selected $format for $name.");
} catch (PromptException $exception) {
    $command->error($exception->getMessage());
    exit(1);
}
```

```text
Export report
Report name: Quarterly sales
Output format (1-2)
1: Plain text
2: JSON
Input your answer: 2
Selected json for Quarterly sales.
```

`select()` returns the original array key, so choosing the second row gives you `json`. In a terminal with cursor navigation, use the arrows and Enter instead of entering a number.

## Collect installer settings with Prompt

Use `Prompt` when an array can describe the questions and control when to proceed. Save this as `installer.php` and run `php installer.php`. Try `ab` to see validation retry, then enter `Maple` and answer `yes` to approve the settings. Answering `no` ends the workflow and returns `false`.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Prompt;

$installer = (new Prompt())->setTitle('Project installer')->set([
    'project' => [
        'message' => 'Project name',
        'validate' => ['length' => [3, 40]],
        'error' => 'Enter a name with 3 to 40 characters.',
    ],
    'install' => ['type' => 'confirm', 'message' => 'Install this project?'],
]);

$answers = $installer->prompt();
if ($answers === false) {
    exit(1);
}
$installer->getCommand()->success('Installation approved for ' . $answers['project'] . '.');
```

[Validation](#validate-a-direct-answer) · [Search](#search-a-list-of-choices) · [Progress](#track-work-as-it-completes) · [Formatted output](#formatted-output) · [Command reference](#command-input-and-output) · [Workflow rows](#row-options)

## Validate a direct answer

Use `askValidated()` to retry a question until it passes. A rule map uses the same [rules and arguments](#stored-rule-reference) as a stored workflow and is checked before the prompt reads input. For an application-specific check, pass a trusted PHP callable that receives the exact string entered. Return `true` to accept or `false` to show the error and ask again.

Save this as `validate.php` and run `php validate.php`. Try `me` before `avery@example.com` and `Sales 2027` before `sales-2027`.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Command;

$command = new Command();
$email = $command->askValidated('Contact email', ['isEmail' => []], 'Enter an email address.');
$slug = $command->askValidated(
    'Workspace slug',
    static fn (string $value): bool => preg_match('/\A[a-z0-9-]+\z/', $value) === 1,
    'Use lowercase letters, digits, or hyphens.'
);
$command->success("Workspace $slug will use $email.");
```

## Search a list of choices

Save this as `search.php` and run `php search.php` in a terminal with cursor navigation. Type `customer` to filter, use Backspace to edit, move with Up or Down, and press Enter to select. The menu shows up to eight matches at a time and scrolls as you move. Search matches a case-insensitive, literal substring of a label and keeps the original keys and order, including choices that share a label.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Command;

$command = new Command();
$dataset = $command->selectWithSearch('Choose a dataset', [
    'sales' => 'Sales totals',
    'customer-activity' => 'Customer activity',
    'customer-totals' => 'Customer totals',
]);
$command->line("Dataset key: $dataset");
```

With piped input, the first line is the filter and the second is a one-based position among the matches. A blank filter shows all choices. If nothing matches, enter a new filter. This pipe selects `customer-totals`.

```sh
printf 'customer\n2\n' | TERM=dumb php search.php
```

```text
Choose a dataset (filter, or leave blank for all): Choose a dataset (1-2)
1: Customer activity
2: Customer totals
Input your answer: Dataset key: customer-totals
```

## Stored workflow definitions

Use a `search` row to offer the same interaction in a workflow loaded from JSON. Save this definition as `setup.json`. It also shows how to combine validation rules and use `continue` for nested questions.

```json
{
  "contact": {
    "message": "Email address or five-digit PIN",
    "validate": {
      "oneOf": [{
        "isEmail": [],
        "allOf": [{"isMatchingPattern": ["0-9"], "length": [5, 5]}]
      }]
    },
    "error": "Enter an email address or a five-digit PIN."
  },
  "dataset": {
    "type": "search",
    "message": "Choose a dataset",
    "items": {
      "sales": "Sales totals",
      "customer-activity": "Customer activity",
      "customer-totals": "Customer totals"
    }
  },
  "details": {
    "type": "continue",
    "items": {
      "date": {"message": "Start date", "validate": {"isDate": ["d/m/Y"]}, "error": "Use DD/MM/YYYY."},
      "confirm": {"type": "confirm", "message": "Save these settings?"}
    }
  }
}
```

Save this as `stored.php` beside `setup.json` and run `php stored.php`. Enter `12345`, search for `customer` and select Customer totals, then enter `05/03/2027` and `yes`. For numbered input, supply `customer` and `2` on separate lines.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Prompt;

$definition = json_decode(file_get_contents(__DIR__ . '/setup.json'), true, 512, JSON_THROW_ON_ERROR);
$prompt = (new Prompt())->setTitle('Setup');
$answers = $prompt->runDefinition($definition);
if ($answers === false) {
    exit(1);
}
$prompt->getCommand()->success('Setup approved for ' . $answers['dataset'] . ' on ' . $answers['details']['date'] . '.');
```

Each `runDefinition()` call checks the full definition before interacting and starts from the first row. Application code can use the answers when the run succeeds. See the [stored definition reference](#stored-definition-reference) for accepted data.

## Nested rows and callbacks

A `continue` row reuses the parent command and suppresses the nested header. In trusted PHP, an `items` callable receives the preceding accepted value and the current zero-based row index. A nested decline also aborts the parent workflow.

Save this as `database.php`. Answer `yes`, provide a host, and confirm with `yes` to see the nested host in the summary.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Prompt;

$prompt = new Prompt();
$prompt->set([
    'remote' => ['type' => 'toggle', 'message' => 'Use a remote database?'],
    'database' => [
        'type' => 'continue',
        'items' => static fn (int $remote, int $index): array|false => $remote === 1 ? [
            'host' => [
                'message' => 'Database host',
                'validator' => static fn (string $host): bool => strlen($host) >= 3,
                'error' => 'Enter at least three characters.',
            ],
            'connect' => ['type' => 'confirm', 'message' => 'Use this host?'],
        ] : false,
    ],
]);

$answers = $prompt->prompt();
if ($answers === false) {
    exit(1);
}
$prompt->getCommand()->line($answers['database']['host'] ?? 'Using the local database.');
```

## Track work as it completes

Save this as `progress.php` and run `php progress.php report.csv`. It creates a new CSV file and advances the bar after each successful write. Choose a fresh output filename for each run.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Command;

$rows = [['Region', 'Total'], ['North', 12], ['South', 18]];
$file = fopen($argv[1] ?? 'report.csv', 'x');
if ($file === false) {
    exit(1);
}

$bar = (new Command())->progressBar(count($rows), width: 12);
try {
    foreach ($rows as $row) {
        if (fputcsv($file, $row, escape: '') === false) {
            throw new RuntimeException('Could not write the report.');
        }
        $bar->advance();
    }
} finally {
    fclose($file);
    $bar->finish();
}
```

A cursor-capable terminal updates the same line from `0/3` through `[============] 3/3`. Reaching the total finishes the bar automatically. If a write fails after one row, `finish()` ends the line at `1/3`. When output is redirected or cursor controls are unavailable, the bar writes just the final `done/total` line. For example, `php progress.php another-report.csv > progress.log` writes the following to the log.

```text
3/3
```

## Formatted output

### Design a prompt with ANSI styles

Use styled spans to make the current action and settings easier to scan. Here `reverse()` marks the `EXPORT` label inside a blue background that resumes for `Report settings`. `dim()` de-emphasizes the hint, `underline()` marks the current format, and `strikethrough()` marks the retired format. The words `current` and `retired` carry the same meaning in plain output.

Save this as `report-prompt.php`. In an ANSI-capable Unix terminal, run `TERM=xterm-256color php report-prompt.php` to see the styles. Run `php report-prompt.php --plain` to see the plain version below.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Command;

$command = new Command();
$ansi = $command->getAnsi();
if (in_array('--plain', $argv, true)) {
    $ansi->disableAnsi(true);
}

$command->line($ansi->blueBg($ansi->reverse('EXPORT') . ' Report settings'));
$command->line($ansi->dim('The report includes the selected sections.'));
$command->line('Format: ' . $ansi->underline('JSON') . ' (current), ' . $ansi->strikethrough('XML') . ' (retired)');
$name = $command->ask($ansi->bold('Report name'));
$command->success("Ready to export $name.");
```

```text
[EXPORT Report settings]
The report includes the selected sections.
Format: JSON (current), XML (retired)
Report name: Quarterly sales
Ready to export Quarterly sales.
```

To style an entire string, you can also pass a style name or an ordered list of names to `style()`, for example `style(['bold', 'blue'], $text)`.

### Write help with Blocks

Use `Blocks` to build help sections, show examples, and align tables through the same command output. Save this as `help.php` and run `php help.php`.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Themes\Blocks;

$command = new Command();
$blocks = new Blocks($command);
$blocks->addHeadline('Export help');
$blocks->addSection('Usage', static fn (Blocks $section): Blocks => $section
    ->addOption('--format', 'Choose an output format')
    ->addExample('report --format=json', 'Export a JSON report'));
$blocks->table(['Format', 'Description'], [['text', 'Plain text'], ['json', 'JSON']]);
$blocks->addCode('$command->status("Preparing report");');
```

A section can use a literal description or a callback. Return the builder from a callback to display its options, list entries, or examples. `addOption()`, `addList()`, and `addExample()` return a new builder, so chain the calls or reassign the result. `addCode()` prints the source with PHP token styles when ANSI and the tokenizer are available.

`table($headers, $rows)` takes a non-empty list of column headings and a list of rows with one cell per heading. Cells are scalars or stringable objects with single-line, printable UTF-8 text. Empty rows print only the headings. ANSI text styles are preserved without taking up columns. Wide characters and combining marks are accounted for, and emoji widths can vary by terminal.

### Custom navigation

Use `Navigation::navigate()` to decide how a menu looks. The callback receives the zero-based highlighted index and the ordered labels. Here the highlighted row uses reverse video and starts with `>`, so focus remains visible in plain output. Save this as `menu.php` and run `php menu.php`.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Navigation;

$command = new Command();
$navigation = new Navigation($command);
$navigation->setHelperText(Navigation::HELPER_TEXT);
$navigation->navigate('Choose a format', ['text' => 'Plain text', 'json' => 'JSON'],
    static function (int $current, array $labels) use ($command): void {
        foreach ($labels as $index => $label) {
            $command->line($current === $index
                ? $command->getAnsi()->reverse("> $label")
                : "  $label");
        }
    }
);
$command->success('Selected ' . $navigation->getItem());
```

Print one terminal row per item and keep labels short enough to avoid wrapping. Cursor navigation moves up by a relative row count before redrawing. Numbered fallback calls the renderer before displaying the numbered choices and again if the chosen index changes. After acceptance, `getValue()` returns the original choice key and `getItem()` returns its label. `setAcceptKey()` changes the terminal acceptance key from Enter.

## Command input and output

### Streams and capabilities

| Method | Behavior |
| --- | --- |
| `new Command($stream = null, $input = null)` | Defaults to stdout for output and stdin for input. A PSR-7 response supplies its body as the output stream. Pass a PSR-7 stream such as `new MaplePHP\Http\Stream(STDERR)` to write prompts to stderr. |
| `withStream($stream)` | Returns a copy with a different PSR-7 output stream and the same input. |
| `getStream()`, `getInput()` | Return the configured PSR-7 output and input streams, respectively. |
| `getAnsi()` | Returns the `Ansi` instance for styling strings and building terminal controls. |
| `hasTerminalInput()` | Checks whether input uses the process's stdin terminal. |
| `hasCursorOutput()` | Checks whether the configured output can receive cursor controls. |
| `supportsNavigation()` | Checks whether input, output, and Unix terminal controls can support cursor-based navigation. |
| `getStty()` | Returns the `SttyWrapper` for low-level Unix terminal settings. |

Pass your configured command to `new Prompt($command)` to use those streams for the full workflow, including nested prompts.

### Questions and choices

| Method | Result |
| --- | --- |
| `ask($message)`, `readline($message)` | Read a string. An empty line returns `''`. Leading and trailing whitespace are preserved. `readline()` also backs `ask()`. |
| `askValidated($message, $validator, $error = 'Please try again.')` | Returns the accepted string after a rule map or trusted boolean callback passes it. |
| `mask($message)` | Reads a string without echoing terminal input. Use it for passwords. |
| `list($message)` | Returns trimmed strings split on commas. Blank entries remain as `''`. |
| `select($message, $items)` | Returns the chosen `int` or `string` key from a non-empty array. |
| `selectWithSearch($message, $items)` | Filters choices by label and returns the original key. Labels must be non-empty, printable, single-line UTF-8 strings. |
| `inputSelect($message, $choices)` | Always reads a numbered choice and returns the original key. |
| `multiSelect($message, $items, $defaults = [])` | Returns unique original choice keys in declaration order. Defaults are original keys. |
| `toggle($message)`, `inputToggle($message)` | Return integer `1` for yes or `0` for no. `inputToggle()` always reads `yes` or `no` as text. |
| `confirm($message)` | Reads `yes` or `no` and returns a boolean. |

### Messages and progress

The message methods listed with `$break` write a newline by default. Pass `false` to omit the newline.

| Method | Behavior |
| --- | --- |
| `line($message = '', $break = true)` | Writes a line and returns `void`. Call with no arguments to print a blank line. |
| `title($message, $break = true)` | Writes a bold heading and returns `void`. |
| `success($message, $break = true)`, `status($message, $break = true)`, `warning($message, $break = true)` | Write a green, blue, or yellow message and return `void`. |
| `error($message, $break = true)` | Writes a red error to the configured output and returns `false`. |
| `progressBar($total, $width = 40)` | Creates a `ProgressBar`. Call `advance($steps = 1)` after work completes and `finish()` to end the display at its current count. |
| `progress($expectedRows, $maxLength = 100, $sleep = null)` | Runs a fixed-length animation and returns `void`. |

`progressBar()` requires a non-negative total and a positive width. `advance()` rejects negative steps, ignores zero and caps the count at the total. A zero total finishes immediately as `0/0`. Once finished, further advances and repeated `finish()` calls produce no output.

`progress()` writes `$maxLength` cells and a newline when both dimensions are positive. Either dimension can be zero to write a blank line. Negative dimensions throw `InvalidArgumentException`. The optional delay is in milliseconds. A delay callback runs once per cell and receives `($i, $length)` using the original scale. For scale `min($expectedRows, $maxLength) / max($expectedRows, $maxLength)`, `$i` is the zero-based frame times the scale and `$length` is `($maxLength - 0.5)` times the scale. The callback can return a positive integer delay or `0` to continue immediately.

### Supported legacy names

| Method | Behavior |
| --- | --- |
| `message($message, $getLine = false)` | Writes a line and returns `false` by default. With `$getLine` set to `true`, it asks a question and returns a string. Use `line()` and `ask()` in new code. |
| `approve($message, $break = true)` | Writes a success message and returns `false`. Use `success()` in new code. |
| `statusMsg($message, $break = true)` | Writes a status message and returns `false`. Use `status()` in new code. |

See the [migration notes](migration.md) for additional aliases and upgrade details.

### Terminals, pipes, and end of input

- Arrow-key menus require terminal stdin, cursor-capable output, and usable Unix `stty`. Use Up and Down to move and Enter to accept. In a multi-select menu, Space toggles the current choice. Search also uses numbered input when the terminal is too small to display its live menu.
- With a pipe, redirected output, plain terminal settings, or Windows, a single choice uses one-based positions. Search first reads a filter line. A multi-select accepts comma-separated positions, a blank line to keep the defaults, or `none` to clear them. Invalid positions retry. The selected values are the original keys, including integer `0`.
- Masked input uses `stty` on a supported Unix stdin terminal and PowerShell on a native Windows stdin console. For injected input, use a recognized stdin terminal or a genuinely non-echoing source such as a pipe or memory stream. The caller controls whether a custom PSR stream echoes input. Recognized terminals that cannot be masked raise `PromptException`. The package's Windows CI job exercises redirected input.
- Direct reads and `promptLine()` throw `InputExhaustedException` if no answer remains. A final non-empty line without a newline still counts as an answer, and a blank line can apply a default. Raw terminal menus and masked reads report a handled Ctrl+C as `InputInterruptedException`. Both exceptions extend `PromptException`. `prompt()` and `runDefinition()` return `false` for either exception. Other input failures, such as failure to configure masked entry, can still throw `PromptException`.
- `getAnsi()->disableAnsi(true)` disables generated ANSI styling and cursor navigation. Passing `false` restores automatic detection. Detection uses `TERM` and the OS. A redirected stream can still receive text styles when `TERM` indicates ANSI support. Check `hasCursorOutput()` before writing cursor controls or set `TERM=dumb` for plain output.

## Trusted PHP workflows

`Prompt::set($rows)` replaces the queue, `add($name, $row)` adds or replaces one row, and `promptLine($row)` asks one question directly without consuming the queue. `getCommand()` returns the workflow command. `setTitle()` and `setDescription()` customize the header. `disableHeaderInfo(true)` hides the header and its keyboard hint.

Call `prompt()` to process queued rows in declaration order and get answers keyed by row name. Successful rows are removed as the run advances. If a confirmation is declined, EOF occurs, or input is interrupted, the run returns `false` and discards its partial results. A subsequent call on the same `Prompt` resumes at the first unfinished row using the available input and returns answers for the remaining rows. If a nested workflow aborts, its `continue` row stays queued and starts over when resumed. Call `set($rows)` again to repeat the full sequence, or use `runDefinition()` for a data-only workflow that starts fresh on every call.

### Row options

| Key | Use |
| --- | --- |
| `type` | One of the types below, with `text` as the default. |
| `message` | The prompt or notice to display. Required except on `continue`. |
| `default` | A replacement for an empty text or masked answer. For `multiselect`, use a list of original choice keys. Defaults on masked input stay hidden. |
| `items` | A choice map for `select`, `search`, or `multiselect`, or nested rows for `continue`. In trusted PHP a `continue` row also accepts a callable. |
| `validate` | A rule map such as `['length' => [3, 40], 'isEmail' => []]` or a legacy callable in trusted PHP. |
| `validator` | A trusted PHP callable. Return `true` to accept or `false` to retry. Use either `validator` or `validate` on a row. |
| `error` | A string to print on a failed validation attempt, or a trusted PHP callable taking `($rule, $input, $row)` and returning a string. The rule is `null` for callback validation. |
| `confirm` | A message printed after successful validation. On a `confirm` row it prints only after `yes`. |

| `type` | Value returned in the workflow |
| --- | --- |
| `text` | The typed string or its default. |
| `password`, `mask`, `invisible` | The hidden answer or its default. |
| `list` | An array of trimmed comma-separated strings. |
| `select`, `search` | The original choice key. Search filters by label before selection. |
| `multiselect` | A list of selected keys in declaration order. A top-level `required` or `isRequired` rule requires at least one selection and accepts a key of `0`. |
| `toggle` | Integer `1` or `0`. |
| `confirm` | Integer `1` for yes. A no aborts the workflow. |
| `continue` | An array of nested answers. A trusted `items` callback can return `false` to skip its nested questions, recording `true` for the row. |
| `message` | Displays text without adding an answer. |

Text `0` and the integer choice key `0` count as answers. For workflows that handle passwords, read the masked field from the result only where it is needed and omit it from summaries.

## Stored definition reference

`runDefinition(array $steps)` checks all rows, nested `items`, defaults, and rule arguments before writing a prompt or reading input. On invalid data it throws `InvalidArgumentException`. Each call starts with fresh rows and shares the configured command and header. The trusted queue set with `set()` and `add()` remains independent.

Store an object keyed by row name. Use scalar values, `null`, and arrays or objects that decode to PHP arrays. `items` on `continue` contains more named rows. `items` on selections is a non-empty map of keys to string labels. Search requires non-empty, printable, single-line UTF-8 labels. A text or masked `default` must be scalar or `null`. A multiselect `default` must be a list of existing choice keys with matching types. Use strings for `message`, `error`, and `confirm`. `validate` accepts only rule maps from the allowlist, and `message` rows only display text. PHP callables, arbitrary validation methods, DNS or file rules, and unknown fields are rejected.

### Validation maps

A validation map keys each rule by name and provides an array of arguments in parameter order. Use `[]` for rules with no arguments. Top-level rules all need to pass. `oneOf` and `allOf` take one nested rule map, so the map must appear inside the argument array, as in `['oneOf' => [['isEmail' => [], 'isUrl' => []]]]`. `oneOf` passes if any nested rule passes and `allOf` passes if every nested rule passes. An empty `oneOf` fails and an empty `allOf` passes.

For array answers such as a comma-separated list or multi-select, rules and callable validators run on each item or choice key. The top-level multiselect required rule checks the selection as a whole. Trusted rule maps pass each value as a string to MaplePHP Validate. Stored rule maps check the typed value, so a strict comparison to `0` matches an integer key, while a comparison to `'0'` matches text input. In trusted PHP, a callable in `validate` uses the legacy polarity of `true` for retry and `false` for accept. Both callable forms must return a boolean.

### Stored rule reference

The names in either column below are accepted in a stored definition, including inside `oneOf` and `allOf`.

| Canonical rules | Aliases | Positional arguments |
| --- | --- | --- |
| `isRequired`, `isEmail`, `isNumber`, `isUrl`, `isPhone` | `required`, `email`, `number`, `url`, `phone` | `[]` |
| `isBool`, `isBoolVal`, `isFloat`, `isInt`, `isPositive`, `isNegative` | `bool`, `boolVal`, `float`, `int`, `positive`, `negative` | `[]` |
| `isTrue`, `isFalse`, `isTruthy`, `isFalsy`, `isArray`, `isObject` | | `[]` |
| `isHexColor`, `isString`, `isAlpha`, `isLowerAlpha`, `isUpperAlpha` | `hex`, `string`, `atoZ`, `lowerAtoZ`, `upperAtoZ` | `[]` |
| `length`, `isZip` | `zip` for `isZip` | `[minimum]` or `[minimum, maximum]`. Non-negative integers, with an optional `null` maximum and any numeric maximum at least the minimum. |
| `min`, `max` | | `[limit]` as a finite number. |
| `isAge`, `isLengthEqualTo` | `age`, `equalLength` | `[minimumAge]` or `[length]` respectively, as a non-negative integer. |
| `isLossyPassword`, `isStrictPassword` | `lossyPassword`, `strictPassword` | `[]` or `[length]` as an integer from 0 to 65535. |
| `isDate`, `isDateWithTime` | `date`, `dateTime` | `[]` or `[format]` as a non-empty date format string. The defaults are `Y-m-d` and `Y-m-d H:i:s`. |
| `isValidVersion`, `isDomain` | `validVersion`, `domain` | `[]` or `[strict]` as a boolean. Strict mode is off for versions and on for domains by default. Domain validation checks syntax. |
| `versionCompare` | | `[version]` or `[version, operator]`, both strings. Operators are `!=`, `<`, `<=`, `<>`, `=`, `==`, `>`, `>=`, `eq`, `ge`, `gt`, `le`, `lt`, `ne`. The default is `==`. |
| `isEqualTo`, `isNotEqualTo` | `equal`, `notEqual` | `[expected]` as a scalar or `null`, compared strictly. |
| `isMatchingPattern` | `pregMatch` | `[range]`, a character-class contents string such as `'A-Z0-9'`. |
| `oneOf`, `allOf` | | `[ruleMap]`, recursively subject to the same rules and argument checks. |

For trusted workflows, use `isDate` with an explicit format for dates and date-times, and `isValidVersion` for versions. These canonical methods are available at the package's Validate 2.0.0 floor, including when nested in a trusted `oneOf` or `allOf` rule.
