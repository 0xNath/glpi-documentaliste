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

use CommonDBTM;
use Document;
use ITILFollowup;
use ITILSolution;
use Safe\Exceptions\FilesystemException;
use Session;
use Ticket;
use TicketTask;

use function Safe\file_get_contents;
use function Safe\filesize;
use function Safe\preg_replace;

/**
 * Synchronous, local sensitive-content guard on `Ticket`, `ITILFollowup`,
 * `TicketTask` and lightweight text `Document` uploads.
 *
 * Respects per-entity policy (`off` / `warn` / `block`, inherited from parent entity).
 * Messages only ever name the detected categories (`SensitiveContentDetector::TYPE_*`),
 * never the detected secret value itself.
 */
final class SecretGuard
{
    /** Maximum size of a text attachment inspected synchronously on `pre_item_add`. */
    public const MAX_SYNC_ATTACHMENT_BYTES = 64 * 1024;

    private const SYNC_TEXT_EXTENSIONS = [
        'txt', 'csv', 'tsv', 'log', 'md', 'json', 'xml', 'ini', 'conf', 'cfg',
        'yml', 'yaml', 'eml', 'sql', 'sh', 'ps1', 'bat', 'env',
    ];

    /** One-shot internal bypass used exclusively when an admin approves an ApprovalRequest. */
    private static bool $bypass = false;

    /**
     * Execute a callback with SecretGuard temporarily bypassed (one-shot replay after admin approval).
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public static function runBypassed(callable $callback): mixed
    {
        $previous     = self::$bypass;
        self::$bypass = true;

        try {
            return $callback();
        } finally {
            self::$bypass = $previous;
        }
    }

    public static function onPreItemAdd(CommonDBTM $item): void
    {
        self::guard($item);
    }

    public static function onPreItemUpdate(CommonDBTM $item): void
    {
        self::guard($item);
    }

    /**
     * Extract plain text from GLPI rich-text HTML so `SensitiveContentDetector`
     * sees clean lines without HTML tags or entities.
     */
    public static function htmlToPlainText(string $html): string
    {
        $with_newlines = preg_replace('#<(?:br\s*/?|/p|/div|/li|/tr)>#i', "\n", $html);
        $text          = strip_tags(is_string($with_newlines) ? $with_newlines : $html);

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @param list<string> $detected_types
     */
    public static function buildWarningMessage(array $detected_types): string
    {
        return sprintf(
            __('Documentaliste warning: sensitive content detected (%s). Avoid pasting credentials or sensitive personal data in tickets; use your password manager instead.', 'documentaliste'),
            implode(', ', $detected_types),
        );
    }

    /**
     * @param list<string> $detected_types
     */
    public static function buildBlockMessage(array $detected_types): string
    {
        return sprintf(
            __('Documentaliste blocked this action: sensitive content detected (%s). Remove the sensitive data and share credentials through a dedicated password manager instead.', 'documentaliste'),
            implode(', ', $detected_types),
        );
    }

    private static function guard(CommonDBTM $item): void
    {
        if (self::$bypass || !is_array($item->input)) {
            return;
        }

        $entities_id = self::resolveEntityId($item);
        $policy      = EntityConfig::getEffectivePolicy($entities_id);
        if ($policy === EntityConfig::POLICY_OFF) {
            return;
        }

        $detected = $item instanceof Document
            ? self::detectInSmallAttachment($item->input)
            : self::detectInItilInput($item, $item->input);

        // Apply admin allowlist (empty by default: all detected categories are denied).
        $allowed  = Config::getAllowedCategories();
        $detected = array_values(array_diff($detected, $allowed));

        if ($detected === []) {
            return;
        }

        if ($policy === EntityConfig::POLICY_BLOCK) {
            ComplianceEvent::record($entities_id, $detected, ComplianceEvent::ACTION_BLOCKED, $item::class);
            $item->input = false;
            Session::addMessageAfterRedirect(self::buildBlockMessage($detected), false, ERROR);
            return;
        }

        if ($policy === EntityConfig::POLICY_WARN) {
            ComplianceEvent::record($entities_id, $detected, ComplianceEvent::ACTION_WARNED, $item::class);
            Session::addMessageAfterRedirect(self::buildWarningMessage($detected), false, WARNING);
        }
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<string>
     */
    private static function detectInItilInput(CommonDBTM $item, array $input): array
    {
        $parts = [];
        if ($item instanceof Ticket) {
            $name = Fields::string($input, 'name');
            if ($name !== '') {
                $parts[] = $name;
            }
        }

        $content = Fields::string($input, 'content');
        if ($content !== '') {
            $parts[] = self::htmlToPlainText($content);
        }

        if ($parts === []) {
            return [];
        }

        return (new SensitiveContentDetector())->detect(implode("\n", $parts));
    }

    /**
     * Synchronous check for small plain-text attachments uploaded via `GLPI_TMP_DIR`.
     *
     * @param array<string, mixed> $input
     *
     * @return list<string>
     */
    private static function detectInSmallAttachment(array $input): array
    {
        $filenames = $input['_filename'] ?? null;
        if (!is_array($filenames) || $filenames === []) {
            return [];
        }

        $mime     = strtolower(Fields::string($input, 'mime'));
        $detector = new SensitiveContentDetector();
        $found    = [];

        foreach ($filenames as $filename) {
            if (!is_string($filename) || $filename === '' || basename($filename) !== $filename) {
                continue;
            }

            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (
                !in_array($extension, self::SYNC_TEXT_EXTENSIONS, true)
                && !str_starts_with($mime, 'text/')
            ) {
                continue;
            }

            $path = GLPI_TMP_DIR . '/' . $filename;
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }

            try {
                if (filesize($path) > self::MAX_SYNC_ATTACHMENT_BYTES) {
                    continue;
                }

                $contents = file_get_contents($path, false, null, 0, self::MAX_SYNC_ATTACHMENT_BYTES);
            } catch (FilesystemException) {
                continue;
            }

            foreach ($detector->detect($contents) as $type) {
                $found[$type] = true;
            }
        }

        return array_keys($found);
    }

    private static function resolveEntityId(CommonDBTM $item): int
    {
        if (is_array($item->input) && array_key_exists('entities_id', $item->input) && is_numeric($item->input['entities_id'])) {
            return (int) $item->input['entities_id'];
        }

        if ($item instanceof ITILFollowup || $item instanceof ITILSolution) {
            $itemtype = is_array($item->input)
                ? Fields::string($item->input, 'itemtype', Fields::string($item->fields, 'itemtype'))
                : Fields::string($item->fields, 'itemtype');
            $items_id = is_array($item->input)
                ? Fields::int($item->input, 'items_id', Fields::int($item->fields, 'items_id'))
                : Fields::int($item->fields, 'items_id');

            if ($itemtype === Ticket::class && $items_id > 0) {
                $ticket = new Ticket();
                if ($ticket->getFromDB($items_id)) {
                    return Fields::int($ticket->fields, 'entities_id');
                }
            }
        }

        if ($item instanceof TicketTask) {
            $tickets_id = is_array($item->input)
                ? Fields::int($item->input, 'tickets_id', Fields::int($item->fields, 'tickets_id'))
                : Fields::int($item->fields, 'tickets_id');

            if ($tickets_id > 0) {
                $ticket = new Ticket();
                if ($ticket->getFromDB($tickets_id)) {
                    return Fields::int($ticket->fields, 'entities_id');
                }
            }
        }

        if (array_key_exists('entities_id', $item->fields) && is_numeric($item->fields['entities_id'])) {
            return (int) $item->fields['entities_id'];
        }

        return isset($_SESSION['glpiactive_entity']) && is_numeric($_SESSION['glpiactive_entity'])
            ? (int) $_SESSION['glpiactive_entity']
            : 0;
    }
}
