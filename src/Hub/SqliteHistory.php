<?php

declare(strict_types=1);

namespace SwooleBundle\Mercure\Hub;

use PDO;
use Throwable;

/** Open connections after fork and keep each operation independent of other request coroutines. */
final readonly class SqliteHistory
{
    public function __construct(private string $path, private int $capacity) {}

    public function append(Message $message): void
    {
        $db = $this->connect();
        $db->beginTransaction();
        try {
            $db->prepare('INSERT INTO updates(event_id, payload) VALUES (?, ?)')->execute([$message->id, $message->toJson()]);
            $db->exec('DELETE FROM updates WHERE seq <= (SELECT MAX(seq) FROM updates) - ' . $this->capacity);
            $db->commit();
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /** @return list<Message>|null */
    public function since(string $id): ?array
    {
        $stmt = $this->connect()->prepare('SELECT payload FROM updates WHERE seq >= (SELECT MAX(seq) FROM updates WHERE event_id = ?) ORDER BY seq');
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() === false) {
            return null;
        }
        $messages = [];
        while (is_string($payload = $stmt->fetchColumn())) {
            $messages[] = Message::fromJson($payload);
        }

        return $messages;
    }

    public function lastId(): ?string
    {
        $stmt = $this->connect()->prepare('SELECT event_id FROM updates ORDER BY seq DESC LIMIT 1');
        $stmt->execute();
        $id = $stmt->fetchColumn();

        return is_string($id) ? $id : null;
    }

    private function connect(): PDO
    {
        $db = new PDO('sqlite:' . $this->path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2]);
        $db->exec('CREATE TABLE IF NOT EXISTS updates (seq INTEGER PRIMARY KEY AUTOINCREMENT, event_id TEXT NOT NULL, payload TEXT NOT NULL)');

        return $db;
    }
}
