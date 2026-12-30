<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Messenger\MongoDb;

use Ibexa\DoctrineSchema\MongoDb\CollectionProvider;

/**
 * The collection with the locks belongs to the lock store of Symfony, which creates what it needs itself.
 *
 * @internal
 */
final class Collections implements CollectionProvider
{
    public const string MESSAGES = 'ibexa_messenger_messages';
    public const string LOCKS = 'ibexa_messenger_lock_keys';

    /**
     * @return array<string, array{counter: string|null, fields: array<string, array{0: string, 1: mixed, 2?: bool}>, indexes: array<string, array{string[], bool}>}>
     */
    public function getCollections(): array
    {
        return [
            self::MESSAGES => [
                'counter' => 'id',
                'fields' => [
                    'id' => ['integer', null],
                    'body' => ['text', ''],
                    'headers' => ['text', ''],
                    'queue_name' => ['text', ''],
                    // Milliseconds since 1970
                    'created_at' => ['integer', 0],
                    'available_at' => ['integer', 0],
                    'delivered_at' => ['integer', null],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'ibexa_messenger_messages_queue' => [['queue_name', 'available_at', 'id'], false],
                ],
            ],
        ];
    }
}
