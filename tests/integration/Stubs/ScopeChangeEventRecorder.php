<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Messenger\Stubs;

use Ibexa\Core\MVC\Symfony\Event\ScopeChangeEvent;
use Ibexa\Core\MVC\Symfony\MVCEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Records CONFIG_SCOPE_CHANGE events. Declared in the test container because adding
 * listeners to the compiled event dispatcher at runtime is deprecated since Symfony 8.2.
 */
final class ScopeChangeEventRecorder implements EventSubscriberInterface
{
    /** @var array<ScopeChangeEvent> */
    private array $events = [];

    public static function getSubscribedEvents(): array
    {
        return [
            MVCEvents::CONFIG_SCOPE_CHANGE => 'onScopeChange',
        ];
    }

    public function onScopeChange(ScopeChangeEvent $event): void
    {
        $this->events[] = $event;
    }

    public function reset(): void
    {
        $this->events = [];
    }

    /**
     * @return array<ScopeChangeEvent>
     */
    public function getEvents(): array
    {
        return $this->events;
    }
}
