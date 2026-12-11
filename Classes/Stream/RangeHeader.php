<?php

declare(strict_types=1);

namespace Causal\FalProtect\Stream;

/**
 * Resolves the value of an HTTP "Range" request header against a file size.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110#name-range-requests
 */
final class RangeHeader
{
    /**
     * @return array{int, int}|false|null Inclusive first and last byte position to deliver,
     *                                    false if the range cannot be satisfied (416) or
     *                                    null if the header must be ignored (deliver the whole file)
     */
    public static function resolve(string $header, int $size): array|false|null
    {
        // Only a single "bytes" range is supported. Anything else (other units, multiple
        // ranges, invalid syntax) is ignored, which RFC 9110 explicitly allows.
        if (preg_match('/^bytes=(\d*)-(\d*)$/i', trim($header), $matches) !== 1) {
            return null;
        }
        [, $first, $last] = $matches;

        if ($first === '' && $last === '') {
            return null;
        }
        if ($size <= 0) {
            return false;
        }

        if ($first === '') {
            // Suffix range: the last N bytes
            $length = (int)$last;
            if ($length === 0) {
                return false;
            }
            return [max(0, $size - $length), $size - 1];
        }

        $start = (int)$first;
        if ($last !== '' && (int)$last < $start) {
            // Invalid syntax
            return null;
        }
        if ($start >= $size) {
            return false;
        }
        $end = $last === '' ? $size - 1 : min((int)$last, $size - 1);

        return [$start, $end];
    }
}
