<?php

declare(strict_types=1);

namespace Acencyril\RehearsalBundle\Copy;

/** Runs a command and waits. Arguments are never read by a shell. */
final class Shell
{
    /**
     * @param list<string>          $command
     * @param array<string, string> $env     the whole environment of the command
     *
     * @return array{int, string} exit code, output
     */
    public static function run(array $command, string $dir, array $env, int $timeout = 900, ?string $stdin = null, ?string $stdout = null): array
    {
        $out = $stdout ?? tempnam(sys_get_temp_dir(), 'rehearsal');
        $err = tempnam(sys_get_temp_dir(), 'rehearsal');
        $process = @proc_open($command, [['file', $stdin ?? '/dev/null', 'r'], ['file', $out, 'w'], ['file', $err, 'w']], $pipes, $dir, $env);
        if (!\is_resource($process)) {
            return [127, $command[0].' could not be started'];
        }
        $end = time() + $timeout;
        while (($status = proc_get_status($process))['running'] && time() < $end) {
            usleep(20000);
        }
        if ($status['running']) {
            proc_terminate($process);
        }
        proc_close($process);
        $said = (null === $stdout ? (string) file_get_contents($out) : '').(string) file_get_contents($err);
        if (null === $stdout) {
            @unlink($out);
        }
        @unlink($err);

        return [$status['running'] ? 124 : $status['exitcode'], $said];
    }

    public static function tail(string $said, int $length = 400): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $said))));

        return mb_strcut(implode(' ', \array_slice($lines, -4)), 0, $length);
    }

    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            @chmod($path, 0o700);
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $f) {
                self::remove($path.'/'.$f);
            }
            @rmdir($path);
        }
    }

    public static function copy(string $from, string $to): void
    {
        if (is_dir($from)) {
            if (!is_dir($to) && !@mkdir($to, 0o700, true)) {
                throw new CopyFailed('Could not write '.$to);
            }
            foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $f) {
                self::copy($from.'/'.$f, $to.'/'.$f);
            }
        } elseif (is_file($from)) {
            if (!is_dir(\dirname($to))) {
                @mkdir(\dirname($to), 0o700, true);
            }
            if (!@copy($from, $to)) {
                throw new CopyFailed('Could not copy '.$from.' (disk full?)');
            }
        }
    }
}
