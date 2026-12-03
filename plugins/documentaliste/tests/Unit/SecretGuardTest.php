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

namespace GlpiPlugin\Documentaliste\Tests\Unit;

use Glpi\Tests\GLPITestCase;
use GlpiPlugin\Documentaliste\EntityConfig;
use GlpiPlugin\Documentaliste\SecretGuard;
use GlpiPlugin\Documentaliste\SensitiveContentDetector;

final class SecretGuardTest extends GLPITestCase
{
    public function testHtmlToPlainTextPreservesLinesForDetection(): void
    {
        $html  = '<p>Acces serveur</p><p>mot de passe: <strong>P@ssw0rd99</strong></p>';
        $plain = SecretGuard::htmlToPlainText($html);

        $detected = (new SensitiveContentDetector())->detect($plain);
        $this->assertSame([SensitiveContentDetector::TYPE_PASSWORD], $detected);
    }

    public function testMessagesNameOnlyCategories(): void
    {
        $types = [SensitiveContentDetector::TYPE_PASSWORD, SensitiveContentDetector::TYPE_API_TOKEN];

        $warn  = SecretGuard::buildWarningMessage($types);
        $block = SecretGuard::buildBlockMessage($types);

        $this->assertStringContainsString('password, api_token', $warn);
        $this->assertStringContainsString('password, api_token', $block);
        $this->assertStringContainsString('password manager', $block);
    }

    public function testEntityPolicyNormalization(): void
    {
        $this->assertSame(EntityConfig::POLICY_WARN, EntityConfig::normalizePolicy('warn'));
        $this->assertSame(EntityConfig::POLICY_BLOCK, EntityConfig::normalizePolicy('block'));
        $this->assertSame(EntityConfig::POLICY_OFF, EntityConfig::normalizePolicy('off'));
        $this->assertSame(EntityConfig::POLICY_INHERIT, EntityConfig::normalizePolicy('invalid'));
        $this->assertSame(EntityConfig::POLICY_OFF, EntityConfig::normalizePolicy('inherit', false));
    }
}
