<?php

declare(strict_types=1);

// SPEC-007: run an external command with a time limit.

/**
 * Runs $command (a shell string, as get_utility_path() returns it) for at
 * most $seconds (at least 1). The command runs as `exec <command>`, so that
 * stopping it stops the program itself and not only the shell around it
 * (measured, SPEC-007); it must therefore be one simple command. stdout is
 * read without blocking, so a large output cannot stall the run; stderr and
 * stdin are /dev/null. When the time is up the process is killed (signal 9)
 * and the output read so far is returned.
 *
 * On Windows there is no limit (SPEC-007, decided 2026-12-08): the command
 * runs with exec() as before.
 *
 * @return array{status: 'ok'|'failed'|'timeout', exit: int|null, output: string}
 *     ok: exit status 0; failed: another exit status, or not started (exit null)
 */
function c2pa_check_run_limited(string $command, int $seconds): array
{
    if (PHP_OS_FAMILY === 'Windows') {
        $lines = [];
        $exit = 1;
        exec($command . ' 2>NUL', $lines, $exit);
        return ['status' => $exit === 0 ? 'ok' : 'failed', 'exit' => $exit, 'output' => implode("\n", $lines)];
    }

    $deadline = microtime(true) + max($seconds, 1);
    $pipes = [];
    $process = @proc_open(
        'exec ' . $command,
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    if (!is_resource($process) || !isset($pipes[1]) || !is_resource($pipes[1])) {
        return ['status' => 'failed', 'exit' => null, 'output' => ''];
    }
    $stdout = $pipes[1];
    stream_set_blocking($stdout, false);

    $output = '';
    $exit = null;
    $timedOut = false;

    // Read until the process closes stdout.
    while (!feof($stdout)) {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            $timedOut = true;
            break;
        }
        $read = [$stdout];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1.0) * 1e6));
        if ($ready === false) {
            $timedOut = true; // cannot wait any more; treat as not answering
            break;
        }
        if ($ready > 0) {
            $chunk = fread($stdout, 65536);
            if (is_string($chunk)) {
                $output .= $chunk;
            }
        }
    }

    // Wait for the exit status (the process may close stdout before it ends).
    while (!$timedOut) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exit = $status['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            $timedOut = true;
            break;
        }
        usleep(5000);
    }

    if ($timedOut) {
        proc_terminate($process, 9);
    }
    fclose($stdout);
    proc_close($process);

    if ($timedOut) {
        return ['status' => 'timeout', 'exit' => null, 'output' => $output];
    }
    return ['status' => $exit === 0 ? 'ok' : 'failed', 'exit' => $exit, 'output' => $output];
}

/**
 * Seconds ExifTool may take to read a file's metadata: 30 (SPEC-007),
 * unless the test-only constant C2PA_CHECK_TEST_EXIFTOOL_TIMEOUT is defined.
 */
function c2pa_check_exiftool_timeout(): int
{
    return c2pa_check_timeout_constant('C2PA_CHECK_TEST_EXIFTOOL_TIMEOUT', 30);
}

/**
 * Seconds `exiftool -ver` may take: 10 (SPEC-007), unless the test-only
 * constant C2PA_CHECK_TEST_VERSION_TIMEOUT is defined.
 */
function c2pa_check_version_timeout(): int
{
    return c2pa_check_timeout_constant('C2PA_CHECK_TEST_VERSION_TIMEOUT', 10);
}

function c2pa_check_timeout_constant(string $name, int $default): int
{
    if (defined($name)) {
        $value = constant($name);
        if (is_int($value) && $value >= 1) {
            return $value;
        }
    }
    return $default;
}
