<?php

declare(strict_types=1);

/** Owns one CLI fixture worker and its line-oriented output until it exits. */
final class TestWorkerProcess
{
    private const POLL_MICROSECONDS = 20_000;
    private mixed $process = null;
    private mixed $input = null;
    private string $stdout = '';
    private string $stderr = '';
    private int $offset = 0;
    private float $deadline;

    public function __construct(array $command, float $timeoutSeconds = 30.0)
    {
        // Windows proc_open pipes cannot reliably support nonblocking reads. Separate
        // files let the parent poll and retain output even when the child is stuck.
        try {
            $this->stdout = $this->outputFile();
            $this->stderr = $this->outputFile();
            $this->deadline = hrtime(true) / 1e9 + $timeoutSeconds;
            $this->process = proc_open($command,
                [0 => ['pipe', 'r'], 1 => ['file', $this->stdout, 'wb'], 2 => ['file', $this->stderr, 'wb']],
                $pipes, options: ['bypass_shell' => true]);
            if (!is_resource($this->process)) {
                throw new LogicException('Could not start the fixture worker.');
            }
            $this->input = $pipes[0];
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    private function outputFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fm-worker-');
        if ($path === false) {
            throw new LogicException('Could not create a fixture worker output file.');
        }
        return $path;
    }

    public function send(array $message): void
    {
        $line = json_encode($message, JSON_THROW_ON_ERROR) . "\n";
        if (fwrite($this->input, $line) !== strlen($line) || !fflush($this->input)) {
            throw $this->failure('Could not send fixture worker data');
        }
    }

    public function receive(bool $final = false): array
    {
        while (true) {
            $status = proc_get_status($this->process);
            $output = file_get_contents($this->stdout);
            $end = strpos($output, "\n", $this->offset);
            if ($end !== false) {
                $line = substr($output, $this->offset, $end - $this->offset);
                $this->offset = $end + 1;
                try {
                    $message = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw $this->failure('Malformed fixture worker response');
                }
                if (!is_array($message)) {
                    throw $this->failure('Invalid fixture worker response');
                }
                if ($final) {
                    $this->finish($status);
                }
                return $message;
            }
            if (!$status['running']) {
                throw $this->failure('Fixture worker exited before its response (exit ' . $status['exitcode'] . ')');
            }
            $this->checkDeadline('Fixture worker response timed out');
        }
    }

    private function finish(array $status): void
    {
        while ($status['running']) {
            $this->checkDeadline('Fixture worker exit timed out');
            $status = proc_get_status($this->process);
        }
        // PHP 8.2 consumes the exit code on the first non-running status read.
        if ($status['exitcode'] !== 0) {
            throw $this->failure('Fixture worker did not succeed (exit ' . $status['exitcode'] . ')');
        }
        $diagnostics = file_get_contents($this->stderr);
        if ($diagnostics !== '') {
            fwrite(STDERR, $diagnostics);
        }
        $this->close();
    }

    private function checkDeadline(string $reason): void
    {
        if (hrtime(true) / 1e9 >= $this->deadline) {
            throw $this->failure($reason);
        }
        usleep(self::POLL_MICROSECONDS);
    }

    private function failure(string $reason): LogicException
    {
        $stdout = file_get_contents($this->stdout);
        $stderr = file_get_contents($this->stderr);
        $this->close();
        // Job credentials travel on stdin only. The parent reports these output
        // samples as JSON so control characters cannot change the console output.
        $evidence = json_encode([
            'stdout_tail' => substr($stdout, -512),
            'stderr_tail' => substr($stderr, -512),
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        return new LogicException($reason . '. Worker output: ' . $evidence);
    }

    private function close(): void
    {
        if (is_resource($this->input)) {
            fclose($this->input);
        }
        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                proc_terminate($this->process, 9);
                $deadline = hrtime(true) / 1e9 + 2;
                do {
                    $status = proc_get_status($this->process);
                    if (!$status['running']) {
                        break;
                    }
                    usleep(self::POLL_MICROSECONDS);
                } while (hrtime(true) / 1e9 < $deadline);
            }
            if ($status['running']) {
                fwrite(STDERR, "Fixture worker PID {$status['pid']} did not stop. Output remains at {$this->stdout} and {$this->stderr}.\n");
                return;
            }
            proc_close($this->process);
        }
        foreach ([$this->stdout, $this->stderr] as $path) {
            if ($path !== '' && is_file($path)) {
                unlink($path);
            }
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
