<?php

namespace MaplePHP\Prompts;

use ErrorException;
use InvalidArgumentException;
use MaplePHP\Prompts\Exceptions\InputExhaustedException;
use MaplePHP\Prompts\Exceptions\InputInterruptedException;
use MaplePHP\Prompts\Exceptions\PromptException;
use MaplePHP\Validate\Validator;

/** @api */
class Prompt
{
    private const TYPES = [
        'message', 'text', 'invisible', 'mask', 'password', 'list', 'select', 'search', 'multiselect', 'toggle', 'confirm',
        'continue',
    ];

    private Command $command;
    private array $data = [];
    private ?string $title = null;
    private ?string $description = null;
    private ?string $helperText = 'Exit the prompt with [CTRL + C]';
    private int $index = 0;
    private mixed $prevVal = null;
    private bool $disableHeaderInfo = false;

    public function __construct(?Command $command = null)
    {
        $this->command = $command ?? new Command();
    }

    /**
     * Get a command instance
     *
     * @return Command
     */
    public function getCommand(): Command
    {
        return $this->command;
    }

    /**
     * Set prompt title (headline)
     *
     * @param string $title
     * @return self
     */
    public function setTitle(string $title): self
    {
        $this->title = $title;
        return $this;
    }

    /**
     * Set prompt description
     *
     * @param string $description
     * @return self
     */
    public function setDescription(string $description): self
    {
        $this->description = $description;
        return $this;
    }

    /**
     * Disable all header information
     * @param bool $disable
     * @return $this
     */
    public function disableHeaderInfo(bool $disable): self
    {
        $this->disableHeaderInfo = $disable;
        return $this;
    }

    /**
     * Add a line to be prompted
     *
     * @param array $data Prompt data to validate against
     * @return self
     */
    public function set(array $data): self
    {
        $this->data = $data;
        return $this;
    }

    /**
     * Add a line to be prompted
     *
     * @param string $name Name the line
     * @param array $data Prompt data to validate against
     * @return self
     */
    public function add(string $name, array $data): self
    {
        $this->data[$name] = $data;
        return $this;
    }

    /**
     * Prompt line, directly prompt line without data
     *
     * @param array $row
     * @return mixed
     * @throws ErrorException
     * @throws PromptException
     */
    public function promptLine(array $row): mixed
    {
        return $this->askRow($row);
    }

    private function askRow(array $row, bool $stored = false): mixed
    {
        $default = $stored && array_key_exists('default', $row) ? $row['default'] : ($row['default'] ?? '');
        $validate = $row['validate'] ?? [];
        $validator = null;
        $message = (string)($row['message'] ?? "");
        $error = $row['error'] ?? false;
        $items = $row['items'] ?? [];
        $rowType = self::checkType($row['type'] ?? 'text');
        $confirm = $row['confirm'] ?? false;

        if (!$stored && array_key_exists('validator', $row)) {
            if (array_key_exists('validate', $row)) {
                throw new InvalidArgumentException('Use either validate or validator for a prompt row.');
            }
            $callback = $row['validator'];
            if (!is_callable($callback)) {
                throw new InvalidArgumentException('The validator must be callable.');
            }
            $validator = $callback;
        }
        if (!is_array($validate) && ($stored || !is_callable($validate))) {
            throw new InvalidArgumentException('The validate item must be a rule map or callable.');
        }

        if (is_string($default) && $default !== "" && !in_array($rowType, ["invisible", "mask", "password"], true)) {
            $message .= " ($default)";
        }

        if ($rowType !== "continue" && $this->isEmpty($row['message'] ?? "")) {
            throw new InvalidArgumentException("The message cannot be empty!", 1);
        }

        // A required multiselect needs at least one choice, even if its only key is zero.
        $required = [];
        if ($rowType === 'multiselect' && is_array($validate)) {
            $required = array_intersect_key($validate, ['required' => true, 'isRequired' => true]);
            $validate = array_diff_key($validate, $required);
        }

        while (true) {
            $choices = $items;
            if (!$stored && $rowType === 'continue' && is_callable($items)) {
                $choices = $items($this->prevVal, $this->index);
                if ($choices === false) {
                    return true;
                }
            }

            $input = $this->readRow($rowType, $message, $choices, $row['default'] ?? [], $stored);
            if ($input === false && ($rowType === 'continue' || $rowType === 'confirm')) {
                return false;
            }
            // Search always returns a choice key, which can itself be an empty string.
            if ($rowType !== 'search' && $this->isEmpty($input)) {
                $input = $default;
            }

            $errorType = $input === [] ? array_key_first($required) : null;
            $valid = match (true) {
                $errorType !== null => false,
                $stored && is_array($validate) => PromptDefinition::validateInput($validate, $input, $errorType),
                $validator !== null => $this->validateWithCallback($validator, $input, false, 'validator'),
                default => $this->validateItems($validate, $input, $errorType),
            };
            if ($valid) {
                break;
            }
            $this->reportError($error, $errorType, $input, $row, $stored);
            if ($rowType === 'message') {
                throw new InvalidArgumentException('A message prompt has no input to retry.');
            }
        }

        if (is_string($confirm)) {
            $this->command->message($this->command->getAnsi()->style(["green", "bold"], $confirm));
            $this->command->message("...");
        }

        $this->prevVal = $input;
        return $input;
    }

    private function readRow(string $type, string $message, mixed $items, mixed $defaults, bool $stored): mixed
    {
        if (in_array($type, ['select', 'search', 'multiselect', 'continue'], true) && !is_array($items)) {
            throw new InvalidArgumentException("The items for a $type prompt must be an array.");
        }
        if ($type === 'multiselect' && !is_array($defaults)) {
            throw new InvalidArgumentException('The default for a multiselect prompt must be an array of choice keys.');
        }
        return match ($type) {
            'message' => $this->command->message($message),
            'text' => $this->command->message($message, true),
            'invisible', 'mask', 'password' => $this->command->mask($message),
            'list' => $this->command->list($message),
            'select' => $this->command->select($message, $items),
            'search' => $this->command->selectWithSearch($message, $items),
            'multiselect' => $this->command->multiSelect($message, $items, $defaults),
            'toggle' => $this->command->toggle($message),
            'continue' => $this->runNested($items, $stored),
            'confirm' => $this->command->confirm($message) ? 1 : $this->abort(),
        };
    }

    private function runNested(array $items, bool $stored): array|false
    {
        $nested = new self($this->command);
        $nested->disableHeaderInfo(true);
        $nested->data = $items;
        return $nested->run($stored);
    }

    private function abort(): false
    {
        $this->command->message($this->command->getAnsi()->style(['red', 'bold'], 'Aborted...'));
        return false;
    }

    private function reportError(mixed $error, ?string $type, mixed $input, array $row, bool $stored): void
    {
        if (is_string($error) && $error !== '') {
            $this->command->message($this->command->getAnsi()->red($error));
        } elseif (!$stored && is_callable($error)) {
            $message = $error($type, $input, $row);
            if (!is_string($message)) {
                throw new InvalidArgumentException('The error callable has to return a string!', 1);
            }
            $this->command->message($this->command->getAnsi()->red($message));
        }
    }

    /**
     * Prompt output and get the result as an array or false if aborted
     *
     * @return array|false
     * @throws ErrorException
     * @throws PromptException
     */
    public function prompt(): array|false
    {
        return $this->runUntilAbort();
    }

    /**
     * Run a data-only definition with a fresh queue and prompt context.
     *
     * @throws InvalidArgumentException If any row or rule is invalid.
     */
    public function runDefinition(array $steps): array|false
    {
        $steps = PromptDefinition::check($steps, self::TYPES);

        $runner = new self($this->command);
        $runner->data = $steps;
        $runner->title = $this->title;
        $runner->description = $this->description;
        $runner->helperText = $this->helperText;
        $runner->disableHeaderInfo = $this->disableHeaderInfo;
        return $runner->runUntilAbort(stored: true);
    }

    private function runUntilAbort(bool $stored = false): array|false
    {
        try {
            return $this->run($stored);
        } catch (InputExhaustedException | InputInterruptedException) {
            return false;
        }
    }

    private function run(bool $stored): array|false
    {
        $result = [];
        $this->index = 0;
        if (!$this->disableHeaderInfo) {
            $this->getHeaderInfo();
        }
        foreach ($this->data as $name => $row) {
            if (!is_array($row)) {
                throw new PromptException("The data array has to return an array!", 1);
            }
            $type = $row['type'] ?? 'text';
            $input = $stored ? $this->askRow($row, stored: true) : $this->promptLine($row);
            if ($input === false && (!$stored || $type === 'confirm' || $type === 'continue')) {
                return false;
            }
            if ($type !== 'message') {
                $result[$name] = $input;
            }
            unset($this->data[$name]);
            $this->index++;
        }
        return $result;
    }

    private static function checkType(mixed $type): string
    {
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            $name = is_string($type) ? "\"$type\"" : get_debug_type($type);
            throw new InvalidArgumentException("Unknown prompt type $name.");
        }
        return $type;
    }

    /**
     * Prompt header information
     *
     * @return void
     */
    protected function getHeaderInfo(): void
    {
        if ($this->helperText !== null) {
            $this->command->message("\n" . $this->command->getAnsi()->italic($this->helperText . "\n"));
        }

        if (is_string($this->title)) {
            $this->command->message($this->command->getAnsi()->bold($this->title));
        }

        if (is_string($this->description)) {
            $this->command->message($this->description);
        }

        if (is_string($this->title) || is_string($this->description)) {
            $this->command->message("");
        }
    }

    /**
     * Check if the input is empty
     *
     * @param mixed $input
     * @return bool
     */
    protected function isEmpty(mixed $input): bool
    {
        return ($input === false || $input === "");
    }

    /**
     * Validate a set of items
     *
     * @param array|callable $validate
     * @param mixed $input
     * @param string|null $error
     * @return bool
     * @throws ErrorException
     */
    protected function validateItems(array|callable $validate, mixed $input, ?string &$error = ""): bool
    {
        $error = null;
        if (is_callable($validate)) {
            return $this->validateWithCallback($validate, $input, true, 'validate');
        }

        $input = (!is_array($input)) ? [$input] : $input;
        foreach ($input as $value) {
            foreach ($validate as $method => $args) {
                $method = (string)$method;
                $args = is_array($args) ? $args : [];
                if (!$this->validate((string)$value, $method, $args)) {
                    $error = $method;
                    return false;
                }
            }
        }
        return true;
    }

    private function validateWithCallback(callable $validator, mixed $input, bool $retryValue, string $field): bool
    {
        foreach (is_array($input) ? $input : [$input] as $value) {
            $result = $validator($value);
            if (!is_bool($result)) {
                throw new InvalidArgumentException("The $field callable must return a boolean.");
            }
            if ($result === $retryValue) {
                return false;
            }
        }
        return true;
    }

    /**
     * Validate input
     * @param string $value
     * @param string $method
     * @param array $args
     * @return bool
     * @throws ErrorException
     */
    final protected function validate(string $value, string $method, array $args = []): bool
    {
        $inp = new Validator($value);
        // Use the canonical methods where earlier Validate aliases ignore arguments or recurse.
        if ($method === 'dateTime' || $method === 'isDateWithTime') {
            $args = [$args['format'] ?? $args[0] ?? 'Y-m-d H:i:s'];
        }
        $method = match ($method) {
            'date', 'dateTime', 'isDateWithTime' => 'isDate',
            'validVersion' => 'isValidVersion',
            default => $method,
        };
        if (!method_exists($inp, $method)) {
            throw new InvalidArgumentException("The validation method \"$method\" does not exist", 1);
        }
        return (bool)call_user_func_array([$inp, $method], $args);
    }
}
