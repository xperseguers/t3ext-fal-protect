<?php

declare(strict_types=1);

namespace Causal\FalProtect\Stream;

use TYPO3\CMS\Core\Http\SelfEmittableLazyOpenStream;

readonly class FileStream extends SelfEmittableLazyOpenStream
{
    use EmitsFileRangesTrait;
}
