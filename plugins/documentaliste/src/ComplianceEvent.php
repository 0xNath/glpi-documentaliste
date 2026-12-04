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

use ArrayAccess;
use CommonDBTM;
use DBConnection;
use DBmysql;
use Entity;
use Glpi\Application\View\TemplateRenderer;

use function Safe\fclose;
use function Safe\fopen;
use function Safe\fputcsv;
use function Safe\rewind;
use function Safe\stream_get_contents;

/**
 * Privacy-preserving aggregated compliance counters for DPO / RSSI audits.
 *
 * Strictly stores ZERO raw secrets, ZERO PII values, ZERO user IDs, and ZERO
 * ticket contents — only daily aggregated counts by `(entity, category, action, itemtype)`.
 *
 * `$rightname` is deliberately NOT redeclared (untyped in GLPI 11, typed `string` in GLPI 12).
 */
final class ComplianceEvent extends CommonDBTM
{
    public const ACTION_WARNED   = 'warned';

    public const ACTION_BLOCKED  = 'blocked';

    public const ACTION_REDACTED = 'redacted';

    public const ACTION_APPROVED = 'approved';

    public const ACTION_REJECTED = 'rejected';

    public const ALL_ACTIONS = [
        self::ACTION_WARNED,
        self::ACTION_BLOCKED,
        self::ACTION_REDACTED,
        self::ACTION_APPROVED,
        self::ACTION_REJECTED,
    ];

    public const DASHBOARD_PATH = '/plugins/documentaliste/front/compliance.php';

    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_documentaliste_compliance';
    }

    public static function canView(): bool
    {
        return Description::canViewSensitivity() || ApprovalRequest::canApprove() || Config::canView();
    }

    public static function getTypeName($nb = 0): string
    {
        return __('DPO / RSSI compliance dashboard', 'documentaliste');
    }

    public static function getIcon(): string
    {
        return 'ti ti-shield-check';
    }

    public static function getDashboardUrl(bool $full = true): string
    {
        if (!$full) {
            return self::DASHBOARD_PATH;
        }

        /** @var array<string, mixed>|ArrayAccess<string, mixed> $CFG_GLPI */
        global $CFG_GLPI;

        $root = $CFG_GLPI['root_doc'] ?? '';

        return (is_string($root) ? $root : '') . self::DASHBOARD_PATH;
    }

    /**
     * Expose the compliance / statistics dashboard in GLPI's Administration menu.
     *
     * @return array<string, mixed>
     */
    public static function getMenuContent(): array
    {
        if (!self::canView()) {
            return [];
        }

        $page = self::getDashboardUrl(false);

        return [
            'title' => self::getTypeName(1),
            'page'  => $page,
            'icon'  => self::getIcon(),
            'links' => [
                'search' => $page,
            ],
        ];
    }

    /**
     * Increment daily compliance counters for one or more detected categories.
     *
     * @param list<string> $categories `SensitiveContentDetector::TYPE_*` values
     */
    public static function record(
        int $entities_id,
        array $categories,
        string $action,
        string $target_itemtype = '',
        ?string $event_date = null,
    ): void {
        if ($categories === [] || !in_array($action, self::ALL_ACTIONS, true) || !DBConnection::isDbAvailable()) {
            return;
        }

        /** @var DBmysql $DB */
        global $DB;
        $table = self::getTable();
        if (!$DB->tableExists($table)) {
            return;
        }

        $date     = $event_date ?? date('Y-m-d');
        $itemtype = mb_substr($target_itemtype, 0, 100);

        foreach (array_unique($categories) as $category) {
            if (!in_array($category, SensitiveContentDetector::ALL_TYPES, true)) {
                continue;
            }

            $existing = new self();
            if ($existing->getFromDBByCrit([
                'entities_id'     => max(0, $entities_id),
                'category'        => $category,
                'action'          => $action,
                'target_itemtype' => $itemtype,
                'event_date'      => $date,
            ])) {
                $existing->update([
                    'id'          => $existing->getID(),
                    'event_count' => Fields::int($existing->fields, 'event_count') + 1,
                ]);
            } else {
                (new self())->add([
                    'entities_id'     => max(0, $entities_id),
                    'category'        => $category,
                    'action'          => $action,
                    'target_itemtype' => $itemtype,
                    'event_date'      => $date,
                    'event_count'     => 1,
                ]);
            }
        }
    }

    /**
     * Query aggregated compliance counters for the dashboard and CSV export.
     *
     * @return array{
     *     totals_by_action: array<string, int>,
     *     totals_by_category: array<string, int>,
     *     rows: list<array{
     *         event_date: string,
     *         entities_id: int,
     *         entity_name: string,
     *         category: string,
     *         action: string,
     *         target_itemtype: string,
     *         event_count: int,
     *     }>,
     * }
     */
    public static function getSummary(
        ?string $from_date = null,
        ?string $to_date = null,
        ?int $entity_id = null,
    ): array {
        $totals_by_action = array_fill_keys(self::ALL_ACTIONS, 0);
        $totals_by_cat    = [];
        $rows             = [];

        if (!DBConnection::isDbAvailable()) {
            return [
                'totals_by_action'   => $totals_by_action,
                'totals_by_category' => $totals_by_cat,
                'rows'               => $rows,
            ];
        }

        /** @var DBmysql $DB */
        global $DB;
        $table = self::getTable();
        if (!$DB->tableExists($table)) {
            return [
                'totals_by_action'   => $totals_by_action,
                'totals_by_category' => $totals_by_cat,
                'rows'               => $rows,
            ];
        }

        $where = [];
        if ($from_date !== null && $from_date !== '') {
            $where[] = ['event_date' => ['>=', $from_date]];
        }

        if ($to_date !== null && $to_date !== '') {
            $where[] = ['event_date' => ['<=', $to_date]];
        }

        if ($entity_id !== null && $entity_id >= 0) {
            $where['entities_id'] = $entity_id;
        }

        $entity_names = self::loadEntityNames();

        $iterator = $DB->request([
            'FROM'  => $table,
            'WHERE' => $where,
            'ORDER' => ['event_date DESC', 'entities_id ASC', 'category ASC', 'action ASC'],
        ]);

        foreach ($iterator as $row) {
            if (!is_array($row)) {
                continue;
            }

            $eid      = Fields::int($row, 'entities_id');
            $category = Fields::string($row, 'category');
            $action   = Fields::string($row, 'action');
            $count    = Fields::int($row, 'event_count');

            if (isset($totals_by_action[$action])) {
                $totals_by_action[$action] += $count;
            }

            $totals_by_cat[$category] = ($totals_by_cat[$category] ?? 0) + $count;

            $rows[] = [
                'event_date'      => Fields::string($row, 'event_date'),
                'entities_id'     => $eid,
                'entity_name'     => $entity_names[$eid] ?? ('#' . $eid),
                'category'        => $category,
                'action'          => $action,
                'target_itemtype' => Fields::string($row, 'target_itemtype'),
                'event_count'     => $count,
            ];
        }

        arsort($totals_by_cat);

        return [
            'totals_by_action'   => $totals_by_action,
            'totals_by_category' => $totals_by_cat,
            'rows'               => $rows,
        ];
    }

    /**
     * Build a CSV report of aggregated compliance counters (with spreadsheet formula neutralization).
     */
    public static function exportCsv(
        ?string $from_date = null,
        ?string $to_date = null,
        ?int $entity_id = null,
    ): string {
        $summary = self::getSummary($from_date, $to_date, $entity_id);

        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['date', 'entity', 'category', 'action', 'itemtype', 'count'], ',', '"', '');

        foreach ($summary['rows'] as $row) {
            fputcsv(
                $stream,
                [
                    self::neutralizeCsvCell($row['event_date']),
                    self::neutralizeCsvCell($row['entity_name']),
                    self::neutralizeCsvCell($row['category']),
                    self::neutralizeCsvCell($row['action']),
                    self::neutralizeCsvCell($row['target_itemtype']),
                    (string) $row['event_count'],
                ],
                ',',
                '"',
                '',
            );
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    public static function displayDashboard(?string $from_date = null, ?string $to_date = null, ?int $entity_id = null): void
    {
        $summary = self::getSummary($from_date, $to_date, $entity_id);

        TemplateRenderer::getInstance()->display('@documentaliste/compliance.html.twig', [
            'summary'         => $summary,
            'from_date'       => $from_date ?? '',
            'to_date'         => $to_date ?? '',
            'entity_id'       => $entity_id,
            'entities'        => self::loadEntityNames(),
            'category_labels' => SensitiveContentDetector::getCategoryLabels(),
        ]);
    }

    public static function neutralizeCsvCell(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $trimmed = ltrim($value, " \t\r\n\0\x0B");
        if (
            in_array($value[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true)
            || ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true))
        ) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * @return array<int, string>
     */
    private static function loadEntityNames(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $entities = [];
        $rows     = $DB->request([
            'SELECT' => ['id', 'completename'],
            'FROM'   => Entity::getTable(),
            'ORDER'  => ['completename ASC'],
        ]);

        foreach ($rows as $row) {
            if (is_array($row)) {
                $entities[Fields::int($row, 'id')] = Fields::string($row, 'completename');
            }
        }

        return $entities;
    }
}
