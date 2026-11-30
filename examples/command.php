<?php

declare(strict_types=1);

use MaplePHP\Prompts\Command;
use MaplePHP\Prompts\Exceptions\PromptException;
use MaplePHP\Prompts\Themes\Blocks;

require dirname(__DIR__) . '/vendor/autoload.php';

$command = new Command();
$command->title('Export report');

try {
    $name = $command->askValidated('Report name', ['length' => [3, 40]], 'Enter a name with 3 to 40 characters.');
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
    $totals = ['North' => 12, 'South' => 18];
    $report = [];
    $bar = $command->progressBar(count($sections), width: 12);
    try {
        foreach ($sections as $section) {
            $report[$section] = $section === 'summary' ? ['Total' => array_sum($totals)] : $totals;
            $bar->advance();
        }
    } finally {
        $bar->finish();
    }

    if ($format === 'json') {
        $command->line(json_encode($report, JSON_THROW_ON_ERROR));
    } else {
        foreach ($report as $section => $values) {
            $blocks->addText(ucfirst($section));
            $blocks->table(['Region', 'Total'], array_map(null, array_keys($values), $values));
        }
    }
    $command->success('Report prepared.');
} catch (PromptException $exception) {
    $command->error($exception->getMessage());
    exit(1);
}
