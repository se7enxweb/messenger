<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Messenger\MongoDb;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ConnectionRegistry;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Takes the place of the factory of the Doctrine transport and serves the connections whose database is MongoDB.
 *
 * @implements \Symfony\Component\Messenger\Transport\TransportFactoryInterface<\Symfony\Component\Messenger\Transport\TransportInterface>
 *
 * @internal
 */
final readonly class TransportFactory implements TransportFactoryInterface
{
    /**
     * @param TransportFactoryInterface<TransportInterface> $doctrineFactory
     */
    public function __construct(
        private TransportFactoryInterface $doctrineFactory,
        private ConnectionRegistry $registry,
        private ConnectionProvider $connectionProvider
    ) {}

    /**
     * @param array<mixed> $options
     */
    public function createTransport(
        #[SensitiveParameter]
        string $dsn,
        #[SensitiveParameter]
        array $options,
        SerializerInterface $serializer
    ): TransportInterface {
        $parts = parse_url($dsn);
        $name = is_array($parts) ? ($parts['host'] ?? null) : null;
        if ($name === null) {
            throw new TransportException('The address of the message queue names no connection.');
        }
        try {
            $connection = $this->registry->getConnection($name);
        } catch (InvalidArgumentException $e) {
            throw new TransportException('Could not find the connection of the message queue.', 0, $e);
        }
        if (!$connection instanceof Connection || !ConnectionProvider::isMongoDb($connection)) {
            return $this->doctrineFactory->createTransport($dsn, $options, $serializer);
        }

        parse_str($parts['query'] ?? '', $query);
        $settings = $query + $options;
        $queueName = $settings['queue_name'] ?? 'default';
        $redeliverTimeout = $settings['redeliver_timeout'] ?? 3600;
        if (!is_scalar($queueName) || !is_numeric($redeliverTimeout)) {
            throw new TransportException('The message queue needs a text as queue_name and a number as redeliver_timeout.');
        }
        $mongoDb = $this->connectionProvider->getConnection($connection);

        return new Transport(
            $mongoDb,
            new IdGenerator($mongoDb),
            $serializer,
            (string)$queueName,
            (int)$redeliverTimeout
        );
    }

    /**
     * @param array<mixed> $options
     */
    public function supports(
        #[SensitiveParameter]
        string $dsn,
        #[SensitiveParameter]
        array $options
    ): bool {
        return $this->doctrineFactory->supports($dsn, $options);
    }
}
