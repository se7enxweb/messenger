<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Messenger\MongoDb;

use Doctrine\DBAL\Connection;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use LogicException;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\MongoDbStore;

/**
 * @internal
 */
final class LockStoreFactory
{
    /**
     * The store has a connection of its own, so a lock is visible at once, also inside a transaction.
     */
    public static function create(Connection $connection): PersistingStoreInterface
    {
        $url = MongoDbDriver::getUrl($connection) ?? throw new LogicException('The database is not one of MongoDB');

        return new MongoDbStore($url, [
            'database' => ConnectionSettings::fromUrl($url)->getDatabase(),
            'collection' => Collections::LOCKS,
        ]);
    }
}
