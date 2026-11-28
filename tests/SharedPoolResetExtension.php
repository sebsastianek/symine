<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Every test starts with an empty shared directory (APP_SHARE_DIR: the cache pools, see tests/bootstrap.php), like it starts
 * on a fresh database: the rate limiters (login throttling, HTTP Basic, 2FA codes, lost password, registration)
 * count the requests of 127.0.0.1, and the counts of a test must not reach the limits in a later one.
 */
final class SharedPoolResetExtension implements Extension, PreparationStartedSubscriber
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber($this);
    }

    public function notify(PreparationStarted $event): void
    {
        $share = $_SERVER['APP_SHARE_DIR'] ?? getenv('APP_SHARE_DIR');
        if (!\is_string($share) || '' === $share) {
            return;
        }
        $dir = (str_starts_with($share, '/') ? '' : \dirname(__DIR__).'/').$share;
        if (!is_dir($dir)) {
            return;
        }
        // the files only: the adapters create their directories once
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item->isFile()) {
                @unlink($item->getPathname());
            }
        }
    }
}
