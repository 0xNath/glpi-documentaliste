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

use CommonGLPI;
use DBmysql;
use Document;
use Document_Item;
use NotificationEvent;
use NotificationTarget;
use NotificationTargetTicket;
use Ticket;

/**
 * GLPI notification integration:
 *  - exposes `##document.description##`, `##document.sensitivity##`, and
 *    `##document.detected_types##` on ITIL notification targets;
 *  - registers and raises the `documentaliste_sensitive` event on `Ticket`
 *    whenever an attached document is found to contain sensitive data.
 */
final class NotificationHandler
{
    public const EVENT_SENSITIVE_DOCUMENT  = 'documentaliste_sensitive';

    public const EVENT_APPROVAL_REQUESTED  = 'documentaliste_approval_requested';

    public const EVENT_APPROVAL_DECIDED    = 'documentaliste_approval_decided';

    public const TAG_DESCRIPTION = '##document.description##';

    public const TAG_SENSITIVITY = '##document.sensitivity##';

    public const TAG_DETECTED_TYPES = '##document.detected_types##';

    /**
     * Hook `Hooks::ITEM_GET_EVENTS` on `NotificationTargetTicket`.
     *
     * @param NotificationTarget<CommonGLPI> $target
     */
    public static function onGetEvents(NotificationTarget $target): void
    {
        if (!$target instanceof NotificationTargetTicket) {
            return;
        }

        $target->events[self::EVENT_SENSITIVE_DOCUMENT] = __('Sensitive document added', 'documentaliste');
        $target->events[self::EVENT_APPROVAL_REQUESTED] = __('Sensitive data exception requested', 'documentaliste');
        $target->events[self::EVENT_APPROVAL_DECIDED]   = __('Sensitive data exception decided', 'documentaliste');
    }

    /**
     * Hook `Hooks::ITEM_GET_DATA` on ITIL notification targets (`Ticket`, `Change`, `Problem`).
     *
     * @param NotificationTarget<CommonGLPI> $target
     */
    public static function onGetData(NotificationTarget $target): void
    {
        $target->addTagToList([
            'tag'     => 'document.description',
            'label'   => __('Document synthetic description', 'documentaliste'),
            'value'   => true,
            'lang'    => false,
            'foreach' => false,
        ]);
        $target->addTagToList([
            'tag'     => 'document.sensitivity',
            'label'   => __('Document sensitivity level', 'documentaliste'),
            'value'   => true,
            'lang'    => false,
            'foreach' => false,
        ]);
        $target->addTagToList([
            'tag'     => 'document.detected_types',
            'label'   => __('Document detected sensitive content', 'documentaliste'),
            'value'   => true,
            'lang'    => false,
            'foreach' => false,
        ]);

        // Enrich each document row in `##FOREACHdocuments##`.
        $highest_sensitivity = -1;
        $featured_description = null;

        if (isset($target->data['documents']) && is_array($target->data['documents'])) {
            foreach ($target->data['documents'] as $index => $doc_row) {
                if (!is_array($doc_row)) {
                    continue;
                }

                $documents_id = Fields::int($doc_row, '##document.id##');
                $description  = $documents_id > 0 ? Description::getForDocument($documents_id) : null;
                $tags         = self::formatTags($description);

                $doc_row[self::TAG_DESCRIPTION]    = $tags[self::TAG_DESCRIPTION];
                $doc_row[self::TAG_SENSITIVITY]    = $tags[self::TAG_SENSITIVITY];
                $doc_row[self::TAG_DETECTED_TYPES] = $tags[self::TAG_DETECTED_TYPES];
                $target->data['documents'][$index] = $doc_row;

                if ($description instanceof Description && $description->isDone()) {
                    $level = Fields::int($description->fields, 'sensitivity');
                    if ($level > $highest_sensitivity) {
                        $highest_sensitivity  = $level;
                        $featured_description = $description;
                    }
                }
            }
        }

        // If a specific document triggered the notification (e.g. `documentaliste_sensitive`), prefer it.
        $option_doc_id = Fields::int($target->options, 'documents_id');
        if ($option_doc_id > 0) {
            $explicit = Description::getForDocument($option_doc_id);
            if ($explicit instanceof Description) {
                $featured_description = $explicit;
            }

            if (!isset($target->data['##document.filename##'])) {
                $document = new Document();
                if ($document->getFromDB($option_doc_id)) {
                    $target->data['##document.filename##'] = Fields::string($document->fields, 'filename');
                    $target->data['##document.name##']     = Fields::string($document->fields, 'name');
                }
            }
        }

        $top_tags = self::formatTags($featured_description);
        $target->data[self::TAG_DESCRIPTION]    = $top_tags[self::TAG_DESCRIPTION];
        $target->data[self::TAG_SENSITIVITY]    = $top_tags[self::TAG_SENSITIVITY];
        $target->data[self::TAG_DETECTED_TYPES] = $top_tags[self::TAG_DETECTED_TYPES];
    }

    /**
     * Hook `Description::HOOK_DESCRIBED`: raise `documentaliste_sensitive` on linked tickets
     * when a sensitive document has been analyzed.
     */
    public static function onDocumentDescribed(Description $description): void
    {
        if (!$description->isDone()) {
            return;
        }

        $sensitivity = Fields::int($description->fields, 'sensitivity');
        if ($sensitivity <= SensitiveContentDetector::LEVEL_NONE) {
            return;
        }

        $documents_id = Fields::int($description->fields, 'documents_id');
        if ($documents_id <= 0) {
            return;
        }

        /** @var DBmysql $DB */
        global $DB;

        $rows = $DB->request([
            'SELECT' => ['items_id'],
            'FROM'   => Document_Item::getTable(),
            'WHERE'  => [
                'documents_id' => $documents_id,
                'itemtype'     => Ticket::class,
            ],
        ]);

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $ticket = new Ticket();
            if ($ticket->getFromDB(Fields::int($row, 'items_id'))) {
                NotificationEvent::raiseEvent(
                    self::EVENT_SENSITIVE_DOCUMENT,
                    $ticket,
                    ['documents_id' => $documents_id],
                );
            }
        }
    }

    /**
     * @return array{
     *     '##document.description##': string,
     *     '##document.sensitivity##': string,
     *     '##document.detected_types##': string,
     * }
     */
    public static function formatTags(?Description $description): array
    {
        if (!$description instanceof Description || !$description->isDone()) {
            return [
                self::TAG_DESCRIPTION    => '',
                self::TAG_SENSITIVITY    => Description::getSensitivityLabel(SensitiveContentDetector::LEVEL_NONE),
                self::TAG_DETECTED_TYPES => '',
            ];
        }

        return [
            self::TAG_DESCRIPTION    => Fields::string($description->fields, 'summary'),
            self::TAG_SENSITIVITY    => Description::getSensitivityLabel(Fields::int($description->fields, 'sensitivity')),
            self::TAG_DETECTED_TYPES => implode(', ', $description->getDetectedTypes()),
        ];
    }
}
