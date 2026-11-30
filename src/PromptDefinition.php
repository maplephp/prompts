<?php

declare(strict_types=1);

namespace MaplePHP\Prompts;

use Exception;
use InvalidArgumentException;
use MaplePHP\Validate\Validator;

/** @internal */
final class PromptDefinition
{
    // Use validation predicates available since Validate 2.0.0. Do not allow dynamic dispatch rules.
    private const RULES = [
        'isRequired', 'length', 'isEmail', 'isNumber', 'min', 'max', 'isUrl', 'isPhone', 'isDate', 'isDateWithTime',
        'isBool', 'isBoolVal', 'isTrue', 'isFalse', 'isTruthy', 'isFalsy', 'isFloat', 'isInt', 'isPositive',
        'isNegative', 'isValidVersion', 'versionCompare', 'isZip', 'isHexColor', 'isAge', 'isDomain', 'isEqualTo',
        'isNotEqualTo', 'isString', 'isLengthEqualTo', 'isLossyPassword', 'isStrictPassword', 'isMatchingPattern',
        'isAlpha', 'isLowerAlpha', 'isUpperAlpha', 'isArray', 'isObject', 'oneOf', 'allOf',
    ];

    private const ALIASES = [
        'required' => 'isRequired',
        'email' => 'isEmail',
        'number' => 'isNumber',
        'url' => 'isUrl',
        'phone' => 'isPhone',
        'date' => 'isDate',
        'dateTime' => 'isDateWithTime',
        'bool' => 'isBool',
        'boolVal' => 'isBoolVal',
        'float' => 'isFloat',
        'int' => 'isInt',
        'positive' => 'isPositive',
        'negative' => 'isNegative',
        'validVersion' => 'isValidVersion',
        'zip' => 'isZip',
        'hex' => 'isHexColor',
        'age' => 'isAge',
        'domain' => 'isDomain',
        'equal' => 'isEqualTo',
        'notEqual' => 'isNotEqualTo',
        'string' => 'isString',
        'equalLength' => 'isLengthEqualTo',
        'lossyPassword' => 'isLossyPassword',
        'strictPassword' => 'isStrictPassword',
        'pregMatch' => 'isMatchingPattern',
        'atoZ' => 'isAlpha',
        'lowerAtoZ' => 'isLowerAlpha',
        'upperAtoZ' => 'isUpperAlpha',
    ];

    /**
     * Check the full definition and copy its values before issuing any prompts.
     *
     * @param list<string> $types
     */
    public static function check(array $steps, array $types, string $path = 'steps', int $depth = 0): array
    {
        self::checkDepth($depth, $path);
        $checked = [];
        foreach ($steps as $name => $row) {
            $location = "{$path}[$name]";
            if (!is_array($row)) {
                throw new InvalidArgumentException("The prompt row at $location must be an array.");
            }
            $type = array_key_exists('type', $row) ? $row['type'] : 'text';
            if (!in_array($type, $types, true)) {
                $label = is_string($type) ? "\"$type\"" : get_debug_type($type);
                throw new InvalidArgumentException("Unknown prompt type $label at $location.");
            }
            if ($type !== 'continue' && (!isset($row['message']) || $row['message'] === '')) {
                throw new InvalidArgumentException("The message at $location cannot be empty.");
            }
            if ($type === 'message' && ($row['validate'] ?? []) !== []) {
                throw new InvalidArgumentException("A message at $location cannot validate input.");
            }

            $data = [];
            foreach ($row as $key => $value) {
                $data[$key] = match ($key) {
                    'type' => $type,
                    'message', 'error', 'confirm' => is_string($value) ? $value :
                        throw new InvalidArgumentException("The $key at $location must be a string."),
                    'default' => self::checkDefault($type, $row, $value, $location),
                    'items' => self::checkItems($type, $types, $value, "$location.items", $depth),
                    'validate' => self::checkRules($value, "$location.validate", $depth + 1),
                    default => throw new InvalidArgumentException("Unknown definition field \"$key\" at $location."),
                };
            }
            if (in_array($type, ['select', 'search', 'multiselect', 'continue'], true) && !array_key_exists('items', $data)) {
                throw new InvalidArgumentException("The $type prompt at $location requires items.");
            }
            $checked[$name] = $data;
        }
        return $checked;
    }

    private static function checkDefault(string $type, array $row, mixed $value, string $path): mixed
    {
        if ($type !== 'multiselect') {
            if (!in_array($type, ['text', 'invisible', 'mask', 'password'], true)) {
                throw new InvalidArgumentException("A $type prompt at $path does not use a default.");
            }
            if (is_scalar($value) || $value === null) {
                return $value;
            }
            throw new InvalidArgumentException("The default at $path must be a scalar or null.");
        }

        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException("The multiselect default at $path must be a list of choice keys.");
        }
        $items = $row['items'] ?? null;
        $keys = is_array($items) ? array_keys($items) : [];
        $defaults = [];
        foreach ($value as $key) {
            if (!in_array($key, $keys, true)) {
                throw new InvalidArgumentException("Each multiselect default at $path must be an available choice key.");
            }
            $defaults[] = $key;
        }
        return $defaults;
    }

    /** @param list<string> $types */
    private static function checkItems(string $type, array $types, mixed $items, string $path, int $depth): array
    {
        if (!is_array($items)) {
            throw new InvalidArgumentException("The items at $path must be an array.");
        }
        if ($type === 'continue') {
            return self::check($items, $types, $path, $depth + 1);
        }
        if ($type === 'search') {
            return SearchSelection::checkItems($items, $path);
        }
        if (!in_array($type, ['select', 'multiselect'], true) || $items === []) {
            throw new InvalidArgumentException("The items at $path require a selection prompt and at least one choice.");
        }

        $choices = [];
        foreach ($items as $key => $label) {
            if (!is_string($label)) {
                throw new InvalidArgumentException("Each choice label at $path must be a string.");
            }
            $choices[$key] = $label;
        }
        return $choices;
    }

    /** @return array<string, list<mixed>> */
    public static function checkRules(mixed $rules, string $path, int $depth): array
    {
        self::checkDepth($depth, $path);
        if (!is_array($rules)) {
            throw new InvalidArgumentException("The validation at $path must be a rule map.");
        }
        $checked = [];
        foreach ($rules as $name => $args) {
            if (!is_string($name)) {
                throw new InvalidArgumentException("The validation at $path must be a map of named rules.");
            }
            $method = self::methodFor($name, $path);
            if (!is_array($args) || !array_is_list($args) || !self::acceptsArguments($method, $args)) {
                throw new InvalidArgumentException("Invalid arguments for validation rule \"$name\" at $path.");
            }
            if ($method === 'oneOf' || $method === 'allOf') {
                $checked[$name] = [self::checkRules($args[0], "$path.$name", $depth + 1)];
            } else {
                // Copy scalar arguments so references in PHP arrays cannot change a checked definition.
                $checked[$name] = array_map(static fn (mixed $value): mixed => $value, $args);
            }
        }
        return $checked;
    }

    private static function methodFor(string $name, string $path): string
    {
        $method = self::ALIASES[$name] ?? $name;
        if (!in_array($method, self::RULES, true)) {
            throw new InvalidArgumentException("Unknown validation rule \"$name\" at $path.");
        }
        return $method;
    }

    /** @param list<mixed> $args */
    private static function acceptsArguments(string $method, array $args): bool
    {
        $count = count($args);
        $first = $args[0] ?? null;
        $second = $args[1] ?? null;

        return match ($method) {
            'oneOf', 'allOf' => $count === 1 && is_array($first),
            'length', 'isZip' => $count <= 2 && is_int($first) && $first >= 0 &&
                ($second === null || (is_int($second) && $second >= $first)),
            'min', 'max' => $count === 1 && (is_int($first) || (is_float($first) && is_finite($first))),
            'isAge', 'isLengthEqualTo' => $count === 1 && is_int($first) && $first >= 0,
            'isStrictPassword', 'isLossyPassword' => $count === 0 ||
                ($count === 1 && is_int($first) && $first >= 0 && $first <= 65535),
            'isDate', 'isDateWithTime' => $count === 0 ||
                ($count === 1 && is_string($first) && $first !== '' && !str_contains($first, "\0")),
            'isValidVersion', 'isDomain' => $count === 0 || ($count === 1 && is_bool($first)),
            'versionCompare' => $count <= 2 && is_string($first) && $first !== '' &&
                ($count === 1 || in_array($second, Validator::WHITELIST_OPERATORS, true)),
            'isEqualTo', 'isNotEqualTo' => $count === 1 && (is_scalar($first) || $first === null),
            'isMatchingPattern' => $count === 1 && is_string($first) && @preg_match("/^[$first]+$/", '') !== false,
            default => $count === 0,
        };
    }

    private static function checkDepth(int $depth, string $path): void
    {
        // Bound recursion for manually assembled arrays, which can contain cycles.
        if ($depth >= 512) {
            throw new InvalidArgumentException("The prompt definition is nested too deeply at $path.");
        }
    }

    public static function validateInput(array $rules, mixed $input, ?string &$error = null): bool
    {
        /** @var array<string, list<mixed>> $rules Checked rule names and arguments from checkRules(). */
        foreach (is_array($input) ? $input : [$input] as $value) {
            foreach ($rules as $name => $args) {
                if (!self::matches($value, $name, $args)) {
                    $error = $name;
                    return false;
                }
            }
        }
        return true;
    }

    /** @param list<mixed> $args */
    private static function matches(mixed $value, string $name, array $args): bool
    {
        $method = self::methodFor($name, 'validate');
        if ($method === 'oneOf' || $method === 'allOf') {
            // Dispatch composite rules here so their subrules use the same allowlist.
            $all = $method === 'allOf';
            /** @var array<string, list<mixed>> $subrules Checked recursively by checkRules(). */
            $subrules = $args[0];
            foreach ($subrules as $subrule => $subargs) {
                if (self::matches($value, $subrule, $subargs) !== $all) {
                    return !$all;
                }
            }
            return $all;
        }
        $validator = new Validator($value);
        if ($method === 'isDateWithTime') {
            // Earlier Validate releases route this predicate through an alias that ignores the format.
            $args = [$args[0] ?? 'Y-m-d H:i:s'];
            $method = 'isDate';
        }
        if (in_array($method, ['isDate', 'isAge'], true) &&
            (!is_scalar($value) || str_contains((string)$value, "\0"))) {
            return false;
        }
        if (!is_scalar($value) && in_array($method, [
            'isMatchingPattern', 'isAlpha', 'isLowerAlpha', 'isUpperAlpha', 'isHexColor', 'isLossyPassword',
            'isStrictPassword', 'isBoolVal', 'isValidVersion', 'versionCompare', 'isDomain',
        ], true)) {
            return false;
        }
        if ($method === 'isAge') {
            // Validate parses the supplied date with DateTime, which throws on invalid input.
            try {
                return $validator->$method(...$args) === true;
            } catch (Exception) {
                return false;
            }
        }
        return $validator->$method(...$args) === true;
    }
}
