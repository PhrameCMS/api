<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests;

use Composer\InstalledVersions;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PHPUnit\Framework\TestCase;

final class BootstrapTest extends TestCase
{
    public function testAutoloadingResolvesPackageAndDependencies(): void
    {
        self::assertTrue(class_exists(self::class));
        self::assertTrue(class_exists(Kernel::class));
        self::assertTrue(interface_exists(ModuleInterface::class));
        self::assertTrue(InstalledVersions::isInstalled('phramecms/routing'));
        self::assertTrue(InstalledVersions::isInstalled('phramecms/entity'));
        self::assertTrue(InstalledVersions::isInstalled('phramecms/config'));
        self::assertTrue(InstalledVersions::isInstalled('phramecms/user'));
    }
}
