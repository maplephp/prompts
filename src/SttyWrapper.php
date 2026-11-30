<?php

namespace MaplePHP\Prompts;

use MaplePHP\Prompts\Exceptions\PromptException;

/**
 * Class SttyWrapper
 * @package MaplePHP\Prompts
 * @api
 */
class SttyWrapper
{
    protected array $command = [];

    public function __construct()
    {
    }

    /**
     * Get command as string
     *
     * @return string
     */
    public function __toString(): string
    {
        return $this->get();
    }

    /**
     * Get command as string
     *
     * @return string
     */
    public function get(): string
    {
        return implode(";", $this->command);
    }

    /**
     * Masking input
     *
     * @return self
     */
    public function maskInput(): self
    {
        return $this->toggleEcho(false)->readInput()->toggleEcho(true)->raw('echo $input');
    }

    /**
     * Turn on/off output stream
     *
     * @param bool $bool
     * @return self
     */
    public function toggleEcho(bool $bool): self
    {
        return $this->toggleEnable($bool, "echo");
    }

    /**
     * Toggle character break mode
     *
     * @param bool $bool
     * @return self
     */
    public function toggleCharBreakMode(bool $bool): self
    {
        return $this->toggleEnable($bool, "cbreak");
    }

    /**
     * Will listen to the input
     *
     * @return self
     */
    public function readInput(): self
    {
        return $this->raw('read input');
    }

    /**
     * Toggle a custom command on/off
     *
     * @param bool $bool
     * @param string $command
     * @return self
     */
    public function toggleEnable(bool $bool, string $command): self
    {
        return $this->raw('stty ' . (!$bool ? '-' : '') . $command);
    }

    /**
     * Execute a raw command
     *
     * @param string $input
     * @return self
     */
    public function raw(string $input): self
    {
        $inst = clone $this;
        $inst->command[] = $input;
        return $inst;
    }

    /**
     * Check if the OS is Unix-based
     *
     * @return bool
     */
    public function isUnix(): bool
    {
        $os = php_uname('s');
        $supportedOSes = ['Linux', 'Unix', 'Darwin'];
        foreach ($supportedOSes as $supportedOS) {
            if (stripos($os, $supportedOS) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if stty is supported
     *
     * @return bool
     */
    public function hasSttySupport(): bool
    {
        // Make sure it really is installed
        // Can be absent on specialized UNIX environments (e.g. minimalistic or embedded system)
        if (function_exists("exec") && $this->isUnix()) {
            exec('stty -a 2>&1', $output, $returnStatus);
            return ($returnStatus === 0);
        }
        return false;
    }

    /**
     * @internal
     * @return array{int, int} Terminal rows and columns.
     */
    public function terminalSize(): array
    {
        try {
            return $this->parseSize($this->runStty('size'));
        } catch (PromptException) {
            return [24, 80];
        }
    }

    /**
     * @internal
     * @param resource $terminal The terminal to measure.
     * @return array{int, int} Terminal rows and columns.
     */
    public function outputTerminalSize($terminal): array
    {
        if (!function_exists('proc_open') || !$this->isUnix()) {
            return [24, 80];
        }
        // stty queries its input descriptor. Supply the output terminal even when stdin is redirected.
        $process = proc_open(['stty', 'size'], [$terminal, ['pipe', 'w'], ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            return [24, 80];
        }
        $size = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return proc_close($process) === 0 && $size !== false ? $this->parseSize($size) : [24, 80];
    }

    /** @return array{int, int} */
    private function parseSize(string $size): array
    {
        if (preg_match('/\A([0-9]+)\s+([0-9]+)\z/', trim($size), $parts) !== 1) {
            return [24, 80];
        }
        return [(int)$parts[1] ?: 24, (int)$parts[2] ?: 80];
    }

    /**
     * Apply settings to standard input for the duration of a terminal operation.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     * @throws PromptException
     */
    public function withTerminalMode(callable $callback, string ...$settings): mixed
    {
        $previous = $this->runStty('-g');
        try {
            $this->runStty(...$settings);
            return $callback();
        } finally {
            $this->runStty($previous);
        }
    }

    private function runStty(string ...$settings): string
    {
        if (!function_exists('exec') || !$this->isUnix()) {
            throw new PromptException('Could not configure the terminal with stty.');
        }
        $arguments = implode(' ', array_map('escapeshellarg', $settings));
        $state = exec("stty $arguments 2>/dev/null", $output, $status);
        if ($status !== 0 || $state === false) {
            throw new PromptException('Could not configure the terminal with stty.');
        }
        return $state;
    }
}
