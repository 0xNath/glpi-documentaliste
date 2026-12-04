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
use GlpiPlugin\Documentaliste\Analyzer;
use GlpiPlugin\Documentaliste\Description;
use GlpiPlugin\Documentaliste\Extractor\EmlExtractor;
use GlpiPlugin\Documentaliste\Extractor\ExtractedContent;
use GlpiPlugin\Documentaliste\SensitiveContentDetector;

final class EmlExtractorTest extends GLPITestCase
{
    /** @var list<string> */
    private array $files = [];

    public function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        $this->files = [];
        parent::tearDown();
    }

    public function testSupportsEmlAndRfc822(): void
    {
        $extractor = new EmlExtractor();

        $this->assertTrue($extractor->supports('message/rfc822', ''));
        $this->assertTrue($extractor->supports('application/octet-stream', 'eml'));
        $this->assertFalse($extractor->supports('text/plain', 'txt'));
    }

    public function testPlainTextEmailWithEncodedAndFoldedHeaders(): void
    {
        $eml = implode("\r\n", [
            'From: Alice <alice@example.invalid>',
            'To: Support <support@example.invalid>',
            'Date: Thu, 03 Dec 2026 10:15:00 +0100',
            'Subject: =?UTF-8?B?UmVub3V2ZWxsZW1lbnQgY2VydGlmaWNhdA==?=',
            ' serveur',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Bonjour, merci de renouveler le certificat du serveur principal.',
        ]);

        $path    = $this->tmpEml($eml);
        $content = (new EmlExtractor())->extract($path, 'message/rfc822');

        $this->assertSame(ExtractedContent::KIND_EMAIL, $content->kind);
        $this->assertSame(0, $content->metadata['attachments']);
        $this->assertStringContainsString('Renouvellement certificat serveur', $content->text);
        $this->assertStringContainsString('Alice <alice@example.invalid>', $content->text);
        $this->assertStringContainsString('renouveler le certificat', $content->text);
    }

    public function testMultipartAlternativePrefersPlainAndCountsAttachments(): void
    {
        $eml = implode("\r\n", [
            'From: bob@example.invalid',
            'To: team@example.invalid',
            'Subject: Inventaire imprimantes',
            'Content-Type: multipart/mixed; boundary="MIX"',
            '',
            '--MIX',
            'Content-Type: multipart/alternative; boundary="ALT"',
            '',
            '--ALT',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('Texte brut imprimante reseau.'),
            '--ALT',
            'Content-Type: text/html; charset=UTF-8',
            '',
            '<html><body><p>Version HTML ignoree</p></body></html>',
            '--ALT--',
            '--MIX',
            'Content-Type: application/pdf; name="facture.pdf"',
            'Content-Disposition: attachment; filename="facture.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('%PDF-1.4 fake'),
            '--MIX--',
        ]);

        $path    = $this->tmpEml($eml);
        $content = (new EmlExtractor())->extract($path, 'message/rfc822');

        $this->assertSame(1, $content->metadata['attachments']);
        $this->assertStringContainsString('Texte brut imprimante reseau.', $content->text);
        $this->assertStringNotContainsString('Version HTML ignoree', $content->text);
    }

    public function testHtmlOnlyEmailStripsScriptsAndStyles(): void
    {
        $eml = implode("\r\n", [
            'Subject: Alerte sauvegarde',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            '<html><head><style>body { color: red; }</style><script>alert(1)</script></head>'
            . '<body><p>La sauvegarde du serveur a =C3=A9chou=C3=A9.</p></body></html>',
        ]);

        $path    = $this->tmpEml($eml);
        $content = (new EmlExtractor())->extract($path, 'message/rfc822');

        $this->assertStringContainsString('La sauvegarde du serveur a échoué.', $content->text);
        $this->assertStringNotContainsString('color: red', $content->text);
        $this->assertStringNotContainsString('alert(1)', $content->text);
    }

    public function testEmailWithPasswordRedactsSecretFromSummaryAndKeywords(): void
    {
        $secret = 'N0tLeaked#2026';
        $eml    = implode("\r\n", [
            'From: ops@example.invalid',
            'To: support@example.invalid',
            'Subject: Acces pare-feu sauvegarde',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Bonjour,',
            'Voici les identifiants du pare-feu sauvegarde sauvegarde :',
            'login: adminops',
            'mot de passe: ' . $secret,
        ]);

        $path   = $this->tmpEml($eml);
        $result = Analyzer::createDefault()->analyzeFile($path, 'acces.eml', 'message/rfc822');

        $this->assertSame(Description::STATUS_DONE, $result->status);
        $this->assertStringContainsString('Email of', $result->summary);
        $this->assertContains(SensitiveContentDetector::TYPE_PASSWORD, $result->detected_types);
        $this->assertContains(SensitiveContentDetector::TYPE_EMAIL, $result->detected_types);
        $this->assertSame(SensitiveContentDetector::LEVEL_SECRET, $result->sensitivity);
        $this->assertContains('sauvegarde', $result->keywords);

        $this->assertStringNotContainsString($secret, $result->summary);
        $this->assertStringNotContainsString($secret, implode(' ', $result->keywords));
        $this->assertNotContains('adminops', $result->keywords);
        $this->assertNotContains('notleaked', $result->keywords);
    }

    public function testMultipartAlternativeFallsBackToNestedHtmlWhenPlainIsBlank(): void
    {
        $eml = implode("\r\n", [
            'Subject: =?ISO-8859-1?Q?Facture_n=B0_42?= =?UTF-8?B?IC0gQ2xpZW50?=',
            'Content-Type: multipart/alternative; boundary="ALT"',
            '',
            '--ALT',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            '   ',
            '--ALT',
            'Content-Type: multipart/related; boundary="REL"',
            '',
            '--REL',
            'Content-Type: text/html; charset=UTF-8',
            '',
            '<html><body><p>Contenu HTML de secours.</p></body></html>',
            '--REL',
            'Content-Type: image/png; name="logo.png"',
            'Content-Disposition: inline; filename="logo.png"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('fake-png-bytes'),
            '--REL--',
            '--ALT--',
        ]);

        $path    = $this->tmpEml($eml);
        $content = (new EmlExtractor())->extract($path, 'message/rfc822');

        $this->assertStringContainsString('Facture n° 42 - Client', $content->text);
        $this->assertStringContainsString('Contenu HTML de secours.', $content->text);
        $this->assertSame(1, $content->metadata['attachments']);
    }

    public function testMalformedBase64AndQuotedPrintableDoNotFail(): void
    {
        $eml = implode("\r\n", [
            'Subject: =?UNKNOWN-CHARSET?B?Zm9v?= test',
            'Content-Type: multipart/mixed; boundary="MIX"',
            '',
            '--MIX',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            '!!!not-valid-base64!!!',
            '--MIX',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            'Ligne malformee =ZZ ok.',
            '--MIX--',
        ]);

        $path    = $this->tmpEml($eml);
        $content = (new EmlExtractor())->extract($path, 'message/rfc822');

        $this->assertSame(ExtractedContent::KIND_EMAIL, $content->kind);
        $this->assertStringContainsString('Ligne malformee =ZZ ok.', $content->text);
    }

    public function testBoundaryFloodingAndOversizedAttachmentRemainBounded(): void
    {
        $parts = [
            'Subject: Stress test',
            'Content-Type: multipart/mixed; boundary="B"',
            '',
        ];
        for ($i = 0; $i < 80; $i++) {
            $parts[] = '--B';
            $parts[] = 'Content-Type: application/octet-stream; name="bin' . $i . '.dat"';
            $parts[] = 'Content-Disposition: attachment; filename="bin' . $i . '.dat"';
            $parts[] = '';
            $parts[] = str_repeat('A', 1024);
        }

        $parts[] = '--B--';

        $path    = $this->tmpEml(implode("\r\n", $parts));
        $content = (new EmlExtractor())->extract($path, 'message/rfc822');

        $this->assertSame(ExtractedContent::KIND_EMAIL, $content->kind);
        $this->assertLessThanOrEqual(50, $content->metadata['attachments']);
    }

    private function tmpEml(string $contents): string
    {
        $path = GLPI_TMP_DIR . '/' . uniqid('documentaliste_eml_', true) . '.eml';
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return $path;
    }
}
