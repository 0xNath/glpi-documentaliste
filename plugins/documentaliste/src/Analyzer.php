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

use Document;
use GlpiPlugin\Documentaliste\Describer\DescriberInterface;
use GlpiPlugin\Documentaliste\Describer\LocalDescriber;
use GlpiPlugin\Documentaliste\Extractor\ExtractorInterface;
use GlpiPlugin\Documentaliste\Extractor\ExtractorRegistry;
use RuntimeException;

use function Safe\filesize;

/**
 * Extraction + description pipeline for one file.
 */
final readonly class Analyzer
{
    public const DEFAULT_MAX_FILE_SIZE = 20 * 1024 * 1024;

    /**
     * Version of the extraction + description logic. BUMP IT whenever stored results
     * would differ (new extractor, OCR, redaction rules...): older results are then
     * no longer reused by deduplication, and get re-analyzed by the automatic action.
     *
     * 1: initial version; 2: OCR + redaction before keyword extraction;
     * 3: redaction placeholders excluded from keywords;
     * 4: structured EML email extraction;
     * 5: extended credential and GDPR/PII detection;
     * 6: card IIN/BIN filtering, IBAN check-digit bounds, span-based redaction, EML hardening;
     * 7: store redacted extracted_text for full-text Document search.
     */
    public const VERSION = 7;

    /**
     * @param list<int>    $excluded_entities
     * @param list<string> $excluded_mime_types
     */
    public function __construct(
        private ExtractorRegistry $extractors,
        private DescriberInterface $describer,
        private int $max_file_size = self::DEFAULT_MAX_FILE_SIZE,
        private array $excluded_entities = [],
        private array $excluded_mime_types = [],
    ) {}

    public static function createDefault(): self
    {
        $config = Config::getAll();

        // TODO (milestone 4): pick the describer from $config[Config::KEY_DESCRIBER]
        // (local LLM running on the GLPI server only) with LocalDescriber as fallback.
        return new self(
            ExtractorRegistry::createDefault($config[Config::KEY_OCR_LANGUAGES]),
            new LocalDescriber(new SensitiveContentDetector()),
            $config[Config::KEY_MAX_FILE_SIZE],
            $config[Config::KEY_EXCLUDED_ENTITIES],
            $config[Config::KEY_EXCLUDED_MIME_TYPES],
        );
    }

    public function analyze(Document $document): DescriptionResult
    {
        $entities_id = Fields::int($document->fields, 'entities_id');
        if (Config::isEntityExcluded($entities_id, $this->excluded_entities)) {
            return DescriptionResult::skipped(__('Document entity is excluded from analysis.', 'documentaliste'), $this->describer->getName());
        }

        $filepath = Fields::string($document->fields, 'filepath');
        if ($filepath === '') {
            return DescriptionResult::skipped(__('Document has no file.', 'documentaliste'), $this->describer->getName());
        }

        return $this->analyzeFile(
            GLPI_DOC_DIR . '/' . $filepath,
            Fields::string($document->fields, 'filename', basename($filepath)),
            Fields::string($document->fields, 'mime'),
        );
    }

    /**
     * @throws RuntimeException when the file is missing or unreadable
     */
    public function analyzeFile(string $path, string $filename, string $mime): DescriptionResult
    {
        if (Config::isMimeExcluded($mime, $this->excluded_mime_types)) {
            return DescriptionResult::skipped(__('File type is excluded from analysis.', 'documentaliste'), $this->describer->getName());
        }

        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('File not found or not readable.');
        }

        if (filesize($path) > $this->max_file_size) {
            return DescriptionResult::skipped(__('File too large to be analyzed.', 'documentaliste'), $this->describer->getName());
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $extractor = $this->extractors->find(strtolower($mime), $extension);
        if (!$extractor instanceof ExtractorInterface) {
            return DescriptionResult::skipped(__('Unsupported file type.', 'documentaliste'), $this->describer->getName());
        }

        return $this->describer->describe($extractor->extract($path, $mime), $filename);
    }
}
