<?php

declare(strict_types=1);

namespace Acencyril\RehearsalBundle\Copy;

/**
 * The application at one commit, in a folder of its own, with a database of its own, that reaches nobody:
 * no mail, no other service. It answers on this machine only, to who has its key.
 */
final class SiteCopy
{
    /** needed to start, and usually not in Git */
    private const LOCAL = ['.env.local', '.env.local.php', 'config/secrets', 'config/jwt', 'public/build', 'assets/vendor'];
    private const HARMLESS = ['http', 'https', 'null', 'file', 'flock', 'semaphore', 'in-memory', 'sync', 'array', 'data'];

    public readonly string $dir;
    public readonly string $key;
    public string $url = '';
    /** @var list<string> what this copy does not have */
    public array $missing = [];
    /** @var array<string, string> */
    private array $set = [];
    /** @var list<DatabaseClone> */
    private array $databases = [];
    /** @var array<string, string> name => address of the original, to clean after a run that was killed */
    private array $sources = [];
    /** @var resource|null */
    private $server;

    /**
     * @param array<string, string> $env     what the caller sets by hand
     * @param list<string>          $allowed services the caller lets the copy use
     */
    public function __construct(private readonly string $project, public readonly string $commit, private readonly string $environment, private readonly bool $debug, private readonly array $env = [], private readonly array $allowed = [])
    {
        $this->dir = sys_get_temp_dir().'/rehearsal-'.bin2hex(random_bytes(6));
        $this->key = bin2hex(random_bytes(16));
    }

    /**
     * @param array<string, string> $variables the environment variables of the application
     * @param list<string>          $prepare   commands to run in the copy, for what this does not know how to build
     */
    public function build(array $variables, bool $migrate, array $prepare): void
    {
        if (!mkdir($this->dir, 0o700)) {
            throw new CopyFailed('Could not write in '.sys_get_temp_dir());
        }
        $this->must(['git', 'clone', '--quiet', '--shared', '--no-checkout', $this->project, $this->dir], 'The code could not be copied', $this->dir);
        $this->must(['git', 'checkout', '--quiet', '--detach', $this->commit], 'This commit could not be opened');
        foreach ([...self::LOCAL, '.env.'.$this->environment.'.local'] as $local) {
            if (file_exists($this->project.'/'.$local) && !file_exists($this->dir.'/'.$local)) {
                Shell::copy($this->project.'/'.$local, $this->dir.'/'.$local);
            }
        }
        @mkdir($this->dir.'/var/sessions', 0o700, true);
        $this->isolate($variables);
        file_put_contents($this->dir.'/.rehearsal-front.php', $this->front());
        if (is_dir($this->project.'/vendor') && !is_dir($this->dir.'/vendor')) {
            Shell::copy($this->project.'/vendor', $this->dir.'/vendor');
        }
        $this->install($this->debug);
        $this->check();
        $commands = array_filter(explode("\n", $this->console(['list', '--raw'])[1]));
        $has = static fn (string $name) => [] !== preg_grep('/^'.preg_quote($name, '/').'\s/', $commands);
        if ($migrate && $has('doctrine:migrations:migrate')) {
            [$code, $said] = $this->console(['doctrine:migrations:migrate', '--no-interaction', '--allow-no-migration']);
            if (0 !== $code) {
                throw new CopyFailed('The migrations of this version do not pass. '.Shell::tail($said));
            }
        }
        if ($has('importmap:install')) {
            // the only step that may go out: it downloads the scripts the application pins
if (0 !== Shell::run([\PHP_BINARY, 'bin/console', 'importmap:install'], $this->dir, $this->variables())[0]) {
                $this->missing[] = 'the scripts of importmap.php could not be downloaded';
            }
        }
        if ($has('assets:install')) {
            $this->console(['assets:install', 'public']);
        }
        $builds = array_filter(['sass:build', 'tailwind:build', 'typescript:build'], $has);
        $whole = $this->debug || [] === $builds;
        if (!$whole) {
            // styles are often made from packages that production does not install
            $this->install(true);
        }
        foreach ($builds as $build) {
            $this->must([\PHP_BINARY, 'bin/console', $build], $build.' does not pass', null, $this->variables());
        }
        foreach ($prepare as $command) {
            $this->must(['/bin/sh', '-c', $command], 'This command failed in the copy: '.$command, null, $this->variables());
        }
        if (!$this->debug && $has('asset-map:compile')) {
            $this->console(['asset-map:compile']);
        }
        if (!$whole) {
            $this->install(false);
        }
    }

    private function install(bool $dev): void
    {
        $composer = getenv('COMPOSER_BINARY') ?: 'composer';
        $this->must([...(str_ends_with($composer, '.phar') ? [\PHP_BINARY, $composer] : [$composer]), 'install', '--no-interaction', '--no-progress', '--prefer-dist', '--no-scripts', ...($dev ? [] : ['--no-dev'])], 'Composer could not install this version', null, ['COMPOSER_ALLOW_SUPERUSER' => '1'] + getenv());
    }

    public function start(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0') ?: throw new CopyFailed('No free port on this machine.');
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $this->url = 'http://'.$address;
        file_put_contents($this->dir.'/.rehearsal-router.php', self::router());
        $log = ['file', $this->dir.'/.rehearsal-server.log', 'a'];
        $server = proc_open([...$this->php(), '-S', $address, '-t', $this->dir.'/public', $this->dir.'/.rehearsal-router.php'], [['file', '/dev/null', 'r'], $log, $log], $pipes, $this->dir.'/public', $this->quiet());
        if (!\is_resource($server)) {
            throw new CopyFailed('The copy could not be opened.');
        }
        $this->server = $server;
        $this->note();
        for ($i = 0; $i < 50; ++$i) {
            if (false !== $s = @stream_socket_client('tcp://'.$address, $e, $m, 0.2)) {
                fclose($s);

                return;
            }
            usleep(100000);
        }
        throw new CopyFailed('The copy does not answer.');
    }

    /** The last error the application wrote, to say more than « 500 ». */
    public function lastError(): string
    {
        $all = '';
        foreach ([$this->dir.'/.rehearsal-server.log', ...(glob($this->dir.'/var/log/*.log') ?: [])] as $file) {
            $all .= substr((string) @file_get_contents($file), -200000);
        }
        if (!preg_match_all('/(?:Uncaught PHP Exception |PHP Fatal error: +)(.{1,300})/', $all, $m)) {
            return '';
        }

        return trim(str_replace($this->dir.'/', '', explode(' {"exception"', (string) end($m[1]))[0]));
    }

    public function stop(): void
    {
        if (\is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = null;
    }

    private function note(): void
    {
        file_put_contents($this->dir.'/.rehearsal-state.json', json_encode(['pid' => getmypid(), 'server' => \is_resource($this->server) ? proc_get_status($this->server)['pid'] : 0, 'databases' => $this->sources]));
    }

    /** Removes what a run that was killed (power, kill -9) left behind. */
    public static function sweep(): void
    {
        foreach (glob(sys_get_temp_dir().'/rehearsal-*', \GLOB_ONLYDIR) ?: [] as $dir) {
            if (!preg_match('#/rehearsal-[a-f0-9]{12}$#D', $dir) || (\function_exists('posix_geteuid') && fileowner($dir) !== posix_geteuid())) {
                continue;
            }
            $state = json_decode((string) @file_get_contents($dir.'/.rehearsal-state.json'), true);
            $alive = static fn (int $pid, string $name) => $pid > 1 && (!is_dir('/proc/self') || str_contains((string) @file_get_contents('/proc/'.$pid.'/cmdline'), $name));
            if (!\is_array($state) || $alive((int) ($state['pid'] ?? 0), 'rehearsal:try')) {
                // being made, or in use: a folder without a state is left alone for a day
                if (\is_array($state) || filemtime($dir) > time() - 86400) {
                    continue;
                }
            }
            $server = (int) ($state['server'] ?? 0);
            if (\function_exists('posix_kill') && is_dir('/proc/self') && $alive($server, $dir)) {
                posix_kill($server, 15);
            }
            foreach (\is_array($state['databases'] ?? null) ? $state['databases'] : [] as $name => $source) {
                DatabaseClone::left((string) $source, (string) $name)?->drop(sys_get_temp_dir(), getenv());
            }
            Shell::remove($dir);
        }
    }

    /** @return list<string> the databases that could not be dropped */
    public function remove(): array
    {
        $this->stop();
        $left = [];
        foreach ($this->databases as $database) {
            if (!$database->drop(sys_get_temp_dir(), getenv())) {
                $left[] = $database->name;
            }
        }
        $this->databases = [];
        Shell::remove($this->dir);

        return $left;
    }

    /**
     * Gives the copy databases of its own, and refuses a service it could share with the site.
     *
     * @param array<string, string> $variables
     */
    private function isolate(array $variables): void
    {
        $this->set = ['APP_ENV' => $this->environment, 'APP_DEBUG' => $this->debug ? '1' : '0'];
        $shared = [];
        $known = explode(',', $variables['SYMFONY_DOTENV_VARS'] ?? '');
        foreach ($variables as $name => $value) {
            if (isset($this->env[$name]) || \in_array($name, $this->allowed, true) || !preg_match('#^([a-z0-9+.-]+):#i', $value, $m)) {
                continue;
            }
            $scheme = strtolower($m[1]);
            if (null !== DatabaseClone::kind($value)) {
                $this->databases[] = $database = DatabaseClone::of($value, $this->project, $this->dir);
                $this->sources[$database->name] = $value;
                $this->note();
                $database->make($this->dir, getenv());
                $this->set[$name] = $database->url;
            } elseif (str_contains($name, 'MAILER')) {
                $this->set[$name] = 'null://null';
            } elseif (str_contains($name, 'MESSENGER') && 'doctrine' !== $scheme) {
                $this->set[$name] = 'in-memory://';
            } elseif ((\in_array($name, $known, true) || preg_match('/_(URL|URI|DSN)$/', $name)) && str_contains($value, '://') && !\in_array($scheme, [...self::HARMLESS, 'doctrine'], true)) {
                $shared[] = $name.' ('.$scheme.')';
            }
        }
        if ([] !== $shared) {
            throw new CopyFailed('The copy would share these with the site: '.implode(', ', $shared).'. Give each one another value (--set=NAME=VALUE), or let the copy use it (--allow=NAME).');
        }
        $this->set = $this->env + $this->set;
    }

    /** Asks the copy itself which databases it would open. A setting this class cannot see (DB_HOST, a parameter) is caught here. */
    private function check(): void
    {
        [$code, $said] = $this->console(['rehearsal:try', '--connections']);
        $lines = array_values(array_filter(explode("\n", $said), static fn (string $l) => str_starts_with($l, '{"connections"')));
        $seen = json_decode($lines[0] ?? '', true);
        if (0 !== $code || !\is_array($seen['connections'] ?? null)) {
            throw new CopyFailed('The copy does not start. '.Shell::tail($said));
        }
        $own = array_map(static fn (DatabaseClone $d) => $d->name, $this->databases);
        foreach ($seen['connections'] as $connection => $database) {
            if (!\in_array($database, $own, true) && !\in_array('connection:'.$connection, $this->allowed, true)) {
                throw new CopyFailed(sprintf('The copy would open the database of the site (connection "%s"): it is not set by a URL in an environment variable. Nothing was tried. If this connection may be shared, add --allow=connection:%1$s', $connection));
            }
        }
    }

    /** @param list<string> $arguments @return array{int, string} */
    private function console(array $arguments): array
    {
        return Shell::run([...$this->php(), 'bin/console', ...$arguments, '--no-ansi'], $this->dir, $this->quiet());
    }

    /** @param list<string> $command @param array<string, string>|null $env */
    private function must(array $command, string $why, ?string $dir = null, ?array $env = null): void
    {
        [$code, $said] = Shell::run($command, $dir ?? $this->dir, $env ?? getenv());
        if (0 !== $code) {
            throw new CopyFailed($why.'. '.Shell::tail($said));
        }
    }

    /** @return list<string> PHP, unable to write to anybody */
    private function php(): array
    {
        $settings = ['variables_order=EGPCS', 'opcache.enable=0', 'auto_prepend_file="'.$this->dir.'/.rehearsal-front.php"', 'session.save_path="'.$this->dir.'/var/sessions"',
            'sendmail_path="cat > /dev/null"', 'allow_url_fopen=0', 'disable_functions='.trim(ini_get('disable_functions').',fsockopen,pfsockopen,stream_socket_client', ','),
            ...(\PHP_VERSION_ID < 80500 ? ['disable_classes=SoapClient'] : [])];
        $command = [\PHP_BINARY];
        foreach ($settings as $setting) {
            array_push($command, '-d', $setting);
        }

        return $command;
    }

    /** @return array<string, string> */
    private function variables(): array
    {
        $env = getenv();
        unset($env['SYMFONY_DOTENV_VARS']);

        return $this->set + $env;
    }

    /** @return array<string, string> with a proxy that does not exist: what goes out goes nowhere */
    private function quiet(): array
    {
        $nowhere = 'http://127.0.0.1:9';

        return ['http_proxy' => $nowhere, 'https_proxy' => $nowhere, 'HTTPS_PROXY' => $nowhere, 'all_proxy' => $nowhere, 'ALL_PROXY' => $nowhere, 'no_proxy' => '', 'NO_PROXY' => ''] + $this->variables();
    }

    /** Runs before every script of the copy. */
    private function front(): string
    {
        return '<?php
if (defined("REHEARSAL_COPY")) { return; }
define("REHEARSAL_COPY", true);
foreach ('.var_export($this->set, true).' as $k => $v) { $_ENV[$k] = $_SERVER[$k] = $v; }
unset($k, $v);
if ("cli" === PHP_SAPI) { return; }
$rehearsal = '.var_export($this->key, true).';
if (isset($_GET["rehearsal-key"]) && is_string($_GET["rehearsal-key"]) && hash_equals($rehearsal, $_GET["rehearsal-key"])) {
    header("Set-Cookie: rehearsal_key=".$rehearsal."; Path=/; HttpOnly; SameSite=Lax");
    header("Location: /", true, 302);
    exit;
}
if (!hash_equals($rehearsal, (string) ($_COOKIE["rehearsal_key"] ?? $_SERVER["HTTP_X_REHEARSAL_KEY"] ?? ""))) {
    http_response_code(403);
    header("Content-Type: text/plain; charset=utf-8");
    exit("This copy needs its key: open the whole address given by rehearsal:try.");
}
unset($rehearsal, $_COOKIE["rehearsal_key"]);
header("Content-Security-Policy: default-src \'self\' \'unsafe-inline\' \'unsafe-eval\' data: blob:; img-src * data: blob:; style-src * \'unsafe-inline\'; font-src * data:; form-action \'self\'", false);
ob_start(static function ($page) {
    $at = preg_match("#^content-type:(?!\s*text/html)#im", implode("\n", headers_list())) ? false : strripos($page, "</body>");

    return false === $at ? $page : substr_replace($page, "<div style=\"position:fixed;z-index:2147483647;left:0;bottom:0;padding:6px 12px;background:#152a3c;color:#fff;font:14px sans-serif\">Rehearsal: a copy. The site is not touched.</div>", $at, 0);
});
';
    }

    private static function router(): string
    {
        return '<?php
require_once __DIR__."/.rehearsal-front.php";
$p = rawurldecode((string) parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH));
if ("/" !== $p && !preg_match("#/\.#", $p) && is_file(__DIR__."/public".$p)) { return false; }
$_SERVER["SCRIPT_NAME"] = $_SERVER["PHP_SELF"] = "/index.php";
$_SERVER["SCRIPT_FILENAME"] = __DIR__."/public/index.php";
unset($p);
require __DIR__."/public/index.php";
';
    }
}
