<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Tests\Unit\Hub;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SwooleBundle\Mercure\Hub\Message;
use Symfony\Component\Mercure\Update;

final class MessageTest extends TestCase
{
    public function testServerSentEventFrame(): void
    {
        $message = new Message('id-1', ['/a'], "line 1\r\nline 2", false, 'status', 3000);

        self::assertSame(
            "id: id-1\nevent: status\nretry: 3000\ndata: line 1\ndata: line 2\n\n",
            $message->toServerSentEvent(),
        );
    }

    public function testMinimalFrame(): void
    {
        self::assertSame("id: x\ndata: \n\n", (new Message('x', ['/a'], ''))->toServerSentEvent());
    }

    public function testJsonRoundTrip(): void
    {
        $message = new Message('id-1', ['/a', '/b'], '{"x":1}', true, 'type', 10);

        self::assertEquals($message, Message::fromJson($message->toJson()));
    }

    public function testRejectsMalformedJson(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Message::fromJson('{"id":1}');
    }

    public function testFromUpdateGeneratesUrnUuid(): void
    {
        $message = Message::fromUpdate(new Update(['/a'], 'data', true));

        self::assertMatchesRegularExpression(
            '/^urn:uuid:[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $message->id,
        );
        self::assertSame(['/a'], $message->topics);
        self::assertTrue($message->private);
    }

    public function testFromUpdateKeepsGivenId(): void
    {
        self::assertSame('given', Message::fromUpdate(new Update('/a', 'data', false, 'given'))->id);
    }
}
