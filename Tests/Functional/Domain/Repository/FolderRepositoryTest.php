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

namespace Causal\FalProtect\Tests\Functional\Domain\Repository;

use Causal\FalProtect\Domain\Repository\FolderRepository;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Resource\FolderInterface;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for class \Causal\FalProtect\Domain\Repository\FolderRepository.
 */
class FolderRepositoryTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['causal/fal-protect'];

    private FolderRepository $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['EXEC_TIME'] = 1700000000;
        $this->subject = $this->get(FolderRepository::class);
    }

    private function createFolder(string $identifier, int $storageUid = 1): FolderInterface
    {
        $storage = self::createStub(ResourceStorage::class);
        $storage->method('getUid')->willReturn($storageUid);
        $folder = self::createStub(FolderInterface::class);
        $folder->method('getStorage')->willReturn($storage);
        $folder->method('getIdentifier')->willReturn($identifier);
        $folder->method('getHashedIdentifier')->willReturn(sha1($identifier));
        return $folder;
    }

    #[Test]
    public function unknownFolderIsNotFound(): void
    {
        self::assertNull($this->subject->findOneByObject($this->createFolder('/unknown/'), false));
    }

    #[Test]
    public function recordIsCreatedOnDemandOnlyOnce(): void
    {
        $folder = $this->createFolder('/docs/');

        $created = $this->subject->findOneByObject($folder);
        $found = $this->subject->findOneByObject($folder, false);

        self::assertNotNull($found);
        self::assertSame($created['uid'], (int)$found['uid']);
        self::assertSame('/docs/', $found['identifier']);
        self::assertSame(sha1('/docs/'), $found['identifier_hash']);
        self::assertEmpty($found['fe_groups']);
        self::assertSame(1, $this->getConnectionPool()->getConnectionForTable('tx_falprotect_folder')->count('*', 'tx_falprotect_folder', []));
    }

    #[Test]
    public function recordsAreSeparatedByStorage(): void
    {
        $this->subject->createFolderRecord(1, '/docs/', sha1('/docs/'), '1,2');

        self::assertNull($this->subject->findOneByStorageAndHashedIdentifier(2, sha1('/docs/')));
        $record = $this->subject->findOneByStorageAndHashedIdentifier(1, sha1('/docs/'));
        self::assertSame('1,2', $record['fe_groups']);
    }

    #[Test]
    public function restrictionsCanBeUpdatedAndDeleted(): void
    {
        $folder = $this->createFolder('/docs/');
        $record = $this->subject->findOneByObject($folder);

        $this->subject->updateRestrictionsRecord($record['uid'], ['fe_groups' => '3']);
        self::assertSame('3', $this->subject->findOneByObject($folder, false)['fe_groups']);

        $this->subject->deleteRestrictionsRecord(1, sha1('/docs/'));
        self::assertNull($this->subject->findOneByObject($folder, false));
    }
}
