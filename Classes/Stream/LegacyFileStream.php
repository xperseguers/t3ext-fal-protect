<?php

declare(strict_types=1);

namespace Causal\FalProtect\Stream;

use TYPO3\CMS\Core\Http\SelfEmittableLazyOpenStream;

class LegacyFileStream extends SelfEmittableLazyOpenStream
{
    use EmitsFileRangesTrait;
}
