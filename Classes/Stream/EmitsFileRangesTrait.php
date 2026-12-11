<?php

declare(strict_types=1);

namespace Causal\FalProtect\Stream;

/**
 * Streams a file to the client in small chunks, honoring a single HTTP byte range.
 */
trait EmitsFileRangesTrait
{
    /**
     * @see https://www.techstruggles.com/mp3-streaming-for-apple-iphone-with-php-readfile-file_get_contents-fail/
     */
    public function emit()
    {
        $size = (int)filesize($this->filename);
        $start = 0;
        $end = $size - 1;

        $range = isset($_SERVER['HTTP_RANGE'])
            ? RangeHeader::resolve((string)$_SERVER['HTTP_RANGE'], $size)
            : null;

        if ($range === false) {
            $this->sendStatus(416, 'Range Not Satisfiable');
            header('Content-Range: bytes */' . $size);
            return;
        }
        if ($range !== null) {
            [$start, $end] = $range;
            $this->sendStatus(206, 'Partial Content');
            header(sprintf('Content-Range: bytes %d-%d/%d', $start, $end, $size));
        }

        $fp = fopen($this->filename, 'rb');
        if ($fp === false) {
            return;
        }
        fseek($fp, $start);

        header('Content-Length: ' . ($end - $start + 1));
        header('Accept-Ranges: bytes');

        // Try to reset time limit for big files
        set_time_limit(0);

        // End output buffering to prevent that large files trigger PHP's memory limit
        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        // Start buffered download (chunks of 8K)
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($fp)) {
            $data = fread($fp, min(1024 * 8, $remaining));
            if ($data === false || $data === '') {
                break;
            }
            $remaining -= strlen($data);
            echo $data;

            // Free up memory, otherwise large files will trigger PHP's memory limit
            flush();
        }

        fclose($fp);
    }

    /**
     * The status line has to be replaced as a whole because TYPO3 already sent one
     * (a plain http_response_code() would not override it).
     */
    private function sendStatus(int $code, string $reason): void
    {
        $protocol = (string)($_SERVER['SERVER_PROTOCOL'] ?? '');
        if (!str_starts_with($protocol, 'HTTP/')) {
            $protocol = 'HTTP/1.1';
        }
        header(sprintf('%s %d %s', $protocol, $code, $reason), true, $code);
    }

    public function getFilename(): string
    {
        return $this->filename;
    }
}
