#!/usr/bin/env php
<?php

declare(strict_types=1);

use MaplePHP\Prompts\Exceptions\PromptException;
use MaplePHP\Prompts\Prompt;

require dirname(__DIR__) . '/vendor/autoload.php';

$installer = new Prompt();
$command = $installer->getCommand();

$installer->setTitle('Project installer')
    ->setDescription('Collect installation settings and review your choices.')
    ->set([
        'firstName' => [
            'message' => 'First name',
            'validate' => ['length' => [1, 200]],
            'error' => 'Enter a first name.',
        ],
        'lastName' => [
            'message' => 'Last name',
            'default' => 'Doe',
            'validator' => static fn (string $value): bool => strlen($value) >= 3,
            'error' => 'Enter at least three characters.',
        ],
        'email' => [
            'message' => 'Email',
            'validate' => ['isEmail' => []],
            'error' => 'Enter a valid email address.',
        ],
        'ssl' => ['type' => 'toggle', 'message' => 'Use SSL?'],
        'site' => [
            'type' => 'continue',
            'items' => static fn (int $ssl): array => [
                'url' => [
                    'message' => $ssl === 1 ? 'Secure URL' : 'Insecure URL',
                    'validate' => ['isUrl' => []],
                    'error' => 'Enter a full URL.',
                ],
            ],
        ],
        'notice' => ['type' => 'message', 'message' => 'Choose the settings for your first installation.'],
        'environment' => [
            'type' => 'select',
            'message' => 'Environment',
            'items' => ['local' => 'Local', 'staging' => 'Staging', 'production' => 'Production'],
        ],
        'features' => [
            'type' => 'multiselect',
            'message' => 'Optional features',
            'items' => ['reports' => 'Reports', 'alerts' => 'Alerts'],
            'default' => ['reports'],
        ],
        'groupIds' => [
            'type' => 'list',
            'message' => 'Group IDs',
            'validate' => ['isRequired' => [], 'isNumber' => []],
            'error' => static fn (?string $rule): string => $rule === 'isRequired'
                ? 'Enter at least one group ID.'
                : 'Every group ID must be a number.',
        ],
        'password' => [
            'type' => 'password',
            'message' => 'Administrator password',
            'validate' => ['length' => [8, 200]],
            'error' => 'Enter a password with 8 to 200 characters.',
        ],
        'confirm' => ['type' => 'confirm', 'message' => 'Approve these settings?', 'confirm' => 'Settings accepted'],
    ]);

try {
    $answers = $installer->prompt();
    if ($answers === false) {
        $command->warning('Installation cancelled.');
        exit(1);
    }

    $command->progress(4, 12, 20);
    $command->success(sprintf(
        'Installation approved for %s %s at %s (%s).',
        $answers['firstName'],
        $answers['lastName'],
        $answers['site']['url'],
        $answers['environment']
    ));
} catch (PromptException $exception) {
    $command->error($exception->getMessage());
    exit(1);
}
