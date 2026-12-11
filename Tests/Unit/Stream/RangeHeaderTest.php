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

namespace Causal\FalProtect\Tests\Unit\Stream;

use Causal\FalProtect\Stream\RangeHeader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class RangeHeaderTest extends UnitTestCase
{
    public static function rangeProvider(): \Generator
    {
        yield 'first bytes' => ['bytes=0-99', 1000, [0, 99]];
        yield 'middle' => ['bytes=100-199', 1000, [100, 199]];
        yield 'open ended' => ['bytes=900-', 1000, [900, 999]];
        yield 'end beyond size is clamped' => ['bytes=900-5000', 1000, [900, 999]];
        yield 'suffix' => ['bytes=-50', 1000, [950, 999]];
        yield 'suffix larger than file' => ['bytes=-5000', 1000, [0, 999]];
        yield 'unit is case-insensitive' => ['Bytes=0-0', 1000, [0, 0]];
        yield 'start beyond size' => ['bytes=1000-1010', 1000, false];
        yield 'empty suffix' => ['bytes=-0', 1000, false];
        yield 'any range on empty file' => ['bytes=0-', 0, false];
        yield 'multiple ranges are ignored' => ['bytes=0-9,20-29', 1000, null];
        yield 'unknown unit is ignored' => ['items=0-9', 1000, null];
        yield 'inverted range is ignored' => ['bytes=10-5', 1000, null];
        yield 'garbage is ignored' => ['bytes=abc', 1000, null];
        yield 'missing both positions is ignored' => ['bytes=-', 1000, null];
    }

    /**
     * @param array{int, int}|false|null $expected
     */
    #[Test]
    #[DataProvider('rangeProvider')]
    public function resolvesRange(string $header, int $size, array|false|null $expected): void
    {
        self::assertSame($expected, RangeHeader::resolve($header, $size));
    }
}
