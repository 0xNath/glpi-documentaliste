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

use Document;
use Glpi\Tests\DbTestCase;
use GlpiPlugin\Documentaliste\Analyzer;
use GlpiPlugin\Documentaliste\Description;
use GlpiPlugin\Documentaliste\Profile as PluginProfile;
use GlpiPlugin\Documentaliste\SensitiveContentDetector;
use Profile as CoreProfile;

final class ProfileRightsTest extends DbTestCase
{
    public function testSuperAdminHasBothDedicatedRights(): void
    {
        $this->login();

        $this->assertTrue(Description::canView());
        $this->assertTrue(Description::canViewSensitivity());
    }

    public function testDescriptionTabAndSearchOptionsRespectDedicatedRights(): void
    {
        $this->login();

        $filename = uniqid('documentaliste_rights_', true) . '.txt';
        file_put_contents(GLPI_TMP_DIR . '/' . $filename, "imprimante imprimante\nmot de passe: X9#kLm2p");
        $document = $this->createItem(
            Document::class,
            [
                'filename'    => $filename,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                '_filename'   => [$filename],
            ],
        );
        $this->assertInstanceOf(Document::class, $document);

        $description = Description::getForDocument($document->getID());
        $this->assertNotNull($description);
        $description->process(Analyzer::createDefault());

        // 1. Full rights: tab + sensitivity + all 5 search options.
        $search_ids = array_column(Description::getSearchOptionsForDocument(), 'id');
        $this->assertContains(Description::SO_SUMMARY, $search_ids);
        $this->assertContains(Description::SO_SENSITIVITY, $search_ids);
        $this->assertContains(Description::SO_DETECTED, $search_ids);

        // 2. Description right ONLY (no sensitivity right): sees summary/keywords, NOT detected types.
        $_SESSION['glpiactiveprofile'][Description::RIGHT_SENSITIVITY] = 0;
        $this->assertTrue(Description::canView());
        $this->assertFalse(Description::canViewSensitivity());

        ob_start();
        $displayed = Description::displayTabContentForItem($document);
        $html      = (string) ob_get_clean();

        $this->assertTrue($displayed);
        $this->assertStringContainsString('imprimante', $html);
        $this->assertStringContainsString('[redacted]', $html);
        $this->assertStringNotContainsString(SensitiveContentDetector::TYPE_PASSWORD, $html);

        $search_ids = array_column(Description::getSearchOptionsForDocument(), 'id');
        $this->assertContains(Description::SO_SUMMARY, $search_ids);
        $this->assertContains(Description::SO_EXTRACTED_TEXT, $search_ids);
        $this->assertNotContains(Description::SO_SENSITIVITY, $search_ids);
        $this->assertNotContains(Description::SO_DETECTED, $search_ids);

        // 3. No description right at all: tab hidden, display returns false, search options empty.
        $_SESSION['glpiactiveprofile'][Description::RIGHT_NAME] = 0;
        $this->assertFalse(Description::canView());
        $this->assertFalse(Description::canViewSensitivity());
        $this->assertSame('', (new Description())->getTabNameForItem($document));
        $this->assertFalse(Description::displayTabContentForItem($document));
        $this->assertSame([], Description::getSearchOptionsForDocument());
    }

    public function testProfileTabRendersRightsMatrix(): void
    {
        $this->login();

        $profile = new CoreProfile();
        $this->assertTrue($profile->getFromDBByCrit(['name' => 'Super-Admin']));

        $this->assertNotSame('', (new PluginProfile())->getTabNameForItem($profile));

        ob_start();
        $rendered = PluginProfile::displayTabContentForItem($profile);
        $html     = (string) ob_get_clean();

        $this->assertTrue($rendered);
        $this->assertStringContainsString(Description::RIGHT_NAME, $html);
        $this->assertStringContainsString(Description::RIGHT_SENSITIVITY, $html);
    }
}
