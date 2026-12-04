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
use Config as CoreConfig;
use DBConnection;
use DBmysql;
use Document;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Documentaliste\Describer\LocalDescriber;
use GlpiPlugin\Documentaliste\Ocr\TesseractOcr;
use Safe\Exceptions\JsonException;
use Session;

use function Safe\json_decode;
use function Safe\preg_match;
use function Safe\preg_split;

/**
 * Plugin configuration stored in GLPI's `glpi_configs` table under context `plugin:documentaliste`.
 *
 * `$rightname` is deliberately NOT redeclared (untyped in GLPI 11, typed `string` in GLPI 12).
 */
final class Config extends CommonGLPI
{
    public const CONTEXT = 'plugin:documentaliste';

    public const KEY_DESCRIBER           = 'describer';

    public const KEY_MAX_FILE_SIZE       = 'max_file_size';

    public const KEY_EXCLUDED_ENTITIES   = 'excluded_entities';

    public const KEY_EXCLUDED_MIME_TYPES = 'excluded_mime_types';

    public const KEY_OCR_LANGUAGES       = 'ocr_languages';

    public const KEY_ALLOWED_CATEGORIES  = 'allowed_categories';

    public const KEYS = [
        self::KEY_DESCRIBER,
        self::KEY_MAX_FILE_SIZE,
        self::KEY_EXCLUDED_ENTITIES,
        self::KEY_EXCLUDED_MIME_TYPES,
        self::KEY_OCR_LANGUAGES,
        self::KEY_ALLOWED_CATEGORIES,
    ];

    public const MIN_FILE_SIZE = 1024;

    public const MAX_FILE_SIZE = 512 * 1024 * 1024;

    public static function canView(): bool
    {
        return in_array(Session::haveRight(CoreConfig::$rightname, READ), [true, 1], true);
    }

    public static function canUpdate(): bool
    {
        return in_array(Session::haveRight(CoreConfig::$rightname, UPDATE), [true, UPDATE], true);
    }

    public static function getTypeName($nb = 0): string
    {
        return __('Documentaliste', 'documentaliste');
    }

    public static function getIcon(): string
    {
        return 'ti ti-file-description';
    }

    /**
     * Available describers (key => translated label).
     *
     * @return array<string, string>
     */
    public static function getAvailableDescribers(): array
    {
        return [
            LocalDescriber::NAME => __('Local (no AI)', 'documentaliste'),
        ];
    }

    /**
     * Read all plugin settings merged with defaults.
     *
     * Safely returns defaults when no database connection is active (e.g. unit tests).
     *
     * @return array{
     *     describer: string,
     *     max_file_size: int,
     *     excluded_entities: list<int>,
     *     excluded_mime_types: list<string>,
     *     ocr_languages: list<string>,
     *     allowed_categories: list<string>,
     * }
     */
    public static function getAll(): array
    {
        $raw = [];
        if (DBConnection::isDbAvailable()) {
            /** @var array<string, mixed> $values */
            $values = CoreConfig::getConfigurationValues(self::CONTEXT);
            $raw    = $values;
        }

        $describer = Fields::string($raw, self::KEY_DESCRIBER, LocalDescriber::NAME);
        if (!array_key_exists($describer, self::getAvailableDescribers())) {
            $describer = LocalDescriber::NAME;
        }

        $max_file_size = Fields::int($raw, self::KEY_MAX_FILE_SIZE, Analyzer::DEFAULT_MAX_FILE_SIZE);
        $max_file_size = max(self::MIN_FILE_SIZE, min(self::MAX_FILE_SIZE, $max_file_size));

        $excluded_entities   = self::decodeIntList($raw[self::KEY_EXCLUDED_ENTITIES] ?? null);
        $excluded_mime_types = self::decodeStringList($raw[self::KEY_EXCLUDED_MIME_TYPES] ?? null);

        $ocr_languages = array_key_exists(self::KEY_OCR_LANGUAGES, $raw)
            ? self::decodeStringList($raw[self::KEY_OCR_LANGUAGES])
            : TesseractOcr::DEFAULT_LANGUAGES;

        $allowed_categories = self::parseAllowedCategories(
            self::decodeStringList($raw[self::KEY_ALLOWED_CATEGORIES] ?? null),
        );

        return [
            self::KEY_DESCRIBER           => $describer,
            self::KEY_MAX_FILE_SIZE       => $max_file_size,
            self::KEY_EXCLUDED_ENTITIES   => $excluded_entities,
            self::KEY_EXCLUDED_MIME_TYPES => $excluded_mime_types,
            self::KEY_OCR_LANGUAGES       => $ocr_languages,
            self::KEY_ALLOWED_CATEGORIES  => $allowed_categories,
        ];
    }

    public static function getDescriber(): string
    {
        return self::getAll()[self::KEY_DESCRIBER];
    }

    public static function getMaxFileSize(): int
    {
        return self::getAll()[self::KEY_MAX_FILE_SIZE];
    }

    /**
     * @return list<int>
     */
    public static function getExcludedEntities(): array
    {
        return self::getAll()[self::KEY_EXCLUDED_ENTITIES];
    }

    /**
     * @return list<string>
     */
    public static function getExcludedMimeTypes(): array
    {
        return self::getAll()[self::KEY_EXCLUDED_MIME_TYPES];
    }

    /**
     * @return list<string>
     */
    public static function getOcrLanguages(): array
    {
        return self::getAll()[self::KEY_OCR_LANGUAGES];
    }

    /**
     * Categories explicitly allowed by the GLPI admin (empty by default: all detected
     * credentials and GDPR/PII categories are denied under the `block` policy).
     *
     * @return list<string>
     */
    public static function getAllowedCategories(): array
    {
        return self::getAll()[self::KEY_ALLOWED_CATEGORIES];
    }

    /**
     * @param list<int>|null $excluded_entities
     */
    public static function isEntityExcluded(int $entities_id, ?array $excluded_entities = null): bool
    {
        $excluded = $excluded_entities ?? self::getExcludedEntities();
        return in_array($entities_id, $excluded, true);
    }

    /**
     * Match a MIME type against excluded patterns (exact match or `type/*` prefix wildcard).
     *
     * @param list<string>|null $excluded_mime_types
     */
    public static function isMimeExcluded(string $mime, ?array $excluded_mime_types = null): bool
    {
        $normalized = strtolower(trim($mime));
        if ($normalized === '') {
            return false;
        }

        $patterns = $excluded_mime_types ?? self::getExcludedMimeTypes();
        foreach ($patterns as $pattern) {
            $pattern = strtolower(trim($pattern));
            if ($pattern === '') {
                continue;
            }

            if ($pattern === $normalized) {
                return true;
            }

            if (str_ends_with($pattern, '/*')) {
                $prefix = substr($pattern, 0, -1); // keep trailing '/'
                if (str_starts_with($normalized, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function isDocumentExcluded(Document $document): bool
    {
        $config = self::getAll();
        $entity = Fields::int($document->fields, 'entities_id');
        if (self::isEntityExcluded($entity, $config[self::KEY_EXCLUDED_ENTITIES])) {
            return true;
        }

        $mime = Fields::string($document->fields, 'mime');
        return self::isMimeExcluded($mime, $config[self::KEY_EXCLUDED_MIME_TYPES]);
    }

    /**
     * Validate and normalize raw form/API input into typed configuration values.
     *
     * @param array<mixed> $input
     *
     * @return array{
     *     describer: string,
     *     max_file_size: int,
     *     excluded_entities: list<int>,
     *     excluded_mime_types: list<string>,
     *     ocr_languages: list<string>,
     *     allowed_categories: list<string>,
     * }
     */
    public static function sanitize(array $input): array
    {
        $describer = Fields::string($input, self::KEY_DESCRIBER, LocalDescriber::NAME);
        if (!array_key_exists($describer, self::getAvailableDescribers())) {
            $describer = LocalDescriber::NAME;
        }

        if (isset($input['max_file_size_mb']) && is_numeric($input['max_file_size_mb'])) {
            $max_file_size = (int) round((float) $input['max_file_size_mb'] * 1024 * 1024);
        } elseif (isset($input[self::KEY_MAX_FILE_SIZE]) && is_numeric($input[self::KEY_MAX_FILE_SIZE])) {
            $max_file_size = (int) $input[self::KEY_MAX_FILE_SIZE];
        } else {
            $max_file_size = Analyzer::DEFAULT_MAX_FILE_SIZE;
        }

        $max_file_size = max(self::MIN_FILE_SIZE, min(self::MAX_FILE_SIZE, $max_file_size));

        $excluded_entities   = self::parseEntityIds($input[self::KEY_EXCLUDED_ENTITIES] ?? []);
        $excluded_mime_types = self::parseMimePatterns($input[self::KEY_EXCLUDED_MIME_TYPES] ?? []);
        $ocr_languages       = self::parseLanguageCodes($input[self::KEY_OCR_LANGUAGES] ?? []);
        $allowed_categories  = self::parseAllowedCategories($input[self::KEY_ALLOWED_CATEGORIES] ?? []);

        return [
            self::KEY_DESCRIBER           => $describer,
            self::KEY_MAX_FILE_SIZE       => $max_file_size,
            self::KEY_EXCLUDED_ENTITIES   => $excluded_entities,
            self::KEY_EXCLUDED_MIME_TYPES => $excluded_mime_types,
            self::KEY_OCR_LANGUAGES       => $ocr_languages,
            self::KEY_ALLOWED_CATEGORIES  => $allowed_categories,
        ];
    }

    /**
     * Callback invoked by GLPI core `Config::prepareInputForUpdate()` when saving our tab.
     *
     * Only whitelisted keys are returned so extra POST fields (e.g. `update`) are never stored.
     *
     * @param array<mixed> $input
     *
     * @return array<string, int|string>
     */
    public static function configUpdate(array $input): array
    {
        $clean = self::sanitize($input);

        return [
            self::KEY_DESCRIBER           => $clean[self::KEY_DESCRIBER],
            self::KEY_MAX_FILE_SIZE       => $clean[self::KEY_MAX_FILE_SIZE],
            self::KEY_EXCLUDED_ENTITIES   => json_encode($clean[self::KEY_EXCLUDED_ENTITIES], JSON_THROW_ON_ERROR),
            self::KEY_EXCLUDED_MIME_TYPES => json_encode($clean[self::KEY_EXCLUDED_MIME_TYPES], JSON_THROW_ON_ERROR),
            self::KEY_OCR_LANGUAGES       => json_encode($clean[self::KEY_OCR_LANGUAGES], JSON_THROW_ON_ERROR),
            self::KEY_ALLOWED_CATEGORIES  => json_encode($clean[self::KEY_ALLOWED_CATEGORIES], JSON_THROW_ON_ERROR),
        ];
    }

    // ---------------------------------------------------------------------
    // UI (tab on GLPI Setup > General)
    // ---------------------------------------------------------------------

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        if (!$item instanceof CoreConfig || !self::canView()) {
            return '';
        }

        return self::createTabEntry(self::getTypeName(1), 0, null, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if (!$item instanceof CoreConfig || !self::canView()) {
            return false;
        }

        $config           = self::getAll();
        $tesseract_binary = TesseractOcr::getBinaryPath();

        TemplateRenderer::getInstance()->display('@documentaliste/config.html.twig', [
            'action'                  => CoreConfig::getFormURL(),
            'context'                 => self::CONTEXT,
            'config_class'            => self::class,
            'needs_csrf_token'        => version_compare(GLPI_VERSION, '12.0.0', '<'),
            'can_edit'                => self::canUpdate(),
            'compliance_url'          => ComplianceEvent::canView() ? ComplianceEvent::getDashboardUrl() : null,
            'config'                  => $config,
            'max_file_size_mb'        => max(1, (int) round($config[self::KEY_MAX_FILE_SIZE] / (1024 * 1024))),
            'describers'              => self::getAvailableDescribers(),
            'entities'                => self::loadEntities(),
            'excluded_mime_text'      => implode("\n", $config[self::KEY_EXCLUDED_MIME_TYPES]),
            'tesseract_detected'      => $tesseract_binary !== null,
            'tesseract_binary'        => $tesseract_binary,
            'tesseract_search_dirs'   => TesseractOcr::getSearchDirs(),
            'available_ocr_languages' => $tesseract_binary !== null ? TesseractOcr::getAvailableLanguages() : [],
            'tesseract_version'       => $tesseract_binary !== null ? TesseractOcr::getInstalledVersion() : null,
            'category_labels'         => SensitiveContentDetector::getCategoryLabels(),
        ]);

        return true;
    }

    // ---------------------------------------------------------------------

    /**
     * @return array<int, string> entity id => completename
     */
    private static function loadEntities(): array
    {
        if (!DBConnection::isDbAvailable()) {
            return [];
        }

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

    /**
     * @return list<int>
     */
    private static function parseEntityIds(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : (is_string($raw) && $raw !== '' ? preg_split('/[\s,]+/', $raw) : []);
        $ids   = [];
        foreach ($items as $item) {
            if (is_numeric($item) && (int) $item >= 0) {
                $ids[] = (int) $item;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<string>
     */
    private static function parseMimePatterns(mixed $raw): array
    {
        $items    = is_array($raw) ? $raw : (is_string($raw) && $raw !== '' ? preg_split('/[\r\n,;]+/', $raw) : []);
        $patterns = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }

            $value = strtolower(trim((string) $item));
            if ($value !== '' && preg_match('#^[a-z0-9.+-]+/(?:\*|[a-z0-9.+-]+)$#', $value) === 1) {
                $patterns[] = $value;
            }
        }

        $patterns = array_values(array_unique($patterns));
        sort($patterns);

        return $patterns;
    }

    /**
     * @return list<string>
     */
    private static function parseLanguageCodes(mixed $raw): array
    {
        $items     = is_array($raw) ? $raw : (is_string($raw) && $raw !== '' ? preg_split('/[\s,+]+/', $raw) : []);
        $languages = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }

            $code = trim((string) $item);
            if ($code !== '' && $code !== 'osd' && preg_match('/^[a-zA-Z0-9_-]{2,20}$/', $code) === 1) {
                $languages[] = $code;
            }
        }

        return array_values(array_unique($languages));
    }

    /**
     * @return list<string>
     */
    private static function parseAllowedCategories(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : (is_string($raw) && $raw !== '' ? preg_split('/[\s,]+/', $raw) : []);
        $valid = [];
        foreach ($items as $item) {
            if (is_string($item) && in_array($item, SensitiveContentDetector::ALL_TYPES, true)) {
                $valid[] = $item;
            }
        }

        return array_values(array_unique($valid));
    }

    /**
     * @return list<int>
     */
    private static function decodeIntList(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        return self::parseEntityIds($decoded);
    }

    /**
     * @return list<string>
     */
    private static function decodeStringList(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, is_string(...)));
    }
}
