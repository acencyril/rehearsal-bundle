<?php

declare(strict_types=1);

namespace Acencyril\RehearsalBundle\Command;

use Acencyril\RehearsalBundle\Copy\CopyFailed;
use Acencyril\RehearsalBundle\Copy\Robot;
use Acencyril\RehearsalBundle\Copy\Shell;
use Acencyril\RehearsalBundle\Copy\SiteCopy;
use Acencyril\RehearsalBundle\Model\Change;
use Acencyril\RehearsalBundle\Rehearsal;
use Acencyril\RehearsalBundle\Storage\ChangesReader;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Tries a branch on two copies of the application, before and after, and says what is not the same.
 *
 * Exit code: 0 nothing changed, 1 something changed, 2 not everything could be tried, 3 no copy could be made.
 */
#[AsCommand('rehearsal:try', 'Tries a branch in a copy: the same pages and forms, before and after, then a visit if you want one')]
final class TryCommand extends Command
{
    private const VISIT = 7200;

    /** @var list<SiteCopy> */
    private array $copies = [];

    /** @param object|null $doctrine the registry, when the application has one */
    public function __construct(private readonly Rehearsal $rehearsal, private readonly ChangesReader $changes, private readonly string $project, private readonly string $environment, private readonly bool $debug, private readonly ?object $doctrine = null)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('branch', InputArgument::OPTIONAL, 'the branch, tag or commit to try')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'the version to compare with', 'HEAD')
            ->addOption('visit', null, InputOption::VALUE_NONE, 'leave the copy open afterwards, to click in it yourself')
            ->addOption('change', null, InputOption::VALUE_REQUIRED, 'write the result on this change of the changes file; in auto mode it is then validated if nothing changed')
            ->addOption('login', null, InputOption::VALUE_REQUIRED, 'address of the sign-in page, for example /login')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'the account to sign in with; its password is read from REHEARSAL_PASSWORD')
            ->addOption('page', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'a page to open even if no link leads there')
            ->addOption('ignore', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'beginning of the paths to leave out')
            ->addOption('fill', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'field=value, for a field the robot cannot guess')
            ->addOption('max-pages', null, InputOption::VALUE_REQUIRED, 'pages opened at most, signed out then signed in', '80')
            ->addOption('set', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'NAME=VALUE, an environment variable of the copies')
            ->addOption('allow', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'a service the copies may share with the site')
            ->addOption('prepare', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'a command to run in each copy before opening it, for example "npm ci && npm run build"')
            ->addOption('connections', null, InputOption::VALUE_NONE, 'internal: the databases this application would open')
            ->setHelp(<<<'TXT'
                Two copies are made in the temporary folder, one per version, each with a copy of the database. They send no mail
                and reach no other service. The site is never touched, and the copies are removed at the end.

                  <info>php %command.full_name% upgrade/2026-12</info>
                  <info>REHEARSAL_PASSWORD=… php %command.full_name% upgrade/2026-12 --login=/login --user=test --visit</info>
                  <info>php %command.full_name% upgrade/2026-12 --change=uplift-2026-12-31</info>
                TXT);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('connections')) {
            $output->writeln((string) json_encode(['connections' => $this->connections()], \JSON_FORCE_OBJECT));

            return 0;
        }
        if (!class_exists(AbstractBrowser::class) || !class_exists(Crawler::class)) {
            $output->writeln('<error>This command needs two more packages: composer require symfony/browser-kit symfony/dom-crawler</error>');

            return 3;
        }
        $visit = (bool) $input->getOption('visit');
        if ($visit && !stream_isatty(\STDIN)) {
            $output->writeln('<error>--visit waits for you: run it from a terminal, not from a scheduled task.</error>');

            return 3;
        }
        if (\function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([\SIGTERM, \SIGINT, \SIGHUP] as $signal) {
                pcntl_signal($signal, static fn () => exit(130));
            }
        }
        // the copies hold the data of the site: they never stay behind
        register_shutdown_function(fn () => $this->clean($output));
        try {
            return $this->attempt($input, $output, $visit);
        } catch (CopyFailed $e) {
            $output->writeln('<error>'.$e->getMessage().'</error>');
            $output->writeln('Nothing was decided. The site was not touched.');

            return 3;
        } finally {
            $this->clean($output);
        }
    }

    private function attempt(InputInterface $input, OutputInterface $output, bool $visit): int
    {
        SiteCopy::sweep();
        $branch = (string) $input->getArgument('branch');
        if ('' === $branch) {
            throw new CopyFailed('Say which branch to try.');
        }
        $new = $this->commit($branch);
        $old = $this->commit((string) $input->getOption('from'));
        if ($new === $old) {
            throw new CopyFailed('These are the same version: there is nothing to try.');
        }
        $id = $input->getOption('change');
        if (null !== $id && null === $change = $this->changes->read()->get($id)) {
            throw new CopyFailed('No change "'.$id.'" in '.$this->changes->file().'.');
        }
        if (isset($change) && preg_match('/^[a-f0-9]{7,40}$/', $change->revision) && !str_starts_with($new, $change->revision)) {
            throw new CopyFailed(sprintf('The change "%s" is about commit %s, and %s is at %s. Its result would be about something else.', $id, $change->revision, $branch, substr($new, 0, 10)));
        }
        $login = null;
        if (null !== $path = $input->getOption('login')) {
            $password = $_SERVER['REHEARSAL_PASSWORD'] ?? getenv('REHEARSAL_PASSWORD');
            if (!\is_string($password) || '' === $password || null === $input->getOption('user')) {
                throw new CopyFailed('--login needs --user and the password in the environment variable REHEARSAL_PASSWORD.');
            }
            $login = ['path' => (string) $path, 'user' => (string) $input->getOption('user'), 'password' => $password];
        }
        foreach (['Copy before the change…' => $old, 'Copy with the change…' => $new] as $say => $commit) {
            $output->writeln($say);
            $this->copies[] = $copy = new SiteCopy($this->project, $commit, $this->environment, $this->debug, self::pairs($input->getOption('set')), $input->getOption('allow'));
            $copy->build($this->variables(), $commit === $new, $input->getOption('prepare'));
            $copy->start();
        }
        $output->writeln('The robot opens the pages and sends the forms, in both…');
        $robot = new Robot($this->copies[0], $this->copies[1], $input->getOption('page'), self::pairs($input->getOption('fill')), $input->getOption('ignore'), max(1, (int) $input->getOption('max-pages')));
        $robot->run($login);
        foreach ($this->copies as $copy) {
            array_push($robot->untried, ...$copy->missing);
        }
        $robot->untried = array_unique($robot->untried);

        $tried = sprintf('%d pages and %d forms tried before and after%s', $robot->pages, $robot->forms, $robot->signedIn ? ', signed in too' : '');
        if ($output->isVerbose()) {
            foreach ($robot->sent as $line) {
                $output->writeln(' sent         '.$line);
            }
        }
        foreach ($robot->differences as $line) {
            $output->writeln(' <fg=red>not the same</> '.$line);
        }
        foreach ($robot->untried as $line) {
            $output->writeln(' <fg=yellow>not tried</>    '.$line);
        }
        foreach ($robot->notes as $line) {
            $output->writeln(' note         '.$line);
        }
        [$code, $said] = match (true) {
            [] !== $robot->differences => [1, sprintf('%d not the same as before', \count($robot->differences))],
            [] !== $robot->untried => [2, sprintf('no difference seen, but %d could not be tried', \count($robot->untried))],
            default => [0, 'nothing changed'],
        };
        $output->writeln($tried.': '.$said.'.');
        if (null !== $id) {
            $this->write($id, $code, 'Robot: '.$tried.', '.$said, [...$robot->differences, ...array_map(static fn (string $l) => 'not tried: '.$l, array_values($robot->untried))]);
            foreach ($this->rehearsal->sync()['auto'] as $decision) {
                $output->writeln('validated automatically: '.$decision->change);
            }
        }
        if ($visit) {
            $this->visit($output, $this->copies[1]);
        }

        return $code;
    }

    private function visit(OutputInterface $output, SiteCopy $copy): void
    {
        $port = (string) parse_url($copy->url, \PHP_URL_PORT);
        $output->writeln(['', 'The copy with the change is open. What you write there stays there.', '',
            '  1. On your computer, in another terminal (not needed on this machine):', '       ssh -L '.$port.':127.0.0.1:'.$port.' you@your-server',
            '  2. In your browser:', '       '.$copy->url.'/?rehearsal-key='.$copy->key, '',
            'It sends no mail and reaches no other service: a map, a captcha or a payment form from elsewhere does not work in it.', 'It closes by itself after two hours.', '']);
        $output->write('Press Enter to close it. ');
        $end = time() + self::VISIT;
        do {
            $read = [\STDIN];
            $none = null;
        } while (1 !== @stream_select($read, $none, $none, 1) && time() < $end);
        $output->writeln('');
    }

    /** @param list<string> $lines */
    private function write(string $id, int $code, string $summary, array $lines): void
    {
        $file = $this->changes->file();
        $data = json_decode((string) file_get_contents($file), true);
        foreach ($data['changes'] ?? [] as $i => $change) {
            if (($change['id'] ?? null) !== $id) {
                continue;
            }
            // the application's own tests keep their word: one failure is a failure
            $own = Change::fromArray($change, '', $this->changes->read()->tests)?->tests;
            // kept apart, or a failure of the robot would stay after the fix
            $status = $change['tests']['without_robot'] ?? $own->status ?? 'not_run';
            $failed = 1 === $code || 'failed' === $status;
            $before = trim((string) preg_replace('/ ?(· )?Robot: .*$/s', '', $own->summary ?? ''));
            $data['changes'][$i]['tests'] = [
                'status' => $failed ? 'failed' : (0 === $code ? 'passed' : 'not_run'),
                'summary' => ('' !== $before ? $before.' · ' : '').$summary,
                'failures' => [...array_values(array_filter($own->failures ?? [], static fn (string $f) => !str_starts_with($f, 'Robot: '))), ...array_map(static fn (string $l) => 'Robot: '.$l, $lines)],
                'output' => $own->output ?? '',
                'at' => date(\DATE_ATOM),
                'without_robot' => $status,
            ];
        }
        $temporary = $file.'.'.bin2hex(random_bytes(4));
        file_put_contents($temporary, json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)."\n");
        rename($temporary, $file);
    }

    private function commit(string $name): string
    {
        [$code, $said] = Shell::run(['git', 'rev-parse', '--verify', '--quiet', '--end-of-options', $name.'^{commit}'], $this->project, getenv());
        if (0 !== $code || !preg_match('/^[a-f0-9]{40,64}$/', trim($said))) {
            throw new CopyFailed('"'.$name.'" is not a version of this project. The code must be in Git, with this branch fetched.');
        }

        return trim($said);
    }

    /** @return array<string, string> connection => name of its database */
    private function connections(): array
    {
        $out = [];
        if (null === $this->doctrine || !method_exists($this->doctrine, 'getConnections')) {
            return $out;
        }
        foreach ($this->doctrine->getConnections() as $name => $connection) {
            $params = method_exists($connection, 'getParams') ? $connection->getParams() : [];
            $params = $params['primary'] ?? $params;
            $out[(string) $name] = !empty($params['memory']) ? ':memory:' : (isset($params['path']) ? basename((string) $params['path'], '.db') : (string) ($params['dbname'] ?? ''));
        }

        return $out;
    }

    /** @return array<string, string> */
    private function variables(): array
    {
        return array_filter($_ENV + $_SERVER + getenv(), static fn ($v, $k) => \is_string($v) && \is_string($k) && !str_starts_with($k, 'REHEARSAL_') && !preg_match('/_proxy$/i', $k), \ARRAY_FILTER_USE_BOTH);
    }

    /** @param list<string> $lines @return array<string, string> */
    private static function pairs(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            [$name, $value] = explode('=', $line, 2) + [1 => ''];
            $out[$name] = $value;
        }

        return $out;
    }

    private function clean(OutputInterface $output): void
    {
        foreach ($this->copies as $copy) {
            foreach ($copy->remove() as $left) {
                $output->writeln('<error>This database of a copy could not be removed: '.$left.'</error>');
            }
        }
        $this->copies = [];
    }
}
