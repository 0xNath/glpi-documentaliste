<?php

/**
 * -------------------------------------------------------------------------
 * Documentaliste plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * MIT License
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2026 by the Documentaliste plugin team.
 * @license   MIT https://opensource.org/licenses/mit-license.php
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Documentaliste\Extractor;

use RuntimeException;
use Safe\Exceptions\FilesystemException;
use Throwable;

use function Safe\base64_decode;
use function Safe\file_get_contents;
use function Safe\mb_convert_encoding;
use function Safe\preg_match;
use function Safe\preg_replace;
use function Safe\preg_replace_callback;
use function Safe\preg_split;

/**
 * Pure-PHP extractor for RFC 5322 email messages (`.eml` / `message/rfc822`).
 *
 * Parses headers (`Subject`, `From`, `To`, `Date`) and MIME bodies (`text/plain`,
 * `text/html`, nested `multipart/*`) with strict size and depth bounds.
 */
final class EmlExtractor implements ExtractorInterface
{
    private const MAX_READ = 2 * 1024 * 1024;

    private const MAX_MIME_DEPTH = 5;

    private const MAX_PARTS = 50;

    public function supports(string $mime, string $extension): bool
    {
        return $extension === 'eml' || $mime === 'message/rfc822';
    }

    public function extract(string $path, string $mime): ExtractedContent
    {
        try {
            $raw = file_get_contents($path, false, null, 0, self::MAX_READ);
        } catch (FilesystemException $filesystemException) {
            throw new RuntimeException('Unable to read EML file.', 0, $filesystemException);
        }

        [$headers, $body] = $this->splitMessage($raw);

        $header_lines = [];
        foreach (['subject', 'from', 'to', 'date'] as $name) {
            if (isset($headers[$name]) && $headers[$name] !== '') {
                $header_lines[] = ucfirst($name) . ': ' . $this->decodeHeader($headers[$name]);
            }
        }

        $attachments = 0;
        $parts_seen  = 0;
        $body_text   = $this->extractPartBody($headers, $body, 0, $attachments, $parts_seen);

        $chunks = [];
        if ($header_lines !== []) {
            $chunks[] = implode("\n", $header_lines);
        }

        if ($body_text !== '') {
            $chunks[] = $body_text;
        }

        $text = TextNormalizer::normalize(implode("\n\n", $chunks));

        return new ExtractedContent(
            kind: ExtractedContent::KIND_EMAIL,
            text: $text,
            metadata: ['attachments' => $attachments],
            mime: $mime !== '' ? $mime : 'message/rfc822',
        );
    }

    /**
     * Split a raw MIME message/part into normalized lowercase headers and raw body.
     *
     * @return array{array<string, string>, string}
     */
    private function splitMessage(string $raw): array
    {
        $normalized = str_replace("\r\n", "\n", $raw);
        $pos        = strpos($normalized, "\n\n");
        if ($pos === false) {
            return [[], $normalized];
        }

        $raw_headers = substr($normalized, 0, $pos);
        $body        = substr($normalized, $pos + 2);

        // Unfold RFC 5322 folded headers (newline followed by space or tab).
        $unfolded = preg_replace("/\n[ \t]+/", ' ', $raw_headers);
        $unfolded = is_string($unfolded) ? $unfolded : $raw_headers;

        $headers = [];
        foreach (explode("\n", $unfolded) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }

            $name  = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            if ($name !== '' && !isset($headers[$name])) {
                $headers[$name] = $value;
            }
        }

        return [$headers, $body];
    }

    /**
     * @param array<string, string> $headers
     */
    private function extractPartBody(
        array $headers,
        string $body,
        int $depth,
        int &$attachments,
        int &$parts_seen,
    ): string {
        $content_type = $headers['content-type'] ?? 'text/plain';
        $disposition  = strtolower($headers['content-disposition'] ?? '');
        $mime_type    = $this->parseMimeType($content_type);

        if (str_starts_with($disposition, 'attachment')) {
            $attachments++;
            return '';
        }

        if (str_starts_with($mime_type, 'multipart/')) {
            if ($depth >= self::MAX_MIME_DEPTH) {
                return '';
            }

            $boundary = $this->parseParameter($content_type, 'boundary');
            if ($boundary === null || $boundary === '') {
                return '';
            }

            return $this->extractMultipart($mime_type, $boundary, $body, $depth + 1, $attachments, $parts_seen);
        }

        $encoding = strtolower(trim($headers['content-transfer-encoding'] ?? ''));
        $charset  = $this->parseParameter($content_type, 'charset');

        if ($mime_type === 'text/plain') {
            return $this->decodeText($body, $encoding, $charset);
        }

        if ($mime_type === 'text/html') {
            return $this->htmlToText($this->decodeText($body, $encoding, $charset));
        }

        if ($mime_type !== '' && !str_starts_with($mime_type, 'text/')) {
            $attachments++;
        }

        return '';
    }

    private function extractMultipart(
        string $mime_type,
        string $boundary,
        string $body,
        int $depth,
        int &$attachments,
        int &$parts_seen,
    ): string {
        $delimiter = '--' . $boundary;
        $raw_parts = explode($delimiter, $body, self::MAX_PARTS + 2);
        // Drop preamble before first boundary.
        array_shift($raw_parts);

        $plain_parts = [];
        $html_parts  = [];
        $other_parts = [];

        foreach ($raw_parts as $raw_part) {
            if (str_starts_with($raw_part, '--')) {
                break; // Closing boundary reached.
            }

            if ($parts_seen >= self::MAX_PARTS) {
                break;
            }

            $parts_seen++;
            $trimmed = ltrim($raw_part, "\r\n");
            if ($trimmed === '') {
                continue;
            }

            [$part_headers, $part_body] = $this->splitMessage($trimmed);
            $part_mime = $this->parseMimeType($part_headers['content-type'] ?? 'text/plain');
            $extracted = $this->extractPartBody($part_headers, $part_body, $depth, $attachments, $parts_seen);
            if (trim($extracted) === '') {
                continue;
            }

            if ($part_mime === 'text/plain') {
                $plain_parts[] = $extracted;
            } elseif ($part_mime === 'text/html') {
                $html_parts[] = $extracted;
            } else {
                $other_parts[] = $extracted;
            }
        }

        // For multipart/alternative, prefer text/plain over text/html to avoid duplicating content.
        if ($mime_type === 'multipart/alternative' && $plain_parts !== []) {
            return implode("\n\n", $plain_parts);
        }

        $collected = array_merge($plain_parts, $html_parts, $other_parts);
        return implode("\n\n", $collected);
    }

    private function decodeText(string $body, string $encoding, ?string $charset): string
    {
        if ($encoding === 'base64') {
            try {
                $decoded = base64_decode($body, true);
            } catch (Throwable) {
                $decoded = $body;
            }
        } elseif ($encoding === 'quoted-printable') {
            $decoded = quoted_printable_decode($body);
        } else {
            $decoded = $body;
        }

        if ($charset !== null && $charset !== '' && strcasecmp($charset, 'utf-8') !== 0) {
            $supported = array_map(strtolower(...), mb_list_encodings());
            if (in_array(strtolower($charset), $supported, true)) {
                try {
                    $converted = mb_convert_encoding($decoded, 'UTF-8', $charset);
                    if (is_string($converted)) {
                        return $converted;
                    }
                } catch (Throwable) {
                    // Fall back to raw decoded bytes; TextNormalizer handles non-UTF-8 cleanup.
                }
            }
        }

        return $decoded;
    }

    private function htmlToText(string $html): string
    {
        // Drop style and script blocks completely before stripping tags.
        $cleaned = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html);
        $html    = is_string($cleaned) ? $cleaned : $html;

        $cleaned = preg_replace('#<(?:br\s*/?|/p|/div|/tr|/li|/h[1-6])>#i', "\n", $html);
        $html    = is_string($cleaned) ? $cleaned : $html;

        $text = strip_tags($html);
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function decodeHeader(string $value): string
    {
        if (!str_contains($value, '=?')) {
            return $value;
        }

        // PHP 8.2's mb_decode_mimeheader() leaves RFC 2047 Q-encoding '_' untouched instead of
        // converting it to space; normalize '_' to '=20' inside Q-encoded words first.
        $normalized = preg_replace_callback(
            '/=\?([^?\s]+)\?Q\?([^?\s]*)\?=/i',
            static function (array $match): string {
                $charset = is_string($match[1] ?? null) ? $match[1] : '';
                $payload = is_string($match[2] ?? null) ? $match[2] : '';

                return '=?' . $charset . '?Q?' . str_replace('_', '=20', $payload) . '?=';
            },
            $value,
        );
        $value   = is_string($normalized) ? $normalized : $value;
        $decoded = mb_decode_mimeheader($value);

        return $decoded !== '' ? $decoded : $value;
    }

    private function parseMimeType(string $content_type): string
    {
        $parts = preg_split('/\s*;\s*/', trim($content_type), 2);
        $first = $parts[0] ?? '';
        return is_string($first) ? strtolower(trim($first)) : '';
    }

    private function parseParameter(string $header_value, string $name): ?string
    {
        $pattern = '/;\s*' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|([^\s;]+))/i';
        if (preg_match($pattern, $header_value, $matches) === 1 && is_array($matches)) {
            $first = $matches[1] ?? '';
            $value = is_string($first) && $first !== '' ? $first : ($matches[2] ?? '');
            return is_string($value) && $value !== '' ? $value : null;
        }

        return null;
    }
}
