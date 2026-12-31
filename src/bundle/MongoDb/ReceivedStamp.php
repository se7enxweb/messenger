<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Messenger\MongoDb;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * @internal
 */
final readonly class ReceivedStamp implements NonSendableStampInterface
{
    public function __construct(private int $id) {}

    public function getId(): int
    {
        return $this->id;
    }
}
