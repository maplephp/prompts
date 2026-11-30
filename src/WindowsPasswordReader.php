<?php

namespace MaplePHP\Prompts;

use MaplePHP\Prompts\Exceptions\InputExhaustedException;
use MaplePHP\Prompts\Exceptions\InputInterruptedException;
use MaplePHP\Prompts\Exceptions\PromptException;

/**
 * @internal
 */
final class WindowsPasswordReader
{
    public function read(callable $start, callable $finish): string
    {
        if (!function_exists('proc_open') || !defined('STDIN')) {
            throw new PromptException('Could not disable terminal echo for masked input.');
        }

        // ReadKey suppresses echo. Write UTF-8 to the private pipe without changing the console encoding.
        $script = <<<'POWERSHELL'
            $ErrorActionPreference = 'Stop'
            if ([Console]::IsInputRedirected) { exit 1 }
            $output = [Console]::OpenStandardOutput()
            $ready = [byte[]] (10)
            $output.Write($ready, 0, 1)
            $line = [System.Text.StringBuilder]::new()
            while ($true) {
                $key = [Console]::ReadKey($true)
                if ($key.KeyChar -eq [char]3) { exit 2 }
                if ($key.KeyChar -eq [char]26 -and $line.Length -eq 0) { exit 3 }
                if ($key.Key -eq 'Enter' -or $key.KeyChar -eq [char]26) { break }
                if ($key.Key -eq 'Backspace') {
                    if ($line.Length -gt 0) { $line.Length-- }
                } elseif ($key.KeyChar -ne [char]0) {
                    [void] $line.Append($key.KeyChar)
                }
            }
            $bytes = [System.Text.Encoding]::UTF8.GetBytes($line.ToString())
            $output.Write($bytes, 0, $bytes.Length)
            POWERSHELL;
        $process = @proc_open(
            ['powershell.exe', '-NoLogo', '-NoProfile', '-Command', $script],
            [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['file', 'NUL', 'w']],
            $pipes,
            options: ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            throw new PromptException('Could not disable terminal echo for masked input.');
        }
        try {
            if (fread($pipes[1], 1) !== "\n") {
                throw new PromptException('Could not disable terminal echo for masked input.');
            }
            $start();
            try {
                $line = stream_get_contents($pipes[1]);
            } finally {
                $finish();
            }
        } finally {
            // An output stream failure can leave the child waiting for a key.
            if (!isset($line)) {
                proc_terminate($process);
            }
            fclose($pipes[1]);
            $status = proc_close($process);
        }
        if ($status === 2) {
            throw new InputInterruptedException();
        }
        if ($status === 3) {
            throw new InputExhaustedException();
        }
        if ($status !== 0 || $line === false) {
            throw new PromptException('Could not read masked input.');
        }
        return $line;
    }
}
