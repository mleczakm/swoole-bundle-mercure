<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Swoole\Coroutine;
use Symfony\Component\Lock\LockFactory;

use function array_slice;
use function is_array;
use function is_string;
use function microtime;
use function usleep;

final readonly class CacheHistory
{
    private const string KEY = 'swoole_mercure_replay';

    /** @param positive-int $capacity */
    public function __construct(
        private CacheItemPoolInterface $pool,
        private LockFactory $lockFactory,
        private int $capacity,
    ) {}

    public function append(Message $message): void
    {
        $lock = $this->lockFactory->createLock(self::KEY);
        $deadline = microtime(true) + 0.25;
        while (!$lock->acquire()) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Acquiring the Mercure replay lock timed out.');
            }
            if (Coroutine::getCid() >= 0) {
                Coroutine::sleep(0.005);
            } else {
                usleep(5000);
            }
        }

        try {
            $item = $this->pool->getItem(self::KEY);
            $entries = $item->get();
            $entries = is_array($entries) ? $entries : [];
            $entries[] = $message->toJson();

            if (!$this->pool->save($item->set(array_slice($entries, -$this->capacity)))) {
                throw new RuntimeException('Saving Mercure replay history failed.');
            }
        } finally {
            $lock->release();
        }
    }

    /** @return list<Message> */
    public function messages(): array
    {
        $entries = $this->pool->getItem(self::KEY)->get();
        if (!is_array($entries)) {
            return [];
        }

        $messages = [];
        foreach ($entries as $entry) {
            if (is_string($entry)) {
                $messages[] = Message::fromJson($entry);
            }
        }

        return $messages;
    }
}
