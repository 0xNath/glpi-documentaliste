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
use Glpi\Console\CommandLoader;
use Glpi\Tests\DbTestCase;
use GlpiPlugin\Documentaliste\Analyzer;
use GlpiPlugin\Documentaliste\Config as PluginConfig;
use GlpiPlugin\Documentaliste\Console\QueueAllCommand;
use GlpiPlugin\Documentaliste\Description;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class QueueAllCommandTest extends DbTestCase
{
    public function testCommandIsDiscoverableByGlpiCommandLoader(): void
    {
        $loader = new CommandLoader();
        $this->assertTrue($loader->has(QueueAllCommand::NAME));
        $this->assertInstanceOf(QueueAllCommand::class, $loader->get(QueueAllCommand::NAME));
    }

    public function testQueuesExistingDocumentsAndSkipsUpToDate(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);

        // 1. Pre-existing document without any description row (e.g. uploaded before plugin install).
        $missing = $this->createTextDocument('Ancien document sans description.', $entity_id);
        Description::removeForDocument($missing->getID());
        $this->assertNull(Description::getForDocument($missing->getID()));

        // 2. Document already analyzed at current Analyzer::VERSION (must be skipped).
        $up_to_date = $this->createTextDocument('Document déjà à jour.', $entity_id);
        $up_desc    = Description::getForDocument($up_to_date->getID());
        $this->assertNotNull($up_desc);
        $up_desc->process(Analyzer::createDefault());

        // 3. Document analyzed with an older analyzer_version (must be re-queued).
        $outdated      = $this->createTextDocument('Document analysé par une ancienne version.', $entity_id);
        $outdated_desc = Description::getForDocument($outdated->getID());
        $this->assertNotNull($outdated_desc);
        $this->assertTrue($outdated_desc->update([
            'id'               => $outdated_desc->getID(),
            'status'           => Description::STATUS_DONE,
            'analyzer_version' => Analyzer::VERSION - 1,
        ]));

        $tester = new CommandTester(new QueueAllCommand());
        $code   = $tester->execute(['--entity' => (string) $entity_id]);

        $this->assertSame(Command::SUCCESS, $code);

        $missing_desc = Description::getForDocument($missing->getID());
        $this->assertNotNull($missing_desc);
        $this->assertSame(Description::STATUS_PENDING, $missing_desc->fields['status']);

        $up_desc = Description::getForDocument($up_to_date->getID());
        $this->assertNotNull($up_desc);
        $this->assertSame(Description::STATUS_DONE, $up_desc->fields['status']);

        $outdated_desc = Description::getForDocument($outdated->getID());
        $this->assertNotNull($outdated_desc);
        $this->assertSame(Description::STATUS_PENDING, $outdated_desc->fields['status']);

        // Second run is idempotent: nothing newly queued.
        $stats = Description::queueExistingDocuments(entity_id: $entity_id);
        $this->assertSame(0, $stats['queued']);
        $this->assertGreaterThanOrEqual(2, $stats['skipped_pending']);
        $this->assertGreaterThanOrEqual(1, $stats['skipped_up_to_date']);
    }

    public function testRespectsExclusionsMaxSizeDryRunForceAndLimit(): void
    {
        $this->login();
        $root_entity  = getItemByTypeName('Entity', '_test_root_entity', true);
        $child_entity = getItemByTypeName('Entity', '_test_child_1', true);

        $normal   = $this->createTextDocument('Petit fichier normal.', $root_entity);
        $large    = $this->createTextDocument(str_repeat('X', 2048), $root_entity);
        $excluded = $this->createTextDocument('Fichier dans entité exclue.', $child_entity);

        Description::removeForDocument($normal->getID());
        Description::removeForDocument($large->getID());
        Description::removeForDocument($excluded->getID());

        CoreConfig::setConfigurationValues(
            PluginConfig::CONTEXT,
            PluginConfig::configUpdate([
                PluginConfig::KEY_MAX_FILE_SIZE     => 1024,
                PluginConfig::KEY_EXCLUDED_ENTITIES => [$child_entity],
            ]),
        );

        // Dry run does not write anything.
        $tester = new CommandTester(new QueueAllCommand());
        $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        $this->assertStringContainsString('[dry-run]', $tester->getDisplay());
        $this->assertNull(Description::getForDocument($normal->getID()));

        // Real run queues normal, skips large and excluded.
        $stats = Description::queueExistingDocuments();
        $this->assertGreaterThanOrEqual(1, $stats['queued']);
        $this->assertGreaterThanOrEqual(1, $stats['skipped_too_large']);
        $this->assertGreaterThanOrEqual(1, $stats['skipped_excluded']);

        $this->assertNotNull(Description::getForDocument($normal->getID()));
        $this->assertNull(Description::getForDocument($large->getID()));
        $this->assertNull(Description::getForDocument($excluded->getID()));

        // Process normal, then --force re-queues it.
        $normal_desc = Description::getForDocument($normal->getID());
        $this->assertNotNull($normal_desc);
        $normal_desc->process(Analyzer::createDefault());
        $this->assertTrue(Description::getForDocument($normal->getID())?->isDone());

        $this->assertSame(Command::SUCCESS, $tester->execute([
            '--entity' => (string) $root_entity,
            '--force'  => true,
            '--limit'  => '1',
        ]));
        $this->assertSame(Description::STATUS_PENDING, Description::getForDocument($normal->getID())?->fields['status']);
    }

    private function createTextDocument(string $contents, int $entity_id): Document
    {
        $filename = uniqid('documentaliste_q_', true) . '.txt';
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
