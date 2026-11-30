# Prompts guide

The [quickstarts](../README.md) show direct calls with `Command` and a workflow with `Prompt`. The PHP examples below are standalone scripts. Save them next to your project's `vendor` directory and run them with `php`.

## Command input and output

A `Command` reads from standard input and writes to standard output by default. Pass a PSR-7 output stream or response as `stream` and a separate PSR-7 stream as `input`. When given a response, `Command` writes to its body. To send prompts to stderr while reading stdin, pass a `MaplePHP\Http\Stream` wrapping `STDERR` as `stream`. `withStream()` returns a copy with a different output stream and keeps the same input. Pass the command to `new Prompt($command)` to use those streams for the full workflow, including nested prompts.

| Method | Result |
| --- | --- |
| `ask($message)` | A `string`, including an empty line as `''`. Leading and trailing whitespace are preserved. |
| `mask($message)` | A `string` read without echoing the answer. Use it for passwords. |
| `list($message)` | An array of trimmed strings split on commas. Blank entries remain as `''`. |
| `select($message, $items)` | The chosen `int` or `string` key from a non-empty array of choices. |
| `multiSelect($message, $items, $defaults = [])` | A list of unique original choice keys in declaration order. Defaults are original keys. |
| `toggle($message)` | Integer `1` for yes or `0` for no. |
| `confirm($message)` | Boolean `true` for yes or `false` for no. |
| `line($message = '', $break = true)` | Writes a line. Pass `false` for `$break` to omit the newline. Returns `void`. |
| `title()`, `success()`, `status()`, `warning()` | Write styled output and return `void`. |
| `error($message, $break = true)` | Writes an error to the configured output and returns `false`. |

### Terminals, pipes, and end of input

- Arrow-key menus require terminal stdin, cursor-capable output, and usable Unix `stty`. Use Up and Down to move and Enter to accept. In a multi-select menu, Space toggles the current choice.
- With a pipe, redirected output, plain terminal settings, or Windows, a single choice uses one-based positions. A multi-select accepts comma-separated positions, a blank line to keep the defaults, or `none` to clear them. Invalid positions retry. The selected values are the original keys, including integer `0`. `inputSelect()` and `inputToggle()` explicitly use line input. Both `confirm()` and the line-based toggle expect `yes` or `no`.
- Masked input uses `stty` on a supported Unix stdin terminal and PowerShell on a native Windows stdin console. For injected input, use a recognized stdin terminal or a genuinely non-echoing source such as a pipe or memory stream. The caller controls whether a custom PSR stream echoes input. Recognized terminals that cannot be masked raise `PromptException`. The package's Windows CI job exercises redirected input.
- Direct reads and `promptLine()` throw `InputExhaustedException` if no answer remains. A final non-empty line without a newline still counts as an answer, and a blank line can apply a default. Raw terminal menus and masked reads report a handled Ctrl+C as `InputInterruptedException`. Both exceptions extend `PromptException`. `prompt()` and `runDefinition()` return `false` for either exception. Other input failures, such as failure to configure masked entry, can still throw `PromptException`.
- `getAnsi()->disableAnsi(true)` disables generated ANSI styling and cursor navigation. Passing `false` restores automatic detection. The detection uses `TERM` and the OS. A redirected stream can still receive text styles when `TERM` indicates ANSI support. Check `hasCursorOutput()` before writing cursor controls or set `TERM=dumb` for plain output.

## Trusted PHP workflows

`Prompt::set($rows)` replaces the queue, `add($name, $row)` adds or replaces one row, and `promptLine($row)` asks one question directly without consuming the queue. `setTitle()` and `setDescription()` customize the header. `disableHeaderInfo(true)` hides the header and its keyboard hint.

Call `prompt()` to process queued rows in declaration order and get answers keyed by row name. Successful rows are removed as the run advances. If a confirmation is declined, EOF occurs, or input is interrupted, the run returns `false` and discards its partial results. A subsequent call on the same `Prompt` resumes at the first unfinished row using the available input and returns answers for the remaining rows. If a nested workflow aborts, its `continue` row stays queued and starts over when resumed. Call `set($rows)` again to repeat the full sequence, or use `runDefinition()` for a data-only workflow that starts fresh on every call.

### Row options

| Key | Use |
| --- | --- |
| `type` | One of the types below, with `text` as the default. |
| `message` | The prompt or notice to display. Required except on `continue`. |
| `default` | A replacement for an empty text or masked answer. For `multiselect`, use a list of original choice keys. Defaults on masked input stay hidden. |
| `items` | A choice map for `select` or `multiselect`, or nested rows for `continue`. In trusted PHP a `continue` row also accepts a callable. |
| `validate` | A rule map such as `['length' => [3, 40], 'isEmail' => []]` or a legacy callable in trusted PHP. |
| `validator` | A trusted PHP callable. Return `true` to accept or `false` to retry. Use either `validator` or `validate` on a row. |
| `error` | A string to print on a failed validation attempt, or a trusted PHP callable taking `($rule, $input, $row)` and returning a string. The rule is `null` for callback validation. |
| `confirm` | A message printed after successful validation. On a `confirm` row it prints only after `yes`. |

| `type` | Value returned in the workflow |
| --- | --- |
| `text` | The typed string or its default. |
| `password`, `mask`, `invisible` | The hidden answer or its default. |
| `list` | An array of trimmed comma-separated strings. |
| `select` | The original choice key. |
| `multiselect` | A list of selected keys in declaration order. A top-level `required` or `isRequired` rule requires at least one selection and accepts a key of `0`. |
| `toggle` | Integer `1` or `0`. |
| `confirm` | Integer `1` for yes. A no aborts the workflow. |
| `continue` | An array of nested answers. A trusted `items` callback can return `false` to skip its nested questions, recording `true` for the row. |
| `message` | Displays text without adding an answer. |

Text `0` and the integer choice key `0` count as answers. For workflows that handle passwords, read the masked field from the result only where it is needed and omit it from summaries.

### Nested rows and callbacks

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

## Stored workflow definitions

Use `runDefinition(array $steps)` to replay rows from JSON or another data store. It checks all rows, nested `items`, defaults, and rule arguments before writing a prompt or reading input. On invalid data it throws `InvalidArgumentException`. Each call starts with fresh rows and shares the configured command and header. The trusted queue set with `set()` and `add()` remains independent.

Store an object keyed by row name. Use scalar values, `null`, and arrays or objects that decode to PHP arrays. `items` on `continue` contains more named rows. `items` on selections is a non-empty map of keys to string labels. A text or masked `default` must be scalar or `null`. A multiselect `default` must be a list of existing choice keys with matching types. Use strings for `message`, `error`, and `confirm`. `validate` accepts only rule maps from the allowlist, and `message` rows only display text. PHP callables, arbitrary validation methods, DNS or file rules, and unknown fields are rejected. [Stored rule reference](#stored-rule-reference)

Save the definition as `setup.json`.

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
  "details": {
    "type": "continue",
    "items": {
      "date": {"message": "Start date", "validate": {"isDate": ["d/m/Y"]}, "error": "Use DD/MM/YYYY."},
      "confirm": {"type": "confirm", "message": "Save these settings?"}
    }
  }
}
```

Save this as `stored.php` beside `setup.json` and run `php stored.php`. Try `12345`, `05/03/2027`, then `yes`.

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
$prompt->getCommand()->success('Setup approved for ' . $answers['details']['date'] . '.');
```

To run that definition again, pass it to `runDefinition()` again with fresh answers available on the input stream. The definition contains workflow configuration. The returned values are available to application code for persistence.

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

## Formatted output

`Command::getAnsi()` styles strings, for example `style(['bold', 'blue'], $text)`. `Blocks` writes help text through a `Command`. A section can use a literal description or a callback. Return the builder from a section callback to display its options, list entries, or examples. `addOption()`, `addList()`, and `addExample()` return a new builder, so chain the calls or reassign the result. `addCode()` prints the source with PHP token styles when ANSI and the tokenizer are available.

`table($headers, $rows)` takes a non-empty list of column headings and a list of rows with one cell per heading. Cells are scalars or stringable objects with single-line, printable UTF-8 text. Empty rows print only the headings. ANSI text styles are preserved without taking up columns. Wide characters and combining marks are accounted for, and emoji widths can vary by terminal.

`progress($expectedRows, $maxLength, $sleep)` writes `$maxLength` cells and a newline when both dimensions are positive. Either dimension can be zero to write a blank line. Negative dimensions throw `InvalidArgumentException`. The optional delay is in milliseconds. A delay callback runs once per cell and receives `($i, $length)` using the original scale. For scale `min($expectedRows, $maxLength) / max($expectedRows, $maxLength)`, `$i` is the zero-based frame times the scale and `$length` is `($maxLength - 0.5)` times the scale. The callback can return a positive integer delay or `0` to continue immediately.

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
$command->progress(3, 12, static fn ($i, $length): int => 20);
```

### Custom navigation

Use `Navigation::navigate()` when you need to render a menu yourself. Its callback receives the zero-based highlighted index and the ordered list of labels. For cursor navigation, print exactly one terminal row per item. Keep labels short enough to avoid wrapping because the renderer moves up by a relative row count before redrawing. Numbered fallback calls the renderer before displaying the numbered choices and again if the chosen index changes. After acceptance, `getValue()` returns the original choice key and `getItem()` returns its label. Use `setAcceptKey()` to change the terminal acceptance key from Enter.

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
            $marker = $current === $index ? '>' : ' ';
            $command->line("$marker $label");
        }
    }
);
$command->success('Selected ' . $navigation->getItem());
```
