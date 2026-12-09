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

namespace Causal\FalProtect\Tests\Unit\Event;

use Causal\FalProtect\Event\SecurityCheckEvent;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Unit test cases for class \Causal\FalProtect\Event\SecurityCheckEvent.
 */
class SecurityCheckEventTest extends UnitTestCase
{
    #[Test]
    public function constructorArgumentsAreExposed(): void
    {
        $file = self::createStub(FileInterface::class);
        $subject = new SecurityCheckEvent($file, true);

        self::assertSame($file, $subject->getFile());
        self::assertTrue($subject->isAccessible());
    }

    #[Test]
    public function accessibilityCanBeOverridden(): void
    {
        $subject = new SecurityCheckEvent(self::createStub(FileInterface::class), true);

        self::assertSame($subject, $subject->setAccessible(false));
        self::assertFalse($subject->isAccessible());
    }
}
