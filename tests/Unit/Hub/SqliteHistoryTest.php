<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Unit\Hub;

use PHPUnit\Framework\TestCase;
use SwooleBundle\Mercure\Hub\Message;
use SwooleBundle\Mercure\Hub\SqliteHistory;

final class SqliteHistoryTest extends TestCase
{
    public function testSeparateInstancesShareBoundedReplay(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mercure-history');
        try {
            $writer = new SqliteHistory($path, 2);
            foreach (['a', 'b', 'c'] as $id) {
                $writer->append(new Message($id, ['/private'], 'paid', true));
            }
            $reader = new SqliteHistory($path, 2);
            self::assertNull($reader->since('a'));
            self::assertSame('c', $reader->lastId());
            self::assertEquals([new Message('c', ['/private'], 'paid', true)], $reader->since('b'));
            self::assertSame([], $reader->since('c'));
        } finally {
            unlink($path);
        }
    }
}
