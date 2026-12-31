<?php

declare(strict_types=1);

namespace Acencyril\RehearsalBundle\Tests;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class CommandTest extends WebTestCase
{
    /** @param array<string, mixed> $rehearsal */
    private static function command(string $name, array $rehearsal = []): CommandTester
    {
        self::ensureKernelShutdown();

        return new CommandTester((new Application(self::bootKernel(['rehearsal' => $rehearsal])))->find($name));
    }

    public function testSyncAnnouncesThenSaysNothingNew(): void
    {
        $tester = self::command('rehearsal:sync', ['validation' => 'auto']);
        $tester->execute([]);
        self::assertStringContainsString('new: contact-form (Shorter contact form)', $tester->getDisplay());
        self::assertStringContainsString('validated automatically: uplift-2026-11-02', $tester->getDisplay());
        $tester->execute([]);
        self::assertSame("nothing new\n", $tester->getDisplay());
    }

    public function testStatusForPeopleAndForCi(): void
    {
        self::command('rehearsal:sync', ['validation' => 'auto'])->execute([]);
        $tester = self::command('rehearsal:status', ['validation' => 'auto']);
        $tester->execute([]);
        self::assertStringContainsString('November maintenance: 2 pending, 1 validated, 0 rejected (validation: auto)', $tester->getDisplay());

        $tester->execute(['--json' => true]);
        $data = json_decode($tester->getDisplay(), true);
        self::assertSame(['pending' => 2, 'validated' => 1, 'rejected' => 0], $data['counts']);
        self::assertFalse($data['all_validated']);
        self::assertSame('validated', $data['changes'][0]['state']);
        self::assertTrue($data['changes'][0]['decision']['auto']);
        self::assertSame('passed', $data['changes'][0]['tests']['status']);
    }

    public function testTryRefusesBeforeItMakesAnything(): void
    {
        $tester = self::command('rehearsal:try');
        self::assertSame(3, $tester->execute([]));
        self::assertStringContainsString('Say which branch', $tester->getDisplay());
        self::assertSame(3, $tester->execute(['branch' => '--upload-pack=x']));
        self::assertStringContainsString('not a version of this project', $tester->getDisplay());
        self::assertStringContainsString('The site was not touched', $tester->getDisplay());
        self::assertSame(0, $tester->execute(['--connections' => true]));
        self::assertSame('{"connections":{}}', trim($tester->getDisplay()));
    }

    public function testTheResultOfTheRobotIsWrittenOnItsChange(): void
    {
        $file = sys_get_temp_dir().'/rehearsal-changes-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($file, '{"changes":[{"id":"a","title":"A"},{"id":"b","title":"B","tests":{"status":"failed","summary":"3 failures","failures":["X"]}}]}');
        $write = static function (string $id, int $code, array $lines = []) use ($file): array {
            self::ensureKernelShutdown();
            $command = (new Application(self::bootKernel(['rehearsal' => ['changes_file' => $file]])))->find('rehearsal:try');
            $command = $command instanceof \Symfony\Component\Console\Command\LazyCommand ? $command->getCommand() : $command;
            (new \ReflectionMethod($command, 'write'))->invoke($command, $id, $code, 'Robot: done', $lines);

            return array_column(json_decode((string) file_get_contents($file), true)['changes'], 'tests', 'id')[$id];
        };
        try {
            self::assertSame('passed', $write('a', 0)['status']);
            self::assertSame('failed', $write('a', 1, ['page gone'])['status']);
            self::assertSame('not_run', $write('a', 2)['status']);
            $again = $write('a', 0);
            self::assertSame(['passed', [], 'Robot: done'], [$again['status'], $again['failures'], $again['summary']], 'an earlier failure of the robot does not stay');
            $own = $write('b', 0);
            self::assertSame(['failed', ['X'], '3 failures · Robot: done'], [$own['status'], $own['failures'], $own['summary']], 'the tests of the application keep their word');
        } finally {
            @unlink($file);
        }
    }
}
