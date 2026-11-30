<?php

declare(strict_types=1);

use MaplePHP\Http\Stream;
use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Exceptions\InputExhaustedException;
use MaplePHP\Prompts\Prompt;
use MaplePHP\Unitary\TestCase;

/** @return array{Prompt, Stream, Stream} */
function promptDefinitionSession(string $answers): array
{
    $input = new Stream('php://memory');
    $input->write($answers);
    $input->rewind();
    $output = new Stream('php://memory');
    $command = new Command(stream: $output, input: $input);
    $command->getAnsi()->disableAnsi(true);
    return [new Prompt($command), $input, $output];
}

group('Decoded definitions replay with a fresh queue and literal text', static function (TestCase $case) {
    $steps = json_decode(<<<'JSON'
        {
            "notice": {"type":"message","message":"strlen"},
            "zero": {"message":"Zero","validate":{"oneOf":[{"length":[2,4],"allOf":[{"int":[],"isFalsy":[]}]}]},"error":"strlen","confirm":"trim"},
            "choice": {"type":"select","message":"Pick","items":{"-1":"strlen","0":"trim"}},
            "nested": {"type":"continue","items":{
                "more": {"type":"message","message":"Inside"},
                "toggle": {"type":"toggle","message":"Toggle"},
                "approval": {"type":"confirm","message":"Continue?"}
            }},
            "password": {"type":"password","message":"Password","default":"secret default"},
            "flag": {"message":"Flag","default":false,"validate":{"isFalse":[]}},
            "null": {"message":"Null","default":null}
        }
        JSON, true, flags: JSON_THROW_ON_ERROR);
    [$prompt, , $output] = promptDefinitionSession(str_repeat("x\n0\n1\nno\nyes\n\n\n\n", 2));
    $prompt->setTitle('Title')->setDescription('Description');
    $expected = ['zero' => '0', 'choice' => -1, 'nested' => ['toggle' => 0, 'approval' => 1],
        'password' => 'secret default', 'flag' => false, 'null' => null];

    $case->expect($prompt->runDefinition($steps) === $expected)->isTrue()->validate();
    $case->expect($prompt->runDefinition($steps) === $expected)->isTrue()->validate();
    $rendered = (string)$output;
    $case->expect(substr_count($rendered, "Title\nDescription\n\n") === 2)->isTrue()->validate();
    $case->expect(str_contains($rendered, "Zero: strlen\nZero: trim\n...\n"))->isTrue()->validate();
    $case->expect(str_contains($rendered, 'secret default'))->isFalse()->validate();
});

group('Stored rows and nested rule maps are checked before input or output', static function (TestCase $case) {
    $callback = static fn () => throw new LogicException('Stored callbacks must never run');
    $object = new class () {
        public function invoke(): never
        {
            throw new LogicException('Stored callbacks must never run');
        }
    };

    $invalid = [
        $object,
        ['type' => 'unknown', 'message' => 'Unknown'],
        ['message' => ''],
        ['message' => 'Invalid', 'validator' => $callback],
        ['message' => 'Invalid', 'validate' => 'strlen'],
        ['message' => 'Invalid', 'validate' => [$object, 'invoke']],
        ['message' => 'Invalid', 'confirm' => $callback],
        ['message' => 'Invalid', 'error' => [$object, 'invoke']],
        ['message' => 'Invalid', 'default' => [get_class($object), 'invoke']],
        ['message' => 'Invalid', 'validate' => ['getValue' => []]],
        ['message' => 'Invalid', 'validate' => ['eq' => ['key']]],
        ['message' => 'Invalid', 'validate' => ['min' => ['one']]],
        ['message' => 'Invalid', 'validate' => ['length' => ['min' => 1]]],
        ['message' => 'Invalid', 'validate' => ['pregMatch' => ['/']]],
        ['message' => 'Invalid', 'validate' => ['equal' => [[$object, 'invoke']]]],
        ['message' => 'Invalid', 'validate' => ['oneOf' => [['length' => [1], 'allOf' => [['init' => []]]]]]],
        ['message' => 'Invalid', 'validate' => ['oneOf' => [['required' => [], 'validateInData' => []]]]],
        ['message' => 'Invalid', 'validate' => ['allOf' => [[get_class($object), 'invoke']]]],
        ['message' => 'Invalid', 'type' => 'message', 'validate' => ['required' => []]],
        ['message' => 'Invalid', 'type' => 'select', 'items' => []],
        ['message' => 'Invalid', 'type' => 'select', 'items' => ['one'], 'default' => 0],
        ['message' => 'Invalid', 'type' => 'multiselect', 'items' => ['one'], 'default' => ['0']],
        ['type' => 'continue', 'items' => [$object, 'invoke']],
    ];
    foreach ($invalid as $index => $row) {
        [$prompt, $input, $output] = promptDefinitionSession("unused\n");
        $steps = ['first' => ['message' => 'First'], 'nested' => ['type' => 'continue', 'items' => ['bad' => $row]]];
        $case->expect(fn () => $prompt->runDefinition($steps))->isThrowable(InvalidArgumentException::class)
            ->validate("invalid definition $index");
        $case->expect((string)$output === '' && $input->tell() === 0)->isTrue()->validate("no I/O for $index");
    }
});

group('Stored rules use canonical Validate predicates and isolate the original answer', static function (TestCase $case) {
    [$prompt, , $output] = promptDefinitionSession(
        "1.2\n1.2.0\nbad\0date\n30/11/2026\n2026-11-30 17:30\n12-34\nnot-a-date\n1990-01-01\n"
    );
    $prompt->disableHeaderInfo(true);
    $case->expect($prompt->runDefinition([
        'version' => ['message' => 'Version', 'validate' => ['validVersion' => [true]], 'error' => 'Try again'],
        'date' => ['message' => 'Date', 'validate' => ['date' => ['d/m/Y']]],
        'time' => ['message' => 'Time', 'validate' => ['dateTime' => ['Y-m-d H:i']]],
        'zip' => ['message' => 'ZIP', 'validate' => ['allOf' => [['zip' => [4], 'length' => [5, 5]]]]],
        'age' => ['message' => 'Birthday', 'validate' => ['age' => [18]]],
    ]) === ['version' => '1.2.0', 'date' => '30/11/2026', 'time' => '2026-11-30 17:30', 'zip' => '12-34',
        'age' => '1990-01-01'])->isTrue()->validate();
    $case->expect(str_contains((string)$output, "Version: Try again\nVersion: "))->isTrue()->validate();
});

group('Trusted validator callbacks preserve per-item values and retry ordering', static function (TestCase $case) {
    [$prompt, , $output] = promptDefinitionSession("first, bad, skipped\nfirst, valid\n0\n\n");
    $prompt->disableHeaderInfo(true);
    $seen = [];
    $row = [
        'type' => 'list',
        'message' => 'Values',
        'validator' => static function (string $value) use (&$seen): bool {
            $seen[] = $value;
            return $value !== 'bad';
        },
        'error' => static function (?string $type, mixed $input, array $row) use (&$seen): string {
            $seen[] = [$type, $input, $row['message']];
            return 'Try again';
        },
        'confirm' => 'Accepted',
    ];
    $case->expect($prompt->promptLine($row) === ['first', 'valid'])->isTrue()->validate();
    $case->expect($seen === ['first', 'bad', [null, ['first', 'bad', 'skipped'], 'Values'], 'first', 'valid'])
        ->isTrue()->validate();
    $case->expect((string)$output)->isEqualTo("Values (comma separate): Try again\nValues (comma separate): Accepted\n...\n")
        ->validate();
    $case->expect(fn () => $prompt->promptLine(['message' => 'Both', 'validate' => [], 'validator' => 'is_string']))
        ->isThrowable(InvalidArgumentException::class)->validate();
    $case->expect(str_contains((string)$output, 'Both: '))->isFalse()->validate();
    $case->expect($prompt->promptLine(['message' => 'Callable name', 'validator' => 'is_string']) === '0')
        ->isTrue()->validate();
    $case->expect(fn () => $prompt->promptLine(['message' => 'Bad return', 'validator' => 'strlen']))
        ->isThrowable(InvalidArgumentException::class)->validate();
});

group('Stored and trusted multiselect distinguish empty, zero and original defaults', static function (TestCase $case) {
    [$prompt, , $output] = promptDefinitionSession("\nnone\nnone\n1\n\n");
    $prompt->disableHeaderInfo(true);
    $row = ['type' => 'multiselect', 'message' => 'Pick', 'items' => [0 => 'Zero', 'last' => 'Last'],
        'default' => ['last', 0]];
    $case->expect($prompt->set(['choices' => $row])->prompt() === ['choices' => [0, 'last']])->isTrue()->validate();
    $case->expect($prompt->runDefinition(['choices' => $row]) === ['choices' => []])->isTrue()->validate();
    $row['validate'] = ['required' => []];
    $row['error'] = 'Choose at least one';
    $case->expect($prompt->runDefinition(['choices' => $row]) === ['choices' => [0]])->isTrue()->validate();
    $case->expect(substr_count((string)$output, "Choose at least one\n") === 1)->isTrue()->validate();
    $row['validate'] = ['isRequired' => []];
    $case->expect($prompt->promptLine($row) === [0, 'last'])->isTrue()->validate();
    $case->expect($prompt->runDefinition(['choices' => $row]))->isFalse()->validate('end of input cancels');
});

group('Nested retries consume input without changing the trusted context during replay', static function (TestCase $case) {
    $answers = "seed\nx\nlong\nno\n" . str_repeat("x\n", 10000) . "long\nyes\nqueued\n";
    [$prompt, , $output] = promptDefinitionSession($answers);
    $prompt->disableHeaderInfo(true);
    $seen = null;
    $prompt->set([
        'skip' => ['type' => 'continue', 'items' => static function (mixed $previous, int $index) use (&$seen): bool {
            $seen = [$previous, $index];
            return false;
        }],
        'queued' => ['message' => 'Queued'],
    ]);
    $case->expect($prompt->promptLine(['message' => 'Seed']) === 'seed')->isTrue()->validate();
    $steps = ['nested' => ['type' => 'continue', 'items' => [
        'answer' => ['message' => 'Answer', 'validate' => ['length' => [2]]],
        'confirm' => ['type' => 'confirm', 'message' => 'Confirm'],
    ]]];
    $case->expect($prompt->runDefinition($steps))->isFalse()->validate();
    $case->expect($prompt->runDefinition($steps) === ['nested' => ['answer' => 'long', 'confirm' => 1]])
        ->isTrue()->validate();
    $case->expect($prompt->prompt() === ['skip' => true, 'queued' => 'queued'])->isTrue()->validate();
    $case->expect($seen === ['seed', 0])->isTrue()->validate();
    $case->expect(substr_count((string)$output, 'Answer: ') === 10003)->isTrue()->validate();
});

group('Stored definitions snapshot references and leave the trusted queue intact after exceptions', static function (TestCase $case) {
    $input = new Stream('php://memory');
    $input->write("first\nqueued\n");
    $input->rewind();
    $output = new Stream('php://memory');
    $command = new class (stream: $output, input: $input) extends Command {
        public string $expected = 'first';

        public function readline(string $message): string
        {
            if ($message === 'Throw') {
                throw new LogicException('Read failed');
            }
            $this->expected = 'changed during the run';
            return parent::readline($message);
        }
    };
    $prompt = (new Prompt($command))->disableHeaderInfo(true)->set(['queued' => ['message' => 'Queued']]);
    $steps = [
        'first' => ['message' => 'First', 'validate' => ['equal' => [&$command->expected]]],
        'second' => ['type' => 'continue', 'items' => [['message' => 'Throw']]],
    ];
    $case->expect(fn () => $prompt->runDefinition($steps))->isThrowable(LogicException::class)->validate();
    $case->expect((string)$output === 'First: ')->isTrue()->validate();
    $case->expect($prompt->prompt() === ['queued' => 'queued'])->isTrue()->validate();
});

group('Direct validation accepts checked composite rules and returns the original answer', static function (TestCase $case) {
    [$prompt, , $output] = promptDefinitionSession("invalid\n0\n30/11/2026 17:30\n\n");
    $command = $prompt->getCommand();
    $rules = ['oneOf' => [['dateTime' => ['d/m/Y H:i'], 'allOf' => [['int' => [], 'isFalsy' => []]]]]];

    $case->expect($command->askValidated(message: 'Value', validator: $rules, error: 'Use zero or a date') === '0')
        ->isTrue()->validate();
    $case->expect($command->askValidated('Date', $rules) === '30/11/2026 17:30')->isTrue()->validate();
    $case->expect($command->askValidated('Blank', []) === '')->isTrue()->validate();
    $case->expect((string)$output)->isEqualTo("Value: Use zero or a date\nValue: Date: Blank: ")->validate();
});

group('Direct validation preflights every rule and argument before input or output', static function (TestCase $case) {
    [$prompt, $input, $output] = promptDefinitionSession("unused\n");
    $command = $prompt->getCommand();
    $invalidRules = [
        ['getValue' => []],
        ['length' => ['min' => 1]],
        ['oneOf' => [['required' => [], 'allOf' => [['date' => [3]]]]]],
        ['allOf' => [['strlen', 'trim']]],
    ];
    foreach ($invalidRules as $index => $rules) {
        $case->expect(fn () => $command->askValidated('Unused', $rules))
            ->isThrowable(InvalidArgumentException::class)->validate("invalid rule map $index");
        $case->expect((string)$output === '' && $input->tell() === 0)->isTrue()->validate("no I/O for $index");
    }
});

group('Direct validation uses command hooks and keeps callable array input unchanged', static function (TestCase $case) {
    $input = new Stream('php://memory');
    $input->write("bad\n  padded\0answer \t\r\n0\n");
    $input->rewind();
    $output = new Stream('php://memory');
    $command = new class (stream: $output, input: $input) extends Command {
        public string $expected = '';

        public function ask(string $message): string
        {
            $this->expected = 'changed during the prompt';
            return parent::ask("Ask $message");
        }

        public function error(string $message, bool $break = true): string|false
        {
            $this->line("Error $message", $break);
            return false;
        }
    };
    $validator = new class () {
        public array $seen = [];

        public function accept(string &$answer): bool
        {
            $this->seen[] = $answer;
            $valid = $answer === "  padded\0answer \t";
            $answer = 'overwritten';
            return $valid;
        }
    };
    $case->expect($command->askValidated('Value', [$validator, 'accept']) === "  padded\0answer \t")
        ->isTrue()->validate();
    $case->expect($validator->seen === ['bad', "  padded\0answer \t"])->isTrue()->validate();
    $command->expected = '0';
    $case->expect($command->askValidated('Snapshot', ['equal' => [&$command->expected]]) === '0')
        ->isTrue()->validate();
    $case->expect((string)$output)->isEqualTo("Ask Value: Error Please try again.\nAsk Value: Ask Snapshot: ")
        ->validate();
});

group('Direct validation retries iteratively and propagates EOF and validator exceptions', static function (TestCase $case) {
    [$prompt, , $output] = promptDefinitionSession("0\n0\n0\n" . str_repeat("no\n", 10000));
    $command = $prompt->getCommand();

    $case->expect(fn () => $command->askValidated('Return type', 'strlen'))
        ->isThrowable(InvalidArgumentException::class)->validate();
    $case->expect(fn () => $command->askValidated('Parameter type', static fn (int $value): bool => $value === 0))
        ->isThrowable(TypeError::class)->validate();
    $case->expect(fn () => $command->askValidated('Callback', static fn () => throw new LogicException('Failed')))
        ->isThrowable(LogicException::class)->validate();
    $case->expect((string)$output)->isEqualTo('Return type: Parameter type: Callback: ')->validate();
    $case->expect(fn () => $command->askValidated('Retry', static fn (string $value): bool => $value === 'yes'))
        ->isThrowable(InputExhaustedException::class)->validate();
    $case->expect(substr_count((string)$output, "Retry: Please try again.\n") === 10000)->isTrue()->validate();
    $case->expect(str_ends_with((string)$output, 'Retry: '))->isTrue()->validate();
});
