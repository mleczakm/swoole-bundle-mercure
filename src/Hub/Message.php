<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

use InvalidArgumentException;
use JsonException;
use Symfony\Component\Mercure\Update;

use function array_values;
use function bin2hex;
use function chr;
use function explode;
use function implode;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ord;
use function random_bytes;
use function str_replace;
use function str_split;
use function vsprintf;

use const JSON_THROW_ON_ERROR;

/**
 * One update as the hub stores, routes and serialises it.
 */
final readonly class Message
{
    /** Identifies one delivery even if the publisher reuses a public event ID. */
    public string $deliveryId;

    /**
     * @param non-empty-list<string> $topics the first topic is the canonical one, the rest are alternates
     */
    public function __construct(
        public string $id,
        public array $topics,
        public string $data,
        public bool $private = false,
        public ?string $type = null,
        public ?int $retry = null,
        ?string $deliveryId = null,
    ) {
        $this->deliveryId = $deliveryId ?? bin2hex(random_bytes(16));
    }

    public static function fromUpdate(Update $update): self
    {
        $topics = array_values($update->getTopics());
        if ($topics === []) {
            throw new InvalidArgumentException('A Mercure update needs at least one topic.');
        }

        return new self(
            $update->getId() ?? self::generateId(),
            $topics,
            $update->getData(),
            $update->isPrivate(),
            $update->getType(),
            $update->getRetry(),
        );
    }

    public static function generateId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return 'urn:uuid:' . vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @throws InvalidArgumentException when the payload was not produced by {@see toJson()}
     */
    public static function fromJson(string $json): self
    {
        try {
            $raw = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Malformed hub message.', 0, $e);
        }

        if (
            !is_array($raw)
            || !is_string($raw['id'] ?? null)
            || !is_array($raw['topics'] ?? null)
            || !is_string($raw['data'] ?? null)
            || !is_bool($raw['private'] ?? null)
        ) {
            throw new InvalidArgumentException('Malformed hub message.');
        }

        $topics = [];
        foreach ($raw['topics'] as $topic) {
            if (!is_string($topic)) {
                throw new InvalidArgumentException('Malformed hub message.');
            }
            $topics[] = $topic;
        }
        if ($topics === []) {
            throw new InvalidArgumentException('Malformed hub message.');
        }

        $type = $raw['type'] ?? null;
        $retry = $raw['retry'] ?? null;
        $deliveryId = $raw['delivery_id'] ?? null;

        return new self(
            $raw['id'],
            $topics,
            $raw['data'],
            $raw['private'],
            is_string($type) ? $type : null,
            is_int($retry) ? $retry : null,
            is_string($deliveryId) ? $deliveryId : null,
        );
    }

    public function toJson(): string
    {
        return json_encode([
            'id' => $this->id,
            'delivery_id' => $this->deliveryId,
            'topics' => $this->topics,
            'data' => $this->data,
            'private' => $this->private,
            'type' => $this->type,
            'retry' => $this->retry,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The update as one Server-Sent Events frame, data split into one "data:" field per line.
     */
    public function toServerSentEvent(): string
    {
        $frame = 'id: ' . self::singleLine($this->id) . "\n";
        if ($this->type !== null && $this->type !== '') {
            $frame .= 'event: ' . self::singleLine($this->type) . "\n";
        }
        if ($this->retry !== null) {
            $frame .= 'retry: ' . $this->retry . "\n";
        }

        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $this->data));

        return $frame . 'data: ' . implode("\ndata: ", $lines) . "\n\n";
    }

    private static function singleLine(string $value): string
    {
        return str_replace(["\r", "\n"], '', $value);
    }
}
