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
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for class \Causal\FalProtect\Middleware\FileMiddleware,
 * requesting actual files through the frontend middleware stack.
 */
class FileMiddlewareTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['causal/fal-protect'];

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

    /**
     * Creates a file in the storage, indexes it and applies the given metadata.
     *
     * @param array<string, mixed> $metadata
     */
    private function createFile(string $name, array $metadata = [], string $content = 'secret content'): void
    {
        $path = Environment::getPublicPath() . '/fileadmin/' . $name;
        GeneralUtility::mkdir_deep(dirname($path));
        file_put_contents($path, $content);

        $file = $this->get(StorageRepository::class)->findByUid(1)->getFile('/' . $name);
        if ($metadata !== []) {
            $this->getConnectionPool()
                ->getConnectionForTable('sys_file_metadata')
                ->update('sys_file_metadata', $metadata, ['file' => $file->getUid()]);
        }
    }

    private function request(string $path, array $headers = []): ResponseInterface
    {
        $request = new InternalRequest('https://example.com' . $path);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        return $this->executeFrontendSubRequest($request);
    }

    #[Test]
    public function publicFileIsDelivered(): void
    {
        $this->createFile('public.txt');

        $response = $this->request('/fileadmin/public.txt');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('secret content', (string)$response->getBody());
        self::assertStringContainsString('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('max-age=14400', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString("script-src 'none'", $response->getHeaderLine('Content-Security-Policy'));
        self::assertNotSame('', $response->getHeaderLine('Last-Modified'));
    }

    #[Test]
    public function otherRequestsAreHandedOverToTheFrontend(): void
    {
        $response = $this->request('/');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Hello FAL Protect', (string)$response->getBody());
    }

    #[Test]
    public function fileRestrictedToFrontendUserGroupIsNotFoundForAnonymousVisitors(): void
    {
        $this->createFile('private.txt', ['fe_groups' => '1']);

        $response = $this->request('/fileadmin/private.txt');

        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString('secret content', (string)$response->getBody());
    }

    #[Test]
    public function invisibleFileIsNotFound(): void
    {
        $this->createFile('hidden.txt', ['visible' => 0]);

        self::assertSame(404, $this->request('/fileadmin/hidden.txt')->getStatusCode());
    }

    #[Test]
    public function expiredFileIsNotFound(): void
    {
        $this->createFile('expired.txt', ['endtime' => 1000]);

        self::assertSame(404, $this->request('/fileadmin/expired.txt')->getStatusCode());
    }

    #[Test]
    public function fileInRestrictedFolderIsNotFound(): void
    {
        $this->createFile('sub/inside.txt');
        $folder = $this->get(StorageRepository::class)->findByUid(1)->getFolder('/sub/');
        $this->getConnectionPool()->getConnectionForTable('tx_falprotect_folder')->insert('tx_falprotect_folder', [
            'pid' => 0,
            'storage' => 1,
            'identifier' => '/sub/',
            'identifier_hash' => $folder->getHashedIdentifier(),
            'fe_groups' => '1',
        ]);

        self::assertSame(404, $this->request('/fileadmin/sub/inside.txt')->getStatusCode());
    }

    #[Test]
    public function unchangedFileIsAnsweredWithNotModified(): void
    {
        $this->createFile('cached.txt');

        $response = $this->request('/fileadmin/cached.txt', [
            'If-Modified-Since' => gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT',
        ]);

        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', (string)$response->getBody());
    }

    #[Test]
    public function svgFilesGetAStricterContentSecurityPolicy(): void
    {
        $this->createFile('image.svg', [], '<svg xmlns="http://www.w3.org/2000/svg"/>');

        $response = $this->request('/fileadmin/image.svg');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('sandbox', $response->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString("style-src 'unsafe-inline'", $response->getHeaderLine('Content-Security-Policy'));
    }

    #[Test]
    public function forbiddenFileNamesAreNeverServed(): void
    {
        $this->createFile('script.php', [], '<?php echo "executed";');

        $response = $this->request('/fileadmin/script.php');

        self::assertNotSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('executed', (string)$response->getBody());
    }

    #[Test]
    public function htaccessFilesAreNeverServed(): void
    {
        $this->createFile('sub/.htaccess', [], 'Require all denied');

        $response = $this->request('/fileadmin/sub/.htaccess');

        self::assertNotSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('Require all denied', (string)$response->getBody());
    }
}
