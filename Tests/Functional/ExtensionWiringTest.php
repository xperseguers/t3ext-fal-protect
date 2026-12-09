<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Causal\FalProtect\Tests\Functional;

use Causal\FalProtect\Domain\Repository\FolderRepository;
use Causal\FalProtect\Hooks\DataHandler;
use Causal\FalProtect\LinkHandling\ProtectedFileLinkHandler;
use Causal\FalProtect\Middleware\FileMiddleware;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\MiddlewareStackResolver;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases checking the wiring of the extension within TYPO3.
 */
class ExtensionWiringTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['causal/fal-protect'];

    #[Test]
    public function fileMiddlewareRunsBeforeTheRedirectResolverAndAfterAuthentication(): void
    {
        $resolved = $this->get(MiddlewareStackResolver::class)->resolve('frontend');
        // The stack is resolved from the innermost middleware (closest to the request handler) outwards
        $stack = array_keys($resolved instanceof \ArrayObject ? $resolved->getArrayCopy() : $resolved);

        $authentication = array_search('typo3/cms-frontend/authentication', $stack, true);
        $site = array_search('typo3/cms-frontend/site', $stack, true);
        $fetchFile = array_search('causal/fal-protect/fetch-file', $stack, true);
        $redirectResolver = array_search('typo3/cms-frontend/base-redirect-resolver', $stack, true);

        self::assertNotFalse($fetchFile, 'The middleware is not registered in the frontend stack');
        // Outermost middlewares come last: it must run after authentication and site resolution...
        self::assertLessThan($authentication, $fetchFile);
        self::assertLessThan($site, $fetchFile);
        // ...but before the base redirect resolver
        self::assertGreaterThan($redirectResolver, $fetchFile);
    }

    #[Test]
    public function servicesCanBeAutowired(): void
    {
        self::assertInstanceOf(FileMiddleware::class, $this->get(FileMiddleware::class));
        self::assertInstanceOf(FolderRepository::class, $this->get(FolderRepository::class));
    }

    #[Test]
    public function hooksAndHandlersAreRegistered(): void
    {
        self::assertSame(
            ProtectedFileLinkHandler::class,
            $GLOBALS['TYPO3_CONF_VARS']['SYS']['linkHandler']['file']
        );
        self::assertContains(
            DataHandler::class,
            $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']
        );
    }
}
