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
use GlpiPlugin\Documentaliste\SensitiveContentDetector;
use PHPUnit\Framework\Attributes\DataProvider;

final class SensitiveContentDetectorTest extends GLPITestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function textProvider(): iterable
    {
        yield 'empty' => ['', []];
        yield 'harmless' => ['Bonjour, mon imprimante ne fonctionne plus depuis ce matin.', []];
        yield 'word password alone' => ['Je ne me souviens plus de mon mot de passe.', []];
        yield 'fr password' => ["Identifiant : jdupont\nMot de passe : Sup3rS3cret!", [SensitiveContentDetector::TYPE_PASSWORD]];
        yield 'en password' => ['login=admin password=hunter22', [SensitiveContentDetector::TYPE_PASSWORD]];
        yield 'mdp' => ['mdp: azerty123', [SensitiveContentDetector::TYPE_PASSWORD]];
        yield 'private key' => ["-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n", [SensitiveContentDetector::TYPE_PRIVATE_KEY]];
        yield 'rsa private key' => ['-----BEGIN RSA PRIVATE KEY-----', [SensitiveContentDetector::TYPE_PRIVATE_KEY]];
        yield 'aws key' => ['key AKIAIOSFODNN7EXAMPLE here', [SensitiveContentDetector::TYPE_API_TOKEN]];
        yield 'github token' => ['ghp_' . str_repeat('a1B2', 9), [SensitiveContentDetector::TYPE_API_TOKEN]];
        yield 'github fine-grained token' => ['github_pat_' . str_repeat('a1B2_', 9), [SensitiveContentDetector::TYPE_API_TOKEN]];
        yield 'bearer token' => ['Authorization: Bearer ' . str_repeat('AbCd1234', 4), [SensitiveContentDetector::TYPE_API_TOKEN]];
        yield 'jwt token' => ['eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV', [SensitiveContentDetector::TYPE_API_TOKEN]];
        yield 'gcp key' => ['AIza' . str_repeat('A1b2_', 7), [SensitiveContentDetector::TYPE_API_TOKEN]];
        yield 'azure account key' => ['AccountKey=' . str_repeat('AbCd1234', 6) . '==', [SensitiveContentDetector::TYPE_API_TOKEN]];
        yield 'connection string' => ['postgres://admin:S3cretPass@db.internal:5432/glpi', [SensitiveContentDetector::TYPE_CONNECTION_STRING]];
        yield 'valid iban' => ['IBAN FR76 3000 6000 0112 3456 7890 189', [SensitiveContentDetector::TYPE_IBAN]];
        yield 'valid iban lowercase dashed' => ['iban fr76-3000-6000-0112-3456-7890-189', [SensitiveContentDetector::TYPE_IBAN]];
        yield 'invalid iban' => ['IBAN FR76 3000 6000 0112 3456 7890 188', []];
        yield 'invalid iban check digit 99' => ['IBAN FR99 3000 6000 0112 3456 7890 163', []];
        yield 'iban containing luhn-valid digits is not a card' => ['IBAN FR51 4111 1111 1111 1111 0000 000', [SensitiveContentDetector::TYPE_IBAN]];
        yield 'valid card' => ['CB 4111 1111 1111 1111', [SensitiveContentDetector::TYPE_CREDIT_CARD]];
        yield 'valid mastercard 2-series' => ['CB 2221 0000 0000 0009', [SensitiveContentDetector::TYPE_CREDIT_CARD]];
        yield 'valid amex' => ['CB 3782 8224 6310 005', [SensitiveContentDetector::TYPE_CREDIT_CARD]];
        yield 'invalid card' => ['N° 4111 1111 1111 1112', []];
        yield 'luhn unix ms timestamp is not a card' => ['Timestamp 1733275200009', []];
        yield 'luhn yyyymmddhhmmss timestamp is not a card' => ['Export 20261204032001', []];
        yield 'luhn french siret is not a card' => ['SIRET 73282932000074', []];
        yield 'luhn ticket id is not a card' => ['Ticket #1000000000000008', []];
        yield 'valid nir' => ['NIR 1 85 05 78 006 084 91', [SensitiveContentDetector::TYPE_NIR]];
        yield 'valid nir corsica 2A' => ['NIR 2 85 05 2A 006 084 82', [SensitiveContentDetector::TYPE_NIR]];
        yield 'valid nir corsica 2B' => ['NIR 1 85 05 2B 006 084 62', [SensitiveContentDetector::TYPE_NIR]];
        yield 'valid nir corsica 2b dashed' => ['NIR 1-85-05-2b-006-084-62', [SensitiveContentDetector::TYPE_NIR]];
        yield 'invalid nir corsica 2B key' => ['NIR 1 85 05 2B 006 084 63', []];
        yield 'invalid nir key 00' => ['NIR 1 85 05 78 006 084 00', []];
        yield 'invalid nir' => ['NIR 1 85 05 78 006 084 99', []];
        yield 'email' => ['Contact jean.dupont@example.org merci', [SensitiveContentDetector::TYPE_EMAIL]];
        yield 'phone number is phone not card' => ['Tel 01 23 45 67 89', [SensitiveContentDetector::TYPE_PHONE]];
        yield 'birth date fr' => ['Date de naissance : 15/03/1985', [SensitiveContentDetector::TYPE_BIRTH_DATE]];
        yield 'birth date en' => ['DOB: 1985-03-15', [SensitiveContentDetector::TYPE_BIRTH_DATE]];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('textProvider')]
    public function testDetect(string $text, array $expected): void
    {
        $this->assertSame($expected, (new SensitiveContentDetector())->detect($text));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function redactProvider(): iterable
    {
        yield 'password and login' => [
            "Identifiant : jdupont\nMot de passe : Ete2026Paris\nMerci",
            "Identifiant [login]\n[password]\nMerci",
            ['jdupont', 'Ete2026Paris', 'Paris'],
        ];
        yield 'private key block' => [
            "avant\n-----BEGIN RSA PRIVATE KEY-----\nMIIEabc\n-----END RSA PRIVATE KEY-----\naprès",
            "avant\n[private_key]\naprès",
            ['MIIEabc'],
        ];
        yield 'token' => ['clé AKIAIOSFODNN7EXAMPLE ok', 'clé [api_token] ok', ['AKIAIOSFODNN7EXAMPLE']];
        yield 'connection string' => [
            'DSN postgres://admin:S3cretPass@db.internal:5432/glpi ok',
            'DSN [connection_string] ok',
            ['S3cretPass'],
        ];
        yield 'valid nir' => ['NIR 1 85 05 78 006 084 91 ok', 'NIR [nir] ok', ['006 084']];
        yield 'email and phone' => [
            'Mail alice@example.org tel 06 12 34 56 78',
            'Mail [email] tel [phone]',
            ['alice@example.org', '06 12 34 56 78'],
        ];
        yield 'birth date' => ['Date de naissance : 15/03/1985.', '[birth_date].', ['15/03/1985']];
        yield 'valid iban only' => [
            'A FR76 3000 6000 0112 3456 7890 189 B FR76 3000 6000 0112 3456 7890 188',
            'A [iban] B FR76 3000 6000 0112 3456 7890 188',
            ['7890 189'],
        ];
        yield 'card' => ['CB 4111 1111 1111 1111.', 'CB [credit_card].', ['4111']];
        yield 'overlapping secrets preserve offsets with utf8' => [
            'Accès : Mot de passe : alice@example.org et DSN postgres://admin:S3cretPass@db.internal:5432/glpi fin.',
            'Accès : [password] et DSN [connection_string] fin.',
            ['alice@example.org', 'S3cretPass'],
        ];
        yield 'harmless text untouched' => ['Imprimante en panne', 'Imprimante en panne', []];
    }

    public function testRedactDisallowedPreservesAllowedSpansWhenPatternsOverlap(): void
    {
        $detector = new SensitiveContentDetector();

        // Allowed connection_string must not have its user@host mangled by the email pattern,
        // while a standalone email right after it is still redacted.
        $dsn_text = 'DSN postgres://admin:S3cretPass@db.internal:5432/glpi contact bob@example.org';
        $redacted = $detector->redactDisallowed($dsn_text, [SensitiveContentDetector::TYPE_CONNECTION_STRING]);
        $this->assertSame(
            'DSN postgres://admin:S3cretPass@db.internal:5432/glpi contact [REDACTED:EMAIL]',
            $redacted,
        );

        // Allowed IBAN containing Luhn-valid Visa digits must not be partially redacted as credit_card.
        $iban_text     = 'IBAN FR51 4111 1111 1111 1111 0000 000 CB 4111 1111 1111 1111';
        $redacted_iban = $detector->redactDisallowed($iban_text, [SensitiveContentDetector::TYPE_IBAN]);
        $this->assertSame(
            'IBAN FR51 4111 1111 1111 1111 0000 000 CB [REDACTED:CREDIT_CARD]',
            $redacted_iban,
        );
    }

    /**
     * @param list<string> $leaks
     */
    #[DataProvider('redactProvider')]
    public function testRedact(string $text, string $expected, array $leaks): void
    {
        $redacted = (new SensitiveContentDetector())->redact($text);

        $this->assertSame($expected, $redacted);
        foreach ($leaks as $leak) {
            $this->assertStringNotContainsString($leak, $redacted);
        }
    }

    public function testLevel(): void
    {
        $this->assertSame(SensitiveContentDetector::LEVEL_NONE, SensitiveContentDetector::getLevel([]));
        $this->assertSame(
            SensitiveContentDetector::LEVEL_PERSONAL,
            SensitiveContentDetector::getLevel([SensitiveContentDetector::TYPE_IBAN]),
        );
        $this->assertSame(
            SensitiveContentDetector::LEVEL_SECRET,
            SensitiveContentDetector::getLevel([SensitiveContentDetector::TYPE_IBAN, SensitiveContentDetector::TYPE_PASSWORD]),
        );
    }
}
