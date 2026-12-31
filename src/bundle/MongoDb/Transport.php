<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Messenger\MongoDb;

use Closure;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\Exception\MongoDbException;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Keeps messages in MongoDB the way the Doctrine transport keeps them in a table.
 *
 * A message that is sent inside a transaction of the repository is there when the transaction is committed.
 *
 * @internal
 */
final readonly class Transport implements
    TransportInterface,
    ListableReceiverInterface,
    MessageCountAwareInterface,
    KeepaliveReceiverInterface
{
    public function __construct(
        private Connection $connection,
        private IdGenerator $idGenerator,
        private SerializerInterface $serializer,
        private string $queueName,
        private int $redeliverTimeout
    ) {}

    public function send(Envelope $envelope): Envelope
    {
        $encoded = $this->serializer->encode($envelope);
        $now = $this->getTime();
        $id = $this->guard(function () use ($encoded, $envelope, $now): int {
            $id = $this->idGenerator->next(Collections::MESSAGES);
            $this->connection->insert(Collections::MESSAGES, [
                'id' => $id,
                'body' => $encoded['body'],
                'headers' => json_encode($encoded['headers'] ?? [], JSON_THROW_ON_ERROR),
                'queue_name' => $this->queueName,
                'created_at' => $now,
                'available_at' => $now + ($envelope->last(DelayStamp::class)?->getDelay() ?? 0),
                'delivered_at' => null,
            ]);

            return $id;
        });

        return $envelope->with(new TransportMessageIdStamp($id));
    }

    /**
     * @return list<Envelope>
     */
    public function get(int $fetchSize = 1): iterable
    {
        $envelopes = [];
        for ($i = 0; $i < max(1, $fetchSize); ++$i) {
            $message = $this->guard(fn (): ?array => $this->takeNext());
            if ($message === null) {
                break;
            }
            $envelopes[] = $this->createEnvelope($message);
        }

        return $envelopes;
    }

    public function ack(Envelope $envelope): void
    {
        $this->remove($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->remove($envelope);
    }

    public function keepalive(
        Envelope $envelope,
        ?int $seconds = null
    ): void {
        if ($seconds !== null && $this->redeliverTimeout < $seconds) {
            throw new TransportException(sprintf(
                'The redeliver_timeout of the queue (%d s) is shorter than the interval of the keepalive (%d s).',
                $this->redeliverTimeout,
                $seconds
            ));
        }
        $this->guard(fn (): int => $this->connection->update(
            Collections::MESSAGES,
            ['id' => $this->getReceivedId($envelope)],
            ['$set' => ['delivered_at' => $this->getTime()]]
        ));
    }

    public function getMessageCount(): int
    {
        return $this->guard(
            fn (): int => $this->connection->count(Collections::MESSAGES, $this->getFilterOfAvailable($this->getTime()))
        );
    }

    /**
     * @return iterable<Envelope>
     */
    public function all(?int $limit = null): iterable
    {
        $options = ['sort' => ['available_at' => 1, 'id' => 1]] + ($limit === null ? [] : ['limit' => $limit]);
        $messages = $this->guard(fn (): array => $this->connection->find(
            Collections::MESSAGES,
            $this->getFilterOfAvailable($this->getTime()),
            $options
        ));
        foreach ($messages as $message) {
            yield $this->createEnvelope($message);
        }
    }

    public function find(mixed $id): ?Envelope
    {
        if (!is_numeric($id)) {
            return null;
        }
        $message = $this->guard(fn (): ?array => $this->connection->findOne(
            Collections::MESSAGES,
            ['id' => (int)$id, 'queue_name' => $this->queueName]
        ));

        return $message === null ? null : $this->createEnvelope($message);
    }

    /**
     * Finding and marking is one step on the server, so two workers never get the same message.
     *
     * @return array<mixed>|null
     */
    private function takeNext(): ?array
    {
        $now = $this->getTime();
        $result = $this->connection->runOutsideTransaction([
            'findAndModify' => Collections::MESSAGES,
            'query' => $this->getFilterOfAvailable($now),
            'sort' => ['available_at' => 1, 'id' => 1],
            'update' => ['$set' => ['delivered_at' => $now]],
            'writeConcern' => ['w' => 'majority'],
        ]);
        $message = $result[0]['value'] ?? null;

        return is_array($message) ? $message : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilterOfAvailable(int $now): array
    {
        return [
            'queue_name' => $this->queueName,
            'available_at' => ['$lte' => $now],
            '$or' => [
                ['delivered_at' => null],
                // The worker that took it is gone
                ['delivered_at' => ['$lt' => $now - $this->redeliverTimeout * 1000]],
            ],
        ];
    }

    private function remove(Envelope $envelope): void
    {
        $this->guard(
            fn (): int => $this->connection->delete(Collections::MESSAGES, ['id' => $this->getReceivedId($envelope)])
        );
    }

    /**
     * @param array<mixed> $message
     */
    private function createEnvelope(array $message): Envelope
    {
        $id = $message['id'] ?? null;
        $body = $message['body'] ?? null;
        $headers = $message['headers'] ?? null;
        if (!is_int($id) || !is_string($body) || !is_string($headers)) {
            throw new TransportException('The queue contains a message without a valid id, body or headers.');
        }
        $encoded = ['body' => $body, 'headers' => $this->decodeHeaders($headers)];
        $stamps = [new ReceivedStamp($id), new TransportMessageIdStamp($id)];

        try {
            return $this->serializer->decode($encoded)->withoutAll(TransportMessageIdStamp::class)->with(...$stamps);
        } catch (MessageDecodingFailedException $e) {
            return MessageDecodingFailedException::wrap($encoded, $e->getMessage(), $e->getCode(), $e)->with(...$stamps);
        }
    }

    /**
     * @return array<string, string>
     */
    private function decodeHeaders(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new TransportException('The headers of a message in the queue are not a list of names and values.');
        }
        $headers = [];
        foreach ($decoded as $name => $value) {
            if (!is_scalar($value)) {
                throw new TransportException(sprintf('The header "%s" of a message in the queue has no text.', $name));
            }
            $headers[(string)$name] = (string)$value;
        }

        return $headers;
    }

    private function getReceivedId(Envelope $envelope): int
    {
        return $envelope->last(ReceivedStamp::class)?->getId()
            ?? throw new LogicException('The message was not received from this queue.');
    }

    private function getTime(): int
    {
        return (int)(microtime(true) * 1000);
    }

    /**
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     */
    private function guard(Closure $call): mixed
    {
        try {
            return $call();
        } catch (MongoDbException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }
}
