<?php

declare(strict_types=1);

use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Exceptions\PromptException;
use MaplePHP\Prompts\Themes\Blocks;

require dirname(__DIR__) . '/vendor/autoload.php';

$command = new Command();
$command->title('Export report');

try {
    $name = $command->ask('Report name');
    $format = $command->select('Output format', ['text' => 'Plain text', 'json' => 'JSON']);
    $sections = $command->multiSelect('Report sections', ['summary' => 'Summary', 'details' => 'Details'], ['summary']);
    $command->line();

    $blocks = new Blocks($command);
    $blocks->addHeadline('Export preview');
    $blocks->table(['Setting', 'Value'], [
        ['Report', $name],
        ['Format', $format],
        ['Sections', implode(', ', $sections)],
    ]);

    if (!$command->confirm('Approve this export?')) {
        $command->warning('Export cancelled.');
        exit(1);
    }

    $command->line();
    $command->status('Preparing report');
    $command->progress(3, 12, 20);
    $command->success('Export approved.');
} catch (PromptException $exception) {
    $command->error($exception->getMessage());
    exit(1);
}
