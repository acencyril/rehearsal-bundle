<?php

declare(strict_types=1);

namespace Acencyril\RehearsalBundle\Copy;

/** A database of the site, copied under a new name. Only a name made here is ever dropped. */
final class DatabaseClone
{
    private const SCHEMES = ['mysql' => 'mysql', 'mysql2' => 'mysql', 'mysqli' => 'mysql', 'pdo-mysql' => 'mysql', 'mariadb' => 'mysql', 'pgsql' => 'pgsql', 'postgres' => 'pgsql', 'postgresql' => 'pgsql', 'pdo-pgsql' => 'pgsql', 'sqlite' => 'sqlite', 'sqlite3' => 'sqlite', 'pdo-sqlite' => 'sqlite'];
    private const NAME = '/^rehearsal_[a-f0-9]{12}$/D';

    private bool $made = false;

    /** @param array<string, mixed> $parts */
    private function __construct(public readonly string $kind, public readonly string $url, public readonly string $name, private readonly array $parts)
    {
    }

    public static function kind(string $url): ?string
    {
        return preg_match('#^([a-z0-9+-]+):#i', $url, $m) ? self::SCHEMES[strtolower($m[1])] ?? null : null;
    }

    public static function of(string $url, string $project, string $copy): self
    {
        $kind = self::kind($url) ?? throw new CopyFailed('Unknown database.');
        if ('sqlite' === $kind) {
            // sqlite:///relative or sqlite:////absolute, as Doctrine reads it
            $path = str_replace('%kernel.project_dir%', $project, (string) preg_replace('#^[a-z0-9-]+://[^/]*/#i', '', explode('?', $url)[0]));
            if (str_contains($url, ':memory:')) {
                return new self($kind, $url, ':memory:', []);
            }
            if ('' === $path || str_contains($path, '%')) {
                throw new CopyFailed('Could not find the SQLite file of '.self::hide($url));
            }
            $path = str_starts_with($path, '/') ? $path : $project.'/public/'.$path;
            $name = 'rehearsal_'.bin2hex(random_bytes(6));

            return new self($kind, 'sqlite:///'.$copy.'/var/'.$name.'.db', $name, ['from' => $path, 'to' => $copy.'/var/'.$name.'.db']);
        }
        $parts = parse_url($url);
        if (!\is_array($parts) || '' === ltrim($parts['path'] ?? '', '/')) {
            throw new CopyFailed('Could not read '.self::hide($url));
        }
        $name = 'rehearsal_'.bin2hex(random_bytes(6));
        $new = preg_replace('#^([^:]+://[^/]*/)[^?\#]+#', '${1}'.$name, $url);

        return new self($kind, (string) $new, $name, ['host' => $parts['host'] ?? 'localhost', 'port' => (string) ($parts['port'] ?? ('mysql' === $kind ? 3306 : 5432)), 'user' => rawurldecode($parts['user'] ?? ''), 'pass' => rawurldecode($parts['pass'] ?? ''), 'db' => rawurldecode(ltrim($parts['path'] ?? '', '/'))]);
    }

    /** A database left by a run that was killed: the one to drop. */
    public static function left(string $source, string $name): ?self
    {
        if (!preg_match(self::NAME, $name) || !\in_array(self::kind($source), ['mysql', 'pgsql'], true)) {
            return null;
        }
        $made = self::of($source, '', '');
        $left = new self($made->kind, $made->url, $name, $made->parts);
        $left->made = true;

        return $left;
    }

    public static function hide(string $url): string
    {
        return (string) preg_replace('#//[^@/]*@#', '//…@', explode('?', $url)[0]);
    }

    /** @param array<string, string> $env */
    public function make(string $dir, array $env): void
    {
        if ('sqlite' === $this->kind) {
            if (isset($this->parts['from'])) {
                if (!is_file($this->parts['from'])) {
                    throw new CopyFailed('The SQLite file does not exist: '.$this->parts['from']);
                }
                Shell::copy($this->parts['from'], $this->parts['to']);
                foreach (['-wal', '-shm'] as $side) {
                    if (is_file($this->parts['from'].$side)) {
                        Shell::copy($this->parts['from'].$side, $this->parts['to'].$side);
                    }
                }
            }

            return;
        }
        $file = $dir.'/.rehearsal-dump.sql';
        $env = $this->secret($env);
        [$dump, $sql, $load] = 'mysql' === $this->kind
            ? [['mysqldump', '--single-transaction', '--quick', '--no-tablespaces', ...$this->to(), $this->parts['db']], ['mysql', ...$this->to(), '-e', 'CREATE DATABASE `'.$this->name.'`'], ['mysql', ...$this->to(), $this->name]]
            : [['pg_dump', '--no-owner', '--no-privileges', ...$this->to(), $this->parts['db']], ['psql', '-q', ...$this->to(), '-d', $this->parts['db'], '-c', 'CREATE DATABASE "'.$this->name.'"'], ['psql', '-q', '-v', 'ON_ERROR_STOP=1', ...$this->to(), '-d', $this->name]];
        try {
            [$code, $said] = Shell::run($dump, $dir, $env, stdout: $file);
            if (0 !== $code) {
                throw new CopyFailed('The database could not be read with '.$dump[0].'. '.Shell::tail($said));
            }
            [$code, $said] = Shell::run($sql, $dir, $env);
            if (0 !== $code) {
                throw new CopyFailed('The database account may not create a database for the copy. Give it that right, or run this where it has it. '.Shell::tail($said));
            }
            $this->made = true;
            [$code, $said] = Shell::run($load, $dir, $env, stdin: $file);
            if (0 !== $code) {
                throw new CopyFailed('The database could not be copied. '.Shell::tail($said));
            }
        } finally {
            @unlink($file);
        }
    }

    /** @param array<string, string> $env */
    public function drop(string $dir, array $env): bool
    {
        if (!$this->made || !preg_match(self::NAME, $this->name)) {
            return true;
        }
        $this->made = false;
        $sql = 'mysql' === $this->kind ? ['mysql', ...$this->to(), '-e', 'DROP DATABASE `'.$this->name.'`'] : ['psql', '-q', ...$this->to(), '-d', $this->parts['db'], '-c', 'DROP DATABASE "'.$this->name.'" WITH (FORCE)'];

        return 0 === Shell::run($sql, $dir, $this->secret($env))[0];
    }

    /** @return list<string> */
    private function to(): array
    {
        return 'mysql' === $this->kind
            ? ['--host='.$this->parts['host'], '--port='.$this->parts['port'], '--user='.$this->parts['user'], ...('localhost' === $this->parts['host'] ? [] : ['--protocol=TCP'])]
            : ['--host='.$this->parts['host'], '--port='.$this->parts['port'], '--username='.$this->parts['user'], '--no-password'];
    }

    /** The password goes by the environment: on the command line, everybody on the machine could read it. @param array<string, string> $env @return array<string, string> */
    private function secret(array $env): array
    {
        return ['mysql' === $this->kind ? 'MYSQL_PWD' : 'PGPASSWORD' => $this->parts['pass']] + $env;
    }
}
