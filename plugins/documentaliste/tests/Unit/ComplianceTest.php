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
use GlpiPlugin\Documentaliste\ComplianceEvent;
use GlpiPlugin\Documentaliste\SensitiveContentDetector;

final class ComplianceTest extends GLPITestCase
{
    public function testRedactDisallowedReplacesOnlyDisallowedCategories(): void
    {
        $detector = new SensitiveContentDetector();
        $text     = 'Contact alice@example.org, mot de passe: S3cret#99, IBAN FR76 3000 6000 0112 3456 7890 189';

        // With no allowed categories: email, password, and IBAN are all replaced with [REDACTED:<TYPE>].
        $all_redacted = $detector->redactDisallowed($text, []);
        $this->assertStringContainsString('[REDACTED:EMAIL]', $all_redacted);
        $this->assertStringContainsString('[REDACTED:PASSWORD]', $all_redacted);
        $this->assertStringContainsString('[REDACTED:IBAN]', $all_redacted);
        $this->assertStringNotContainsString('alice@example.org', $all_redacted);
        $this->assertStringNotContainsString('S3cret#99', $all_redacted);
        $this->assertStringNotContainsString('7890 189', $all_redacted);

        // With `email` allowed: email is preserved, while password and IBAN are still redacted.
        $partial = $detector->redactDisallowed($text, [SensitiveContentDetector::TYPE_EMAIL]);
        $this->assertStringContainsString('alice@example.org', $partial);
        $this->assertStringContainsString('[REDACTED:PASSWORD]', $partial);
        $this->assertStringContainsString('[REDACTED:IBAN]', $partial);
        $this->assertStringNotContainsString('S3cret#99', $partial);
    }

    public function testNeutralizeCsvCellPreventsFormulaInjection(): void
    {
        $this->assertSame("'=CMD()", ComplianceEvent::neutralizeCsvCell('=CMD()'));
        $this->assertSame("'+1+1", ComplianceEvent::neutralizeCsvCell('+1+1'));
        $this->assertSame("'-1", ComplianceEvent::neutralizeCsvCell('-1'));
        $this->assertSame("'@SUM(A1)", ComplianceEvent::neutralizeCsvCell('@SUM(A1)'));
        $this->assertSame("'\t=CMD()", ComplianceEvent::neutralizeCsvCell("\t=CMD()"));
        $this->assertSame("'\r=CMD()", ComplianceEvent::neutralizeCsvCell("\r=CMD()"));
        $this->assertSame("'\n=CMD()", ComplianceEvent::neutralizeCsvCell("\n=CMD()"));
        $this->assertSame("'  =CMD()", ComplianceEvent::neutralizeCsvCell('  =CMD()'));
        $this->assertSame('', ComplianceEvent::neutralizeCsvCell(''));
        $this->assertSame('Root entity', ComplianceEvent::neutralizeCsvCell('Root entity'));
    }
}
