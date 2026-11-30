<?php

declare(strict_types=1);

namespace MaplePHP\Prompts;

use Closure;
use InvalidArgumentException;

/** @internal */
final class InputValidator
{
    /** @return Closure(string): bool */
    public static function prepare(array|callable $validator): Closure
    {
        if (is_callable($validator)) {
            return static function (string $input) use ($validator): bool {
                // Pass a local copy so a by-reference validator cannot rewrite the answer.
                $accepted = $validator($input);
                if (!is_bool($accepted)) {
                    throw new InvalidArgumentException('The validator callable must return a boolean.');
                }
                return $accepted;
            };
        }

        $rules = PromptDefinition::checkRules($validator, 'validator', 0);
        return static fn (string $input): bool => PromptDefinition::validateInput($rules, $input);
    }
}
