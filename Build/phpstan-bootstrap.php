<?php

declare(strict_types=1);

// Constants defined by the TYPO3 bootstrap, unknown to PHPStan
defined('LF') || define('LF', "\n");
defined('CRLF') || define('CRLF', "\r\n");

// LegacyFileStream extends a class that is readonly as of TYPO3 v14 and cannot be
// loaded there (fatal error). It is only used with older TYPO3 versions, so let
// PHPStan see a compatible class instead.
if ((new ReflectionClass(\TYPO3\CMS\Core\Http\SelfEmittableLazyOpenStream::class))->isReadOnly()) {
    class_alias(\Causal\FalProtect\Stream\FileStream::class, \Causal\FalProtect\Stream\LegacyFileStream::class);
}
