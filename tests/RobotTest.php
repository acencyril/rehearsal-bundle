<?php

declare(strict_types=1);

namespace Acencyril\RehearsalBundle\Tests;

use Acencyril\RehearsalBundle\Copy\Robot;
use Acencyril\RehearsalBundle\Copy\Shell;
use Acencyril\RehearsalBundle\Copy\SiteCopy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Two copies of a tiny shop, the second one broken in a known way. */
final class RobotTest extends TestCase
{
    private const LOGIN = ['path' => '/login', 'user' => 'test', 'password' => 'secret'];

    /** @var list<SiteCopy> */
    private array $copies = [];

    protected function tearDown(): void
    {
        foreach ($this->copies as $copy) {
            $copy->remove();
            self::assertDirectoryDoesNotExist($copy->dir);
        }
    }

    private function copy(string $broken = ''): SiteCopy
    {
        $this->copies[] = $copy = new SiteCopy(__DIR__, 'x', 'test', true);
        mkdir($copy->dir.'/public', 0o700, true);
        mkdir($copy->dir.'/var/sessions', 0o700, true);
        Shell::copy(__DIR__.'/Fixtures/shop.php', $copy->dir.'/public/index.php');
        file_put_contents($copy->dir.'/public/broken', $broken);
        'style' === $broken || file_put_contents($copy->dir.'/public/style.css', 'body{}');
        file_put_contents($copy->dir.'/.rehearsal-front.php', (new \ReflectionMethod($copy, 'front'))->invoke($copy));
        $copy->start();

        return $copy;
    }

    public function testNothingChanged(): void
    {
        $robot = new Robot($this->copy(), $this->copy());
        $robot->run(self::LOGIN);
        self::assertSame([], $robot->differences);
        self::assertSame([], $robot->untried);
        self::assertTrue($robot->signedIn);
        self::assertGreaterThanOrEqual(2, $robot->forms);
    }

    public function testWhatCouldNotBeTriedIsSaid(): void
    {
        $robot = new Robot($this->copy(), $this->copy());
        $robot->run(null);
        self::assertSame([], $robot->differences);
        self::assertStringContainsString('--login=/login', implode($robot->untried));

        $robot = new Robot($this->copy(), $this->copy());
        $robot->run(['password' => 'wrong'] + self::LOGIN);
        self::assertFalse($robot->signedIn);
        self::assertStringContainsString('before the change too', implode($robot->untried));

        $robot = new Robot($this->copy('strict'), $this->copy('strict'));
        $robot->run(self::LOGIN);
        self::assertStringContainsString('refused what the robot typed', implode($robot->untried));
    }

    #[DataProvider('breakages')]
    public function testABreakageIsSeen(string $broken, string $said): void
    {
        $robot = new Robot($this->copy(), $this->copy($broken));
        $robot->run(self::LOGIN);
        self::assertStringContainsString($said, implode("\n", $robot->differences));
    }

    /** @return iterable<string, array{string, string}> */
    public static function breakages(): iterable
    {
        yield 'nobody can sign in, every page answers' => ['login', 'signing in worked before'];
        yield 'a page crashes' => ['crash', 'answers 500: Uncaught RuntimeException: no orders'];
        yield 'an order is accepted and not saved' => ['silent', 'the page after form'];
        yield 'a wrong total' => ['sum', 'before "Total: 120 €", now "Total: 102 €"'];
        yield 'a form refuses what it took' => ['strict', 'answered 303, now 422'];
        yield 'a missing style' => ['style', '/style.css is missing'];
    }

    public function testTheCopyNeedsItsKeyAndReachesNobody(): void
    {
        $copy = $this->copy();
        $get = static function (string $path, string $header = '') use ($copy): array {
            $f = fopen($copy->url.$path, 'r', false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'header' => $header]]));
            self::assertIsResource($f);

            return [implode("\n", stream_get_meta_data($f)['wrapper_data']), (string) stream_get_contents($f)];
        };
        foreach (['/', '/style.css', '/?rehearsal-key=wrong'] as $path) {
            self::assertStringContainsString(' 403', $get($path)[0]);
        }
        self::assertStringContainsString('rehearsal_key='.$copy->key, $get('/?rehearsal-key='.$copy->key)[0]);
        [$head, $body] = $get('/', 'Cookie: rehearsal_key='.$copy->key);
        self::assertStringContainsString("form-action 'self'", $head);
        self::assertStringContainsString('Rehearsal: a copy', $body);
        $php = (new \ReflectionMethod($copy, 'php'))->invoke($copy);
        self::assertStringContainsString('stream_socket_client', implode(' ', $php));
        self::assertStringContainsString('allow_url_fopen=0', implode(' ', $php));
    }
}
