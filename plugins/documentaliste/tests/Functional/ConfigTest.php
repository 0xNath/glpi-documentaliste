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

namespace GlpiPlugin\Documentaliste\Tests\Functional;

use Config as CoreConfig;
use Document;
use Glpi\Plugin\Hooks;
use Glpi\Tests\DbTestCase;
use GlpiPlugin\Documentaliste\Analyzer;
use GlpiPlugin\Documentaliste\ComplianceEvent;
use GlpiPlugin\Documentaliste\Config as PluginConfig;
use GlpiPlugin\Documentaliste\Describer\LocalDescriber;
use GlpiPlugin\Documentaliste\Description;
use GlpiPlugin\Documentaliste\Ocr\TesseractOcr;

final class ConfigTest extends DbTestCase
{
    public function testConfigPageAndComplianceHooksAreRegistered(): void
    {
        /** @var array<string, array<string, mixed>> $PLUGIN_HOOKS */
        global $PLUGIN_HOOKS;

        $this->assertSame('front/config.form.php', $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['documentaliste'] ?? null);
        $this->assertSame(
            ['admin' => ComplianceEvent::class],
            $PLUGIN_HOOKS[Hooks::MENU_TOADD]['documentaliste'] ?? null,
        );
        $this->assertArrayHasKey(
            'front/compliance.php',
            is_array($PLUGIN_HOOKS[Hooks::STATS]['documentaliste'] ?? null)
                ? $PLUGIN_HOOKS[Hooks::STATS]['documentaliste']
                : [],
        );

        $this->login();
        $menu = ComplianceEvent::getMenuContent();
        $this->assertSame('/plugins/documentaliste/front/compliance.php', $menu['page'] ?? null);
        $this->assertSame(ComplianceEvent::getIcon(), $menu['icon'] ?? null);
    }

    public function testConfigUpdatePersistsAndReadsBack(): void
    {
        $this->login();

        $values = PluginConfig::configUpdate([
            PluginConfig::KEY_DESCRIBER           => LocalDescriber::NAME,
            'max_file_size_mb'                    => 12,
            PluginConfig::KEY_EXCLUDED_ENTITIES   => [2, 5],
            PluginConfig::KEY_EXCLUDED_MIME_TYPES => "video/*\napplication/octet-stream",
            PluginConfig::KEY_OCR_LANGUAGES       => ['eng'],
        ]);
        CoreConfig::setConfigurationValues(PluginConfig::CONTEXT, $values);

        $all = PluginConfig::getAll();
        $this->assertSame(LocalDescriber::NAME, $all[PluginConfig::KEY_DESCRIBER]);
        $this->assertSame(12 * 1024 * 1024, $all[PluginConfig::KEY_MAX_FILE_SIZE]);
        $this->assertSame([2, 5], $all[PluginConfig::KEY_EXCLUDED_ENTITIES]);
        $this->assertSame(['application/octet-stream', 'video/*'], $all[PluginConfig::KEY_EXCLUDED_MIME_TYPES]);
        $this->assertSame(['eng'], $all[PluginConfig::KEY_OCR_LANGUAGES]);
    }

    public function testExcludedEntityIsNotQueuedNorAnalyzed(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);

        CoreConfig::setConfigurationValues(
            PluginConfig::CONTEXT,
            PluginConfig::configUpdate([
                PluginConfig::KEY_EXCLUDED_ENTITIES => [$entity_id],
            ]),
        );

        $document = $this->createTextDocument('Document dans une entité exclue.', $entity_id);

        // Hook must not have queued the document.
        $this->assertNull(Description::getForDocument($document->getID()));

        // Direct analysis must also skip it.
        $result = Analyzer::createDefault()->analyze($document);
        $this->assertSame(Description::STATUS_SKIPPED, $result->status);
    }

    public function testExcludedMimeTypeIsNotQueuedNorAnalyzed(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);

        CoreConfig::setConfigurationValues(
            PluginConfig::CONTEXT,
            PluginConfig::configUpdate([
                PluginConfig::KEY_EXCLUDED_MIME_TYPES => ['text/*'],
            ]),
        );

        $document = $this->createTextDocument('Document texte exclu par MIME.', $entity_id);

        $this->assertNull(Description::getForDocument($document->getID()));

        $result = Analyzer::createDefault()->analyze($document);
        $this->assertSame(Description::STATUS_SKIPPED, $result->status);
    }

    public function testConfigTabRenders(): void
    {
        $this->login();

        $core_config = new CoreConfig();
        $this->assertNotSame('', (new PluginConfig())->getTabNameForItem($core_config));

        ob_start();
        $rendered = PluginConfig::displayTabContentForItem($core_config);
        $html     = (string) ob_get_clean();

        $this->assertTrue($rendered);
        $this->assertStringContainsString('plugin:documentaliste', $html);
        $this->assertStringContainsString('max_file_size_mb', $html);
        $this->assertStringContainsString('excluded_mime_types', $html);
        // Compliance / statistics shortcut button is rendered.
        $this->assertStringContainsString('/plugins/documentaliste/front/compliance.php', $html);
        // Native GLPI Select2 multi-dropdown replaces raw <select multiple size="5">.
        $this->assertStringContainsString("name='excluded_entities[]'", $html);
        $this->assertStringContainsString('dropdown_excluded_entities', $html);
        $this->assertStringNotContainsString('size="5"', $html);
        // Explicit Tesseract detection status row.
        $this->assertStringContainsString('OCR engine (Tesseract)', $html);
        $binary = TesseractOcr::getBinaryPath();
        if ($binary !== null) {
            $this->assertStringContainsString('Detected', $html);
            $this->assertStringContainsString($binary, $html);
        } else {
            $this->assertStringContainsString('Not detected', $html);
        }
    }

    private function createTextDocument(string $contents, int $entity_id): Document
    {
        $filename = uniqid('documentaliste_cfg_', true) . '.txt';
        file_put_contents(GLPI_TMP_DIR . '/' . $filename, $contents);

        $document = $this->createItem(
            Document::class,
            [
                'filename'    => $filename,
                'entities_id' => $entity_id,
                '_filename'   => [$filename],
            ],
        );
        $this->assertInstanceOf(Document::class, $document);

        return $document;
    }
}
