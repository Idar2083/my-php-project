<?php

declare(strict_types=1);

/** @param list<string> $command */
function startBackgroundCommand(array $command): int
{
    pcntl_sigprocmask(SIG_BLOCK, [SIGTERM, SIGQUIT, SIGINT], $oldMask);
    $pid = pcntl_fork();

    if ($pid === 0) {
        foreach ([SIGTERM, SIGQUIT, SIGINT] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }
        if (posix_setsid() === -1) {
            exit(1);
        }
        pcntl_sigprocmask(SIG_SETMASK, $oldMask);
        pcntl_exec($command[0], array_slice($command, 1));
        exit(1);
    }

    pcntl_sigprocmask(SIG_SETMASK, $oldMask);

    return $pid;
}

/**
 * A single foreground schedule:run at each minute boundary. Stop signals are
 * deliberately not forwarded: Laravel's current command must finish first.
 * The isolated session contains schedule:run and its foreground descendants.
 *
 * @param list<string> $command
 * @param list<string>|null $workerCommand
 */
function runScheduler(array $command, int $graceSeconds = 60, bool $immediate = false, ?array $workerCommand = null): int
{
    if (!extension_loaded('pcntl') || !function_exists('posix_setsid')) {
        fwrite(STDERR, "Scheduler requires pcntl and posix.\n");

        return 1;
    }
    $stopping = false;
    $deadline = PHP_FLOAT_MAX;
    $child = null;
    $leaderDone = false;
    $statusCode = 0;
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGQUIT, SIGINT] as $signal) {
        pcntl_signal($signal, static function () use (&$stopping, &$deadline, $graceSeconds): void {
            if (!$stopping) {
                $stopping = true;
                $deadline = hrtime(true) / 1e9 + $graceSeconds;
            }
        });
    }
    $worker = $workerCommand === null ? null : startBackgroundCommand($workerCommand);
    if ($worker === -1) {
        fwrite(STDERR, "Cannot start payment queue worker.\n");

        return 1;
    }

    $workerSignaled = false;
    $next = $immediate ? 0 : (intdiv(time(), 60) + 1) * 60;
    while (true) {
        if ($stopping && $worker !== null && !$workerSignaled) {
            posix_kill($worker, SIGTERM);
            $workerSignaled = true;
        }
        if ($child === null && $worker === null && $stopping) {
            return $statusCode;
        }
        if ($child === null && !$stopping && time() >= $next) {
            $pid = startBackgroundCommand($command);
            $child = $pid > 0 ? $pid : null;
            $leaderDone = false;
            if ($pid === -1) {
                fwrite(STDERR, "Cannot start scheduler command.\n");
                $statusCode = 1;
                $stopping = true;
                $deadline = hrtime(true) / 1e9 + $graceSeconds;
            }
            $next = (intdiv(time(), 60) + 1) * 60;
        }
        while (($reaped = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            if ($reaped === $worker) {
                $worker = null;
                if (!$stopping) {
                    fwrite(STDERR, "Payment queue worker exited.\n");
                    $statusCode = 1;
                    $stopping = true;
                    $deadline = hrtime(true) / 1e9 + $graceSeconds;
                }
            } elseif ($reaped === $child) {
                $leaderDone = true;
                $childStatus = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 128 + pcntl_wtermsig($status);
                if ($childStatus !== 0) {
                    $statusCode = $childStatus;
                }
            }
        }
        if ($child !== null && $leaderDone && !posix_kill(-$child, 0)) {
            $child = null;
            if ($statusCode !== 0 && !$stopping) {
                fwrite(STDERR, "Scheduler command failed.\n");
                $stopping = true;
                $deadline = hrtime(true) / 1e9 + $graceSeconds;
            }
        }
        if ($stopping && hrtime(true) / 1e9 >= $deadline && ($child !== null || $worker !== null)) {
            fwrite(STDERR, "Background process shutdown deadline exceeded.\n");
            if ($child !== null) {
                posix_kill(-$child, SIGKILL);
            }
            if ($worker !== null) {
                posix_kill(-$worker, SIGKILL);
                posix_kill($worker, SIGKILL);
            }
            while (pcntl_waitpid(-1, $status) > 0) {
            }

            return 124;
        }
        usleep(50_000);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(runScheduler(
        [PHP_BINARY, '/var/www/app/artisan', 'schedule:run'],
        graceSeconds: 65,
        workerCommand: [
            PHP_BINARY, '/var/www/app/artisan', 'queue:work', 'database',
            '--queue=payments', '--timeout=55', '--sleep=3', '--tries=3',
        ],
    ));
}
