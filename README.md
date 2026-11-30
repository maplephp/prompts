# MaplePHP Prompts

Build PHP command-line tools with questions, menus, hidden input, validation, and formatted output. Use `Command` to control the interaction step by step or `Prompt` to run a workflow such as an installer. Both use the same terminal and piped-input support.

## Installation

Prompts requires PHP 8.2 or later. Install it in your application with Composer.

```sh
composer require maplephp/prompts
```

The quickstarts use the API in this checkout. To try it before it is available in a release, run `composer install` in the package root and use the included demos.

## Quickstart with Command

Use direct method calls when application code decides what to ask and what to print. Save this as `command.php` next to your application's `vendor` directory and run `php command.php`.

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

Enter a report name, then choose the format. The repository demo adds multi-select, confirmation, a table, and progress output. Run it from the package root with `php examples/command.php`. [Command demo](examples/command.php)

## Quickstart with Prompt

Define the steps and validation rules for a workflow such as an installer. Save this as `installer.php` next to your application's `vendor` directory and run `php installer.php`.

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

Enter at least three characters for the project name and answer `yes` to confirm. The repository demo adds a nested workflow, list validation, and hidden input. Run it from the package root with `php examples/example.php`. [Prompt demo](examples/example.php)

## Documentation

- [Package guide](docs/guide.md) covers direct input, workflow options, stored definitions, and formatted output.
- [Migrating from Prompts 1.x](docs/migration.md) lists method replacements and behavior to check when upgrading.
