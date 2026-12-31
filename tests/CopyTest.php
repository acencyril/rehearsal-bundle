<?php

declare(strict_types=1);

namespace Acencyril\RehearsalBundle\Tests;

use Acencyril\RehearsalBundle\Copy\CopyFailed;
use Acencyril\RehearsalBundle\Copy\DatabaseClone;
use Acencyril\RehearsalBundle\Copy\Shell;
use Acencyril\RehearsalBundle\Copy\SiteCopy;
use PHPUnit\Framework\TestCase;

final class CopyTest extends TestCase
{
    public function testTheCopyHasADatabaseOfItsOwn(): void
    {
        $clone = DatabaseClone::of('mysql://app:p%40ss@db:3307/shop?serverVersion=8', '/site', '/copy');
        self::assertMatchesRegularExpression('#^mysql://app:p%40ss@db:3307/rehearsal_[a-f0-9]{12}\?serverVersion=8$#', $clone->url);
        $clone = DatabaseClone::of('postgresql://app@db/shop', '/site', '/copy');
        self::assertMatchesRegularExpression('#^postgresql://app@db/rehearsal_[a-f0-9]{12}$#', $clone->url);
        $clone = DatabaseClone::of('sqlite:///%kernel.project_dir%/var/data.db', '/site', '/copy');
        self::assertMatchesRegularExpression('#^sqlite:////copy/var/rehearsal_[a-f0-9]{12}\.db$#', $clone->url);
        self::assertSame('mysql://…@db/shop', DatabaseClone::hide('mysql://app:secret@db/shop?x=1'));
        self::assertNull(DatabaseClone::kind('redis://cache'));
    }

    public function testOnlyADatabaseMadeHereCanBeDropped(): void
    {
        self::assertNull(DatabaseClone::left('mysql://app@db/shop', 'shop'));
        self::assertNull(DatabaseClone::left('mysql://app@db/shop', 'rehearsal_x`; DROP DATABASE shop'));
        self::assertNotNull(DatabaseClone::left('mysql://app@db/shop', 'rehearsal_0123456789ab'));
    }

    public function testAServiceSharedWithTheSiteStopsEverything(): void
    {
        $isolate = static function (array $variables, array $set = [], array $allowed = []): array {
            $copy = new SiteCopy('/site', 'x', 'prod', false, $set, $allowed);
            (new \ReflectionMethod($copy, 'isolate'))->invoke($copy, $variables);

            return (new \ReflectionProperty($copy, 'set'))->getValue($copy);
        };
        $set = $isolate(['MAILER_DSN' => 'smtp://real', 'MESSENGER_TRANSPORT_DSN' => 'amqp://real', 'DEFAULT_URI' => 'https://site.example', 'OTHER' => 'x']);
        self::assertSame(['null://null', 'in-memory://'], [$set['MAILER_DSN'], $set['MESSENGER_TRANSPORT_DSN']]);
        self::assertSame('redis://other', $isolate(['REDIS_URL' => 'redis://real'], ['REDIS_URL' => 'redis://other'])['REDIS_URL']);
        self::assertArrayNotHasKey('REDIS_URL', $isolate(['REDIS_URL' => 'redis://real'], [], ['REDIS_URL']));
        $this->expectException(CopyFailed::class);
        $this->expectExceptionMessage('REDIS_URL (redis)');
        $isolate(['REDIS_URL' => 'redis://real']);
    }

    public function testWhatAKilledRunLeftIsRemovedAndNothingElse(): void
    {
        $dead = sys_get_temp_dir().'/rehearsal-'.bin2hex(random_bytes(6));
        $other = sys_get_temp_dir().'/rehearsal-notes-'.bin2hex(random_bytes(6));
        $young = sys_get_temp_dir().'/rehearsal-'.bin2hex(random_bytes(6));
        array_map('mkdir', [$dead, $other, $young]);
        file_put_contents($dead.'/.rehearsal-state.json', '{"pid":0,"server":0,"databases":{}}');
        try {
            SiteCopy::sweep();
            self::assertDirectoryDoesNotExist($dead);
            self::assertDirectoryExists($other);
            self::assertDirectoryExists($young);
        } finally {
            array_map([Shell::class, 'remove'], [$dead, $other, $young]);
        }
    }
}
