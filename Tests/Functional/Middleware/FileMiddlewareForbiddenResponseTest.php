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

namespace Causal\FalProtect\Tests\Functional\Middleware;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for class \Causal\FalProtect\Middleware\FileMiddleware
 * when configured to answer with "403 Forbidden".
 */
class FileMiddlewareForbiddenResponseTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['causal/fal-protect'];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'fal_protect' => [
                'return_403' => '1',
            ],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $siteDirectory = Environment::getConfigPath() . '/sites/test';
        GeneralUtility::mkdir_deep($siteDirectory);
        copy(__DIR__ . '/../Fixtures/sites/test/config.yaml', $siteDirectory . '/config.yaml');

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/root_page.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/storage.csv');
        $this->setUpFrontendRootPage(1, ['EXT:fal_protect/Tests/Functional/Fixtures/page.typoscript']);
    }

    #[Test]
    public function protectedFileIsForbiddenForAnonymousVisitors(): void
    {
        $directory = Environment::getPublicPath() . '/fileadmin';
        GeneralUtility::mkdir_deep($directory);
        file_put_contents($directory . '/private.txt', 'secret content');
        $file = $this->get(StorageRepository::class)->findByUid(1)->getFile('/private.txt');
        $this->getConnectionPool()
            ->getConnectionForTable('sys_file_metadata')
            ->update('sys_file_metadata', ['fe_groups' => '1'], ['file' => $file->getUid()]);

        $response = $this->executeFrontendSubRequest(new InternalRequest('https://example.com/fileadmin/private.txt'));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('secret content', (string)$response->getBody());
    }
}
