<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Messenger\MongoDb;

use Ibexa\Bundle\Messenger\MongoDb\Collections;
use Ibexa\Bundle\Messenger\MongoDb\Transport;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

#[CoversClass(Transport::class)]
#[CoversClass(Collections::class)]
final class TransportTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $url = getenv('MONGODB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }
        $this->connection = new Connection(ConnectionSettings::fromUrl($url));
        $this->connection->runOutsideTransaction(['dropDatabase' => 1]);
        $definitions = new CollectionDefinitions((new Collections())->getCollections());
        self::assertSame([], (new SchemaInstaller($this->connection, $definitions))->install());
    }

    public function testMessagesComeOnceAndInOrder(): void
    {
        $transport = $this->createTransport();
        $transport->send($this->createMessage('first'));
        $transport->send($this->createMessage('second'));
        self::assertSame(2, $transport->getMessageCount());

        $first = $this->receive($transport);
        $second = $this->receive($transport);
        self::assertSame(['first', 'second'], [$this->getText($first), $this->getText($second)]);
        self::assertSame([], [...$transport->get()]);

        $transport->ack($first);
        $transport->reject($second);
        self::assertSame(0, $this->connection->count(Collections::MESSAGES));
    }

    public function testSeveralMessagesAreTakenAtOnce(): void
    {
        $transport = $this->createTransport();
        foreach (['a', 'b', 'c'] as $text) {
            $transport->send($this->createMessage($text));
        }

        self::assertCount(2, [...$transport->get(2)]);
        self::assertCount(1, [...$transport->get(2)]);
    }

    public function testADelayedMessageWaits(): void
    {
        $transport = $this->createTransport();
        $transport->send($this->createMessage('later')->with(new DelayStamp(60000)));

        self::assertSame([], [...$transport->get()]);
        self::assertSame(0, $transport->getMessageCount());
    }

    public function testAMessageOfALostWorkerComesAgain(): void
    {
        $transport = $this->createTransport();
        $transport->send($this->createMessage('again'));
        $this->receive($transport);
        self::assertSame([], [...$transport->get()]);

        $this->connection->update(Collections::MESSAGES, [], ['$set' => ['delivered_at' => 1]]);
        self::assertSame('again', $this->getText($this->receive($transport)));
    }

    public function testQueuesAreSeparate(): void
    {
        $sent = $this->createTransport()->send($this->createMessage('mine'));
        $id = $sent->last(TransportMessageIdStamp::class)?->getId();

        self::assertSame([], [...$this->createTransport('other')->get()]);
        self::assertNull($this->createTransport('other')->find($id));
        $found = $this->createTransport()->find($id);
        self::assertNotNull($found);
        self::assertSame('mine', $this->getText($found));
    }

    public function testAMessageBelongsToTheTransaction(): void
    {
        $transport = $this->createTransport();
        $this->connection->beginTransaction();
        $transport->send($this->createMessage('dropped'));
        $this->connection->rollBack();

        self::assertSame([], [...$transport->get()]);
    }

    private function createTransport(string $queue = 'default'): Transport
    {
        return new Transport($this->connection, new IdGenerator($this->connection), new PhpSerializer(), $queue, 3600);
    }

    private function createMessage(string $text): Envelope
    {
        $message = new stdClass();
        $message->text = $text;

        return new Envelope($message);
    }

    private function receive(Transport $transport): Envelope
    {
        $envelopes = [...$transport->get()];
        self::assertCount(1, $envelopes);

        return $envelopes[0];
    }

    private function getText(Envelope $envelope): string
    {
        $message = $envelope->getMessage();
        self::assertInstanceOf(stdClass::class, $message);

        $text = $message->text;
        self::assertIsString($text);

        return $text;
    }
}
