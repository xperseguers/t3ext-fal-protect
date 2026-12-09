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

namespace Causal\FalProtect\Tests\Unit\Utility;

use Causal\FalProtect\Domain\Repository\FolderRepository;
use Causal\FalProtect\Utility\AccessSecurity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Unit test cases for class \Causal\FalProtect\Utility\AccessSecurity.
 */
class AccessSecurityTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['SIM_ACCESS_TIME'] = 1000;
    }

    /**
     * @param int[] $groupIds
     */
    private function setFrontendUserGroups(array $groupIds): void
    {
        $context = new Context();
        $context->setAspect('frontend.user', new UserAspect(null, $groupIds));
        GeneralUtility::setSingletonInstance(Context::class, $context);
    }

    /**
     * @param array<string, array<string, mixed>|null> $recordsByIdentifier
     */
    private function setFolderRecords(array $recordsByIdentifier): void
    {
        $repository = self::createStub(FolderRepository::class);
        $repository->method('findOneByObject')->willReturnCallback(
            static fn($folder) => $recordsByIdentifier[$folder->getIdentifier()] ?? null
        );
        GeneralUtility::setSingletonInstance(FolderRepository::class, $repository);
    }

    private function createFolder(string $identifier, ?Folder $parent = null, string $role = Folder::ROLE_DEFAULT): Folder
    {
        $folder = self::createStub(Folder::class);
        $folder->method('getIdentifier')->willReturn($identifier);
        $folder->method('getRole')->willReturn($role);
        if ($parent !== null) {
            $folder->method('getParentFolder')->willReturn($parent);
        }
        return $folder;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function createFile(Folder $parent, array $properties): FileInterface
    {
        $file = self::createStub(FileInterface::class);
        $file->method('getParentFolder')->willReturn($parent);
        $file->method('hasProperty')->willReturnCallback(static fn(string $name) => array_key_exists($name, $properties));
        $file->method('getProperty')->willReturnCallback(static fn(string $name) => $properties[$name] ?? null);
        return $file;
    }

    #[Test]
    public function folderWithoutRestrictionIsAccessible(): void
    {
        $this->setFrontendUserGroups([]);
        $this->setFolderRecords([]);
        $folder = $this->createFolder('/public/', $this->createFolder('/'));

        self::assertTrue(AccessSecurity::isFolderAccessible($folder));
    }

    #[Test]
    public function folderRestrictedToOtherGroupIsNotAccessible(): void
    {
        $this->setFrontendUserGroups([1]);
        $this->setFolderRecords(['/private/' => ['fe_groups' => '2,3']]);
        $folder = $this->createFolder('/private/', $this->createFolder('/'));

        self::assertFalse(AccessSecurity::isFolderAccessible($folder));
    }

    #[Test]
    public function folderRestrictedToMatchingGroupIsAccessible(): void
    {
        $this->setFrontendUserGroups([3]);
        $this->setFolderRecords(['/private/' => ['fe_groups' => '2,3']]);
        $folder = $this->createFolder('/private/', $this->createFolder('/'));

        self::assertTrue(AccessSecurity::isFolderAccessible($folder));
    }

    #[Test]
    public function restrictionOfAParentFolderIsInherited(): void
    {
        $this->setFrontendUserGroups([1]);
        $this->setFolderRecords(['/private/' => ['fe_groups' => '2']]);
        $parent = $this->createFolder('/private/', $this->createFolder('/'));
        $folder = $this->createFolder('/private/sub/', $parent);

        self::assertFalse(AccessSecurity::isFolderAccessible($folder));
    }

    #[Test]
    #[DataProvider('technicalRoles')]
    public function recyclerAndTemporaryFoldersAreNeverAccessible(string $role): void
    {
        $this->setFrontendUserGroups([1]);
        $this->setFolderRecords([]);
        $folder = $this->createFolder('/_recycler_/', $this->createFolder('/'), $role);

        self::assertFalse(AccessSecurity::isFolderAccessible($folder));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function technicalRoles(): array
    {
        return [
            'recycler' => [Folder::ROLE_RECYCLER],
            'temporary' => [Folder::ROLE_TEMPORARY],
        ];
    }

    #[Test]
    public function fileWithoutRestrictionIsAccessible(): void
    {
        $this->setFrontendUserGroups([]);
        $this->setFolderRecords([]);
        $file = $this->createFile(
            $this->createFolder('/public/', $this->createFolder('/')),
            ['starttime' => 0, 'endtime' => 0, 'fe_groups' => '']
        );

        self::assertTrue(AccessSecurity::isFileAccessible($file));
    }

    #[Test]
    public function invisibleFileIsNotAccessible(): void
    {
        $this->setFrontendUserGroups([]);
        $this->setFolderRecords([]);
        $file = $this->createFile(
            $this->createFolder('/public/', $this->createFolder('/')),
            ['visible' => 0, 'starttime' => 0, 'endtime' => 0, 'fe_groups' => '']
        );

        self::assertFalse(AccessSecurity::isFileAccessible($file));
    }

    #[Test]
    #[DataProvider('publicationDates')]
    public function publicationDatesAreEnforced(int $start, int $end, bool $expected): void
    {
        $this->setFrontendUserGroups([]);
        $this->setFolderRecords([]);
        $file = $this->createFile(
            $this->createFolder('/public/', $this->createFolder('/')),
            ['starttime' => $start, 'endtime' => $end, 'fe_groups' => '']
        );

        self::assertSame($expected, AccessSecurity::isFileAccessible($file));
    }

    /**
     * @return array<string, array{int, int, bool}>
     */
    public static function publicationDates(): array
    {
        // Simulated access time is 1000
        return [
            'not yet published' => [2000, 0, false],
            'already expired' => [0, 500, false],
            'currently published' => [500, 2000, true],
        ];
    }

    #[Test]
    public function fileRestrictedToOtherGroupIsNotAccessible(): void
    {
        $this->setFrontendUserGroups([1]);
        $this->setFolderRecords([]);
        $file = $this->createFile(
            $this->createFolder('/public/', $this->createFolder('/')),
            ['starttime' => 0, 'endtime' => 0, 'fe_groups' => '5,6']
        );

        self::assertFalse(AccessSecurity::isFileAccessible($file));
    }

    #[Test]
    public function fileRestrictedToMatchingGroupIsAccessibleAndNotCacheable(): void
    {
        $this->setFrontendUserGroups([6]);
        $this->setFolderRecords([]);
        $file = $this->createFile(
            $this->createFolder('/public/', $this->createFolder('/')),
            ['starttime' => 0, 'endtime' => 0, 'fe_groups' => '5,6']
        );
        $maxAge = 3600;

        self::assertTrue(AccessSecurity::isFileAccessible($file, $maxAge));
        self::assertSame(0, $maxAge);
    }

    #[Test]
    public function fileInRestrictedFolderIsNotAccessible(): void
    {
        $this->setFrontendUserGroups([1]);
        $this->setFolderRecords(['/private/' => ['fe_groups' => '2']]);
        $file = $this->createFile(
            $this->createFolder('/private/', $this->createFolder('/')),
            ['starttime' => 0, 'endtime' => 0, 'fe_groups' => '']
        );

        self::assertFalse(AccessSecurity::isFileAccessible($file));
    }
}
