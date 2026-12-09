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

namespace Causal\FalProtect\Tests\Unit\Middleware;

use Causal\FalProtect\Middleware\FileMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Unit test cases for the resolution of the requested file by
 * \Causal\FalProtect\Middleware\FileMiddleware.
 */
class FileMiddlewareTargetTest extends UnitTestCase
{
    /**
     * @return array<string, array{string, string|null, string}>
     */
    public static function targetProvider(): array
    {
        return [
            'root installation' => ['/fileadmin/test.pdf', '/', '/fileadmin/test.pdf'],
            'no normalized params' => ['/fileadmin/test.pdf', null, '/fileadmin/test.pdf'],
            'subdirectory installation' => ['/abc/fileadmin/test.pdf', '/abc/', '/fileadmin/test.pdf'],
            'subdirectory root' => ['/abc/', '/abc/', '/'],
            'subdirectory root without slash' => ['/abc', '/abc/', '/'],
            'encoded file name' => ['/abc/fileadmin/s%C3%A4.png', '/abc/', '/fileadmin/s' . "\u{E4}" . '.png'],
            'path outside of subdirectory' => ['/other/fileadmin/test.pdf', '/abc/', '/other/fileadmin/test.pdf'],
            'similar prefix' => ['/abcd/fileadmin/test.pdf', '/abc/', '/abcd/fileadmin/test.pdf'],
        ];
    }

    #[Test]
    #[DataProvider('targetProvider')]
    public function targetIsRelativeToTheTypo3Root(string $path, ?string $sitePath, string $expected): void
    {
        $request = new ServerRequest('https://example.com' . $path);
        if ($sitePath !== null) {
            $normalizedParams = self::createStub(NormalizedParams::class);
            $normalizedParams->method('getSitePath')->willReturn($sitePath);
            $request = $request->withAttribute('normalizedParams', $normalizedParams);
        }

        $subject = (new \ReflectionClass(FileMiddleware::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(FileMiddleware::class, 'getTarget');

        self::assertSame($expected, $method->invoke($subject, $request));
    }
}
