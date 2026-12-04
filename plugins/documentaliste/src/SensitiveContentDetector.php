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

namespace GlpiPlugin\Documentaliste;

use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\preg_replace;
use function Safe\preg_replace_callback;

/**
 * Fast, local, synchronous detection of credentials and GDPR/PII content in text.
 *
 * Designed to be reusable from blocking hooks (`pre_item_add` / `pre_item_update`)
 * as well as from the asynchronous analysis. It only returns categories:
 * the matched values must never be stored or logged.
 */
final class SensitiveContentDetector
{
    // --- Credentials / Secrets (LEVEL_SECRET) ---

    public const TYPE_PASSWORD          = 'password';

    public const TYPE_PRIVATE_KEY       = 'private_key';

    public const TYPE_API_TOKEN         = 'api_token';

    public const TYPE_CONNECTION_STRING = 'connection_string';

    // --- GDPR / Personal Data (LEVEL_PERSONAL) ---

    public const TYPE_IBAN        = 'iban';

    public const TYPE_CREDIT_CARD = 'credit_card';

    public const TYPE_NIR         = 'nir';

    public const TYPE_EMAIL       = 'email';

    public const TYPE_PHONE       = 'phone';

    public const TYPE_BIRTH_DATE  = 'birth_date';

    public const SECRET_TYPES = [
        self::TYPE_PASSWORD,
        self::TYPE_PRIVATE_KEY,
        self::TYPE_API_TOKEN,
        self::TYPE_CONNECTION_STRING,
    ];

    public const PERSONAL_TYPES = [
        self::TYPE_IBAN,
        self::TYPE_CREDIT_CARD,
        self::TYPE_NIR,
        self::TYPE_EMAIL,
        self::TYPE_PHONE,
        self::TYPE_BIRTH_DATE,
    ];

    public const ALL_TYPES = [
        self::TYPE_PASSWORD,
        self::TYPE_PRIVATE_KEY,
        self::TYPE_API_TOKEN,
        self::TYPE_CONNECTION_STRING,
        self::TYPE_IBAN,
        self::TYPE_CREDIT_CARD,
        self::TYPE_NIR,
        self::TYPE_EMAIL,
        self::TYPE_PHONE,
        self::TYPE_BIRTH_DATE,
    ];

    public const LEVEL_NONE     = 0;

    public const LEVEL_PERSONAL = 1;

    public const LEVEL_SECRET   = 2;

    /** Max scanned length, to keep the detection fast on huge inputs. */
    private const MAX_SCANNED_LENGTH = 1_000_000;

    private const PASSWORD_PATTERN = '/(?:\b(?:password|passwd|pwd|passphrase|mdp)|mot\s+de\s+passe)\s*[:=]\s*\S{4,}/iu';

    /** Login identifier next to a label; only used for redaction (not a detection type). */
    private const LOGIN_PATTERN = '/\b(identifiant|login|username|user|utilisateur|compte)\s*[:=]\s*\S+/iu';

    private const PRIVATE_KEY_PATTERN = '/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----/';

    private const PRIVATE_KEY_BLOCK_PATTERN = '/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----.*?(?:-----END (?:[A-Z0-9]+ )*PRIVATE KEY-----|$)/s';

    private const API_TOKEN_PATTERN = '/(?:'
        . '\bAKIA[0-9A-Z]{16}'                                                    // AWS access key
        . '|\bgh[pousr]_[A-Za-z0-9]{36,}'                                         // GitHub classic token
        . '|\bgithub_pat_[A-Za-z0-9_]{40,}'                                       // GitHub fine-grained token
        . '|\bglpat-[A-Za-z0-9_-]{20,}'                                           // GitLab token
        . '|\bxox[abpr]-[A-Za-z0-9-]{10,}'                                        // Slack token
        . '|\bsk-(?:ant-|proj-)?[A-Za-z0-9_-]{20,}'                               // Anthropic / OpenAI keys
        . '|\bAIza[0-9A-Za-z_-]{35}'                                              // Google / GCP API key
        . '|\bAccountKey=[A-Za-z0-9+\/=]{40,}'                                    // Azure Storage account key
        . '|\bBearer\s+[A-Za-z0-9._~+\/-]{20,}=*'                                 // Bearer token
        . '|\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}'   // JWT token
        . ')/';

    /** URI with embedded `user:pass@host` credentials (generic scheme regex, no URL literals). */
    private const CONNECTION_STRING_PATTERN = '/\b[a-z][a-z0-9+.-]{1,15}:\/\/[^\/\s:@]+:[^\/\s@]{3,}@[^\s]+/i';

    private const IBAN_PATTERN = '/\b[A-Z]{2}\d{2}(?:[ -]?[A-Z0-9]{4}){2,7}(?:[ -]?[A-Z0-9]{1,4})?\b/i';

    private const CARD_PATTERN = '/\b\d(?:[ -]?\d){12,18}\b/';

    /** Known payment card IIN/BIN prefixes and lengths (reduces Luhn false positives on IDs/timestamps/SIRET). */
    private const CARD_IIN_PATTERN = '/^(?:'
        . '4(?:\d{12}|\d{15}|\d{18})'
        . '|(?:5[1-5]\d{2}|2(?:22[1-9]|2[3-9]\d|[3-6]\d{2}|7[01]\d|720))\d{12}'
        . '|3[47]\d{13}'
        . '|(?:6011|65\d{2}|64[4-9]\d)\d{12,15}'
        . '|35(?:2[89]|[3-8]\d)\d{12,15}'
        . '|3(?:0[0-5]|[689]\d)\d{11,16}'
        . '|62\d{14,17}'
        . '|(?:5018|5020|5038|5893|6304|6759|676[1-3])\d{9,15}'
        . ')$/';

    /** French Social Security Number (NIR): 15 chars, validated with mod-97 key. */
    private const NIR_PATTERN = '/\b[12][\s-]?\d{2}[\s-]?(?:0[1-9]|1[0-2]|[2-9]\d)[\s-]?(?:\d{2}|2[AB])[\s-]?\d{3}[\s-]?\d{3}[\s-]?\d{2}\b/i';

    private const EMAIL_PATTERN = '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/';

    /** International (+XX ...) or French (0[1-9] XX XX XX XX) phone numbers. */
    private const PHONE_PATTERN = '/(?<!\d)(?:\+\d{1,3}[\s.-]?(?:\(0\)[\s.-]?)?(?:\d[\s.-]?){8,12}\d|\b0[1-9](?:[\s.-]\d{2}){4})\b/';

    /** Explicitly labeled birth date (FR/EN) to avoid false positives on ticket/invoice dates. */
    private const BIRTH_DATE_PATTERN = '/(?:\b(?:date\s+de\s+naissance|birth\s*date|date\s+of\s+birth|dob)\s*[:=]|\bn[eé]e?\s+le)\s*(?:\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2,4}|\d{4}-\d{2}-\d{2})\b/iu';

    /**
     * Human-readable labels for all categories (used in configuration UI).
     *
     * @return array<string, string>
     */
    public static function getCategoryLabels(): array
    {
        return [
            self::TYPE_PASSWORD          => __('Passwords', 'documentaliste'),
            self::TYPE_PRIVATE_KEY       => __('Private keys', 'documentaliste'),
            self::TYPE_API_TOKEN         => __('API keys, Bearer and JWT tokens', 'documentaliste'),
            self::TYPE_CONNECTION_STRING => __('Connection strings with credentials', 'documentaliste'),
            self::TYPE_IBAN              => __('IBAN bank accounts (GDPR)', 'documentaliste'),
            self::TYPE_CREDIT_CARD       => __('Credit card numbers (GDPR)', 'documentaliste'),
            self::TYPE_NIR               => __('French Social Security numbers / NIR (GDPR)', 'documentaliste'),
            self::TYPE_EMAIL             => __('Email addresses (GDPR)', 'documentaliste'),
            self::TYPE_PHONE             => __('Phone numbers (GDPR)', 'documentaliste'),
            self::TYPE_BIRTH_DATE        => __('Birth dates (GDPR)', 'documentaliste'),
        ];
    }

    /**
     * @return list<string> detected TYPE_* values, without duplicates
     */
    public function detect(string $text): array
    {
        if ($text === '') {
            return [];
        }

        if (strlen($text) > self::MAX_SCANNED_LENGTH) {
            $text = mb_strcut($text, 0, self::MAX_SCANNED_LENGTH);
        }

        $types = [];
        if (preg_match(self::PASSWORD_PATTERN, $text) === 1) {
            $types[] = self::TYPE_PASSWORD;
        }

        if (preg_match(self::PRIVATE_KEY_PATTERN, $text) === 1) {
            $types[] = self::TYPE_PRIVATE_KEY;
        }

        if (preg_match(self::API_TOKEN_PATTERN, $text) === 1) {
            $types[] = self::TYPE_API_TOKEN;
        }

        if (preg_match(self::CONNECTION_STRING_PATTERN, $text) === 1) {
            $types[] = self::TYPE_CONNECTION_STRING;
        }

        if ($this->matchesWithChecksum(self::IBAN_PATTERN, $text, self::isValidIban(...))) {
            $types[] = self::TYPE_IBAN;
        }

        $text_without_iban = $this->replaceValid(self::IBAN_PATTERN, ' ', $text, self::isValidIban(...));
        if ($this->matchesWithChecksum(self::CARD_PATTERN, $text_without_iban, self::isValidCardNumber(...))) {
            $types[] = self::TYPE_CREDIT_CARD;
        }

        if ($this->matchesWithChecksum(self::NIR_PATTERN, $text, self::isValidNir(...))) {
            $types[] = self::TYPE_NIR;
        }

        $text_without_dsn = $this->replace(self::CONNECTION_STRING_PATTERN, ' ', $text);
        if (preg_match(self::EMAIL_PATTERN, $text_without_dsn) === 1) {
            $types[] = self::TYPE_EMAIL;
        }

        if (preg_match(self::PHONE_PATTERN, $text) === 1) {
            $types[] = self::TYPE_PHONE;
        }

        if (preg_match(self::BIRTH_DATE_PATTERN, $text) === 1) {
            $types[] = self::TYPE_BIRTH_DATE;
        }

        return $types;
    }

    /**
     * @param list<string> $types
     */
    public static function getLevel(array $types): int
    {
        if (array_intersect($types, self::SECRET_TYPES) !== []) {
            return self::LEVEL_SECRET;
        }

        return $types === [] ? self::LEVEL_NONE : self::LEVEL_PERSONAL;
    }

    /**
     * Replace sensitive values by placeholders, e.g. "Mot de passe : S3cret!" -> "[password]".
     *
     * Must be applied to any text before deriving stored data from it (keywords, and the
     * future local LLM prompt): otherwise fragments of a secret ("Ete2026Paris" -> "paris")
     * could end up stored. Login identifiers are redacted too, as they pair with passwords.
     */
    public function redact(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $spans = [];
        $this->collectSpans($spans, self::PRIVATE_KEY_BLOCK_PATTERN, $text, '[private_key]');
        $this->collectSpans($spans, self::CONNECTION_STRING_PATTERN, $text, '[connection_string]');
        $this->collectSpans($spans, self::PASSWORD_PATTERN, $text, '[password]');
        $this->collectLoginSpans($spans, $text);
        $this->collectSpans($spans, self::API_TOKEN_PATTERN, $text, '[api_token]');
        $this->collectSpans($spans, self::IBAN_PATTERN, $text, '[iban]', self::isValidIban(...));
        $this->collectSpans($spans, self::NIR_PATTERN, $text, '[nir]', self::isValidNir(...));
        $this->collectSpans($spans, self::CARD_PATTERN, $text, '[credit_card]', self::isValidCardNumber(...));
        $this->collectSpans($spans, self::EMAIL_PATTERN, $text, '[email]');
        $this->collectSpans($spans, self::PHONE_PATTERN, $text, '[phone]');
        $this->collectSpans($spans, self::BIRTH_DATE_PATTERN, $text, '[birth_date]');

        return $this->applySpans($text, $spans);
    }

    /**
     * Replace only disallowed categories with `[REDACTED:<TYPE>]` placeholders,
     * leaving categories in `$allowed_categories` untouched.
     *
     * Used by the 1-click "Redact & submit" helper on tickets.
     *
     * @param list<string> $allowed_categories
     */
    public function redactDisallowed(string $text, array $allowed_categories = []): string
    {
        if ($text === '') {
            return '';
        }

        $spans = [];
        $this->collectSpans(
            $spans,
            self::PRIVATE_KEY_BLOCK_PATTERN,
            $text,
            in_array(self::TYPE_PRIVATE_KEY, $allowed_categories, true) ? null : '[REDACTED:PRIVATE_KEY]',
        );
        $this->collectSpans(
            $spans,
            self::CONNECTION_STRING_PATTERN,
            $text,
            in_array(self::TYPE_CONNECTION_STRING, $allowed_categories, true) ? null : '[REDACTED:CONNECTION_STRING]',
        );
        $this->collectSpans(
            $spans,
            self::PASSWORD_PATTERN,
            $text,
            in_array(self::TYPE_PASSWORD, $allowed_categories, true) ? null : '[REDACTED:PASSWORD]',
        );
        $this->collectSpans(
            $spans,
            self::API_TOKEN_PATTERN,
            $text,
            in_array(self::TYPE_API_TOKEN, $allowed_categories, true) ? null : '[REDACTED:API_TOKEN]',
        );
        $this->collectSpans(
            $spans,
            self::IBAN_PATTERN,
            $text,
            in_array(self::TYPE_IBAN, $allowed_categories, true) ? null : '[REDACTED:IBAN]',
            self::isValidIban(...),
        );
        $this->collectSpans(
            $spans,
            self::NIR_PATTERN,
            $text,
            in_array(self::TYPE_NIR, $allowed_categories, true) ? null : '[REDACTED:NIR]',
            self::isValidNir(...),
        );
        $this->collectSpans(
            $spans,
            self::CARD_PATTERN,
            $text,
            in_array(self::TYPE_CREDIT_CARD, $allowed_categories, true) ? null : '[REDACTED:CREDIT_CARD]',
            self::isValidCardNumber(...),
        );
        $this->collectSpans(
            $spans,
            self::EMAIL_PATTERN,
            $text,
            in_array(self::TYPE_EMAIL, $allowed_categories, true) ? null : '[REDACTED:EMAIL]',
        );
        $this->collectSpans(
            $spans,
            self::PHONE_PATTERN,
            $text,
            in_array(self::TYPE_PHONE, $allowed_categories, true) ? null : '[REDACTED:PHONE]',
        );
        $this->collectSpans(
            $spans,
            self::BIRTH_DATE_PATTERN,
            $text,
            in_array(self::TYPE_BIRTH_DATE, $allowed_categories, true) ? null : '[REDACTED:BIRTH_DATE]',
        );

        return $this->applySpans($text, $spans);
    }

    /**
     * @param array<int, array{end: int, replacement: ?string}> $spans
     * @param ?callable(string): bool                           $validator
     */
    private function collectSpans(
        array &$spans,
        string $pattern,
        string $text,
        ?string $replacement,
        ?callable $validator = null,
    ): void {
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
        if (!is_array($matches) || !is_array($matches[0] ?? null)) {
            return;
        }

        foreach ($matches[0] as $match) {
            if (!is_array($match) || !is_string($match[0] ?? null) || !is_int($match[1] ?? null)) {
                continue;
            }

            $matched = $match[0];
            $start   = $match[1];
            $end     = $start + strlen($matched);
            if ($end <= $start) {
                continue;
            }

            if ($validator !== null && !$validator($matched)) {
                continue;
            }

            if (!$this->overlapsAnySpan($spans, $start, $end)) {
                $spans[$start] = ['end' => $end, 'replacement' => $replacement];
            }
        }
    }

    /**
     * @param array<int, array{end: int, replacement: ?string}> $spans
     */
    private function collectLoginSpans(array &$spans, string $text): void
    {
        preg_match_all(self::LOGIN_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE);
        if (!is_array($matches) || !is_array($matches[0] ?? null) || !is_array($matches[1] ?? null)) {
            return;
        }

        foreach ($matches[0] as $index => $match) {
            $label_match = $matches[1][$index] ?? null;
            if (
                !is_array($match)
                || !is_string($match[0] ?? null)
                || !is_int($match[1] ?? null)
                || !is_array($label_match)
                || !is_string($label_match[0] ?? null)
            ) {
                continue;
            }

            $start = $match[1];
            $end   = $start + strlen($match[0]);
            if ($end > $start && !$this->overlapsAnySpan($spans, $start, $end)) {
                $spans[$start] = ['end' => $end, 'replacement' => $label_match[0] . ' [login]'];
            }
        }
    }

    /**
     * @param array<int, array{end: int, replacement: ?string}> $spans
     */
    private function overlapsAnySpan(array $spans, int $start, int $end): bool
    {
        foreach ($spans as $existing_start => $existing) {
            if ($start < $existing['end'] && $end > $existing_start) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array{end: int, replacement: ?string}> $spans
     */
    private function applySpans(string $text, array $spans): string
    {
        if ($spans === []) {
            return $text;
        }

        ksort($spans);
        $result = '';
        $cursor = 0;
        foreach ($spans as $start => $span) {
            if ($span['replacement'] === null) {
                continue;
            }

            $result .= substr($text, $cursor, $start - $cursor);
            $result .= $span['replacement'];
            $cursor  = $span['end'];
        }

        return $result . substr($text, $cursor);
    }

    private function replace(string $pattern, string $replacement, string $subject): string
    {
        $result = preg_replace($pattern, $replacement, $subject);

        return is_string($result) ? $result : '';
    }

    /**
     * @param callable(string): bool $validator
     */
    private function replaceValid(string $pattern, string $replacement, string $subject, callable $validator): string
    {
        $result = preg_replace_callback(
            $pattern,
            static function (array $match) use ($validator, $replacement): string {
                $candidate = is_string($match[0] ?? null) ? $match[0] : '';

                return $validator($candidate) ? $replacement : $candidate;
            },
            $subject,
        );

        return is_string($result) ? $result : '';
    }

    /**
     * @param callable(string): bool $validator
     */
    private function matchesWithChecksum(string $pattern, string $text, callable $validator): bool
    {
        preg_match_all($pattern, $text, $matches);
        $candidates = is_array($matches) && is_array($matches[0] ?? null) ? $matches[0] : [];
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $validator($candidate)) {
                return true;
            }
        }

        return false;
    }

    public static function isValidIban(string $iban): bool
    {
        $iban = strtoupper(str_replace([' ', '-'], '', $iban));
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1) {
            return false;
        }

        // ISO 13616 check digits are always in [02, 98]; 00, 01 and 99 are invalid even if mod-97 == 1.
        $check = (int) substr($iban, 2, 2);
        if ($check < 2 || $check > 98) {
            return false;
        }

        $rearranged = substr($iban, 4) . substr($iban, 0, 4);
        $numeric    = '';
        foreach (str_split($rearranged) as $char) {
            $numeric .= ctype_alpha($char) ? (string) (ord($char) - 55) : $char;
        }

        // mod 97 on a big number, chunk by chunk
        $remainder = 0;
        foreach (str_split($numeric, 7) as $chunk) {
            $remainder = (int) ($remainder . $chunk) % 97;
        }

        return $remainder === 1;
    }

    public static function isValidCardNumber(string $number): bool
    {
        $digits = (string) preg_replace('/\D/', '', $number);
        $length = strlen($digits);
        if (
            $length < 13
            || $length > 19
            || count(array_unique(str_split($digits))) === 1
            || preg_match(self::CARD_IIN_PATTERN, $digits) !== 1
        ) {
            return false;
        }

        // Luhn algorithm
        $sum    = 0;
        $double = false;
        for ($i = $length - 1; $i >= 0; $i--) {
            $digit = (int) $digits[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $double = !$double;
        }

        return $sum % 10 === 0;
    }

    /**
     * Validate a 15-character French Social Security Number (NIR) with its mod-97 control key.
     */
    public static function isValidNir(string $nir): bool
    {
        $clean = strtoupper((string) preg_replace('/[\s-]+/', '', $nir));
        if (preg_match('/^[12]\d{2}(?:0[1-9]|1[0-2]|[2-9]\d)(?:\d{2}|2[AB])\d{6}\d{2}$/', $clean) !== 1) {
            return false;
        }

        $body = str_replace(['2A', '2B'], ['19', '18'], substr($clean, 0, 13));
        $key  = (int) substr($clean, 13, 2);

        if (!ctype_digit($body) || $key < 1 || $key > 97) {
            return false;
        }

        $remainder = 0;
        foreach (str_split($body, 7) as $chunk) {
            $remainder = (int) ($remainder . $chunk) % 97;
        }

        return (97 - $remainder) === $key;
    }
}
