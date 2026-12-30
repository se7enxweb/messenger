<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Ibexa\Contracts\Test\Core\Bootstrapper\Bootstrapper;
use Ibexa\Contracts\Test\Core\Bootstrapper\PurgeSearchIndexHook;
use Ibexa\Contracts\Test\Core\Bootstrapper\SchemaInstallPath;
use Ibexa\Contracts\Test\Core\IbexaTestKernel;
use Symfony\Component\HttpKernel\Kernel;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

chdir(dirname(__DIR__, 2));

// The Bootstrapper works with SQL. MongoDB gets its data when a kernel boots, see MongoDbTestKernel
if (str_starts_with((string)($_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL')), 'mongodb')) {
    // The container is built here and not in the first test, as with SQL
    /** @var class-string<Symfony\Component\HttpKernel\Kernel> $kernelClass */
    $kernelClass = (string)($_ENV['KERNEL_CLASS'] ?? getenv('KERNEL_CLASS'));
    $kernel = new $kernelClass('test', true);
    $kernel->boot();
    $kernel->shutdown();

    return;
}

$kernelClass = (static function (): string {
    if (!isset($_SERVER['KERNEL_CLASS']) && !isset($_ENV['KERNEL_CLASS'])) {
        throw new LogicException(
            'You must set the KERNEL_CLASS environment variable to the fully-qualified class name of your Kernel'
            . ' in phpunit.xml / phpunit.xml.dist.',
        );
    }

    $class = (string)($_ENV['KERNEL_CLASS'] ?? $_SERVER['KERNEL_CLASS']);
    if (!class_exists($class)) {
        throw new RuntimeException(sprintf(
            'Class "%s" doesn\'t exist or cannot be autoloaded.'
            . ' Check that the KERNEL_CLASS value in phpunit.xml matches the fully-qualified class name of your Kernel.',
            $class,
        ));
    }

    if (!is_a($class, IbexaTestKernel::class, true)) {
        throw new RuntimeException(sprintf('Class "%s" is not a "%s".', $class, Kernel::class));
    }

    return $class;
})();

$doctrineMigrationsEnabled = getenv('IBEXA_TEST_SCHEMA_BUILDER_EVENT_ENABLED') === '0';

(new Bootstrapper())->bootstrap($kernelClass, [
    PurgeSearchIndexHook::class => [PurgeSearchIndexHook::OPTION_PURGE_INDEX => true],
] + SchemaInstallPath::getBootstrapperOptions($doctrineMigrationsEnabled));
