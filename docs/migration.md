# Migrating from Prompts 1.x

The existing `Command` entry points remain available. Replace legacy names when updating a script, and check any code that uses their return values.

| Legacy call | Current call | Return behavior |
| --- | --- | --- |
| `Command::message($message, true)` | `Command::ask($message)` | Both return a string. `readline()` remains available and backs `ask()`. |
| `Command::message($message)` or `message($message, false)` | `Command::line($message)` | Legacy returns `false`. `line()` returns `void`. |
| `Command::approve($message, $break)` | `Command::success($message, $break)` | Legacy returns `false`. `success()` returns `void`. |
| `Command::statusMsg($message, $break)` | `Command::status($message, $break)` | Legacy returns `false`. `status()` returns `void`. |
| `Navigation::navigation($message, $items, $call)` | `Navigation::navigate($message, $items, $call)` | Both return `void`. Read the selection with `getValue()` or `getItem()`. |
| `Blocks::addExamples($example, $description)` | `Blocks::addExample($example, $description)` | Both return a new `Blocks` builder. Keep the returned builder or chain the call. |
| `Ansi::moveCursorTo($line)` | `Ansi::cursorUp($lines)` | Both return a relative upward cursor sequence as a string. Check `Command::hasCursorOutput()` before writing it. |

`Command::error()` still returns `false`. Use `warning()` for yellow output.

## Validators and row definitions

Keep callable `validate` entries in trusted PHP if they already return `true` to reject an answer. When moving to `validator`, invert that condition to make `true` accept the value. For example, a legacy `validate` callback returning `strlen($value) < 3` becomes a `validator` callback returning `strlen($value) >= 3`. Use one validation field per row. Validation rule maps continue to use `validate`, including `oneOf` and `allOf` with one nested map argument each. An unknown prompt type now throws `InvalidArgumentException`.

Use `isDate` with an explicit format and `isValidVersion` when calling Validate 2.0.0–2.0.2 directly or from a trusted composite rule. Prompts handles the legacy `date`, `dateTime`, `isDateWithTime`, and `validVersion` forms when used as top-level rules and in stored maps. For example, use `['isDate' => ['Y-m-d H:i']]` for a date and time without seconds, or `['isValidVersion' => [true]]` for strict version validation.

Use `set()` and `prompt()` for trusted PHP workflows that depend on custom validators, callable errors, or callable nested `items`. Use `runDefinition()` for replayable data from storage, with static nested `continue` rows and the supported rule maps. Convert callback-based rules to allowlisted rules where possible and keep application-specific checks in trusted code. The [package guide](guide.md#stored-workflow-definitions) includes a JSON example and the complete argument reference.

## Streams and workflow outcomes

`new Command($stream, $input)` uses `$stream` for output and `$input` for input. `withStream()` changes output on the returned command. Pass that command to `Prompt` to use those endpoints for nested prompts as well.

Check for `false` before using a workflow result. A declined confirmation, handled interrupt, or EOF returns `false` from `prompt()` or `runDefinition()`. A direct read raises the corresponding input exception. An empty line can still select a default. `prompt()` retains unfinished rows for a later call and returns only that call's answers. Reload the rows with `set()` to repeat the sequence. `runDefinition()` begins at the first row each time.

Selections can now use numbered input when cursor navigation is unavailable. In automated input, supply one-based positions using digits only and keep reading original choice keys from the result. A value such as `1x` retries the question. For a custom `Navigation` renderer, print one terminal row per item so relative cursor movement redraws the right lines. A recognized live terminal that cannot disable echo raises `PromptException` for masked input.

## Direct validation, search, and progress

- Use `askValidated()` when a direct question should retry on validation failure. Its trusted callback returns `true` to accept, matching the trusted workflow `validator` field. [Validation recipe](guide.md#validate-a-direct-answer)
- Use `selectWithSearch()` or the `search` row type when users need to filter choices. Update piped answers to supply the filter line first, then the numbered choice. The result is still the original key. [Search recipe](guide.md#search-a-list-of-choices)
- Use `progressBar($total)` when work determines the count. Call `advance()` after a completed operation and `finish()` if work stops early. For redirected output, expect a single `done/total` line. The existing `progress()` method still runs its fixed-length animation. [Progress recipe](guide.md#track-work-as-it-completes)

## Section callbacks

`Blocks::addSection()` prints string descriptions literally, including strings that name functions or static methods. If a function name came from trusted PHP, wrap it with `Closure::fromCallable()` to invoke it as a section callback. Save and run this example from a project with the package installed.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Themes\Blocks;

function reportHelp(Blocks $section): Blocks
{
    return $section->addExample('report --format=json', 'Write a JSON report');
}

$blocks = new Blocks(new Command());
$blocks->addSection('Examples', Closure::fromCallable('reportHelp'));
```
