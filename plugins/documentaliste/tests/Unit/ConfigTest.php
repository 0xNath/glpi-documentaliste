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
use GlpiPlugin\Documentaliste\Config;
use GlpiPlugin\Documentaliste\Describer\LocalDescriber;

final class ConfigTest extends GLPITestCase
{
    public function testSanitizeDefaults(): void
    {
        $clean = Config::sanitize([]);

        $this->assertSame(LocalDescriber::NAME, $clean[Config::KEY_DESCRIBER]);
        $this->assertSame(Analyzer::DEFAULT_MAX_FILE_SIZE, $clean[Config::KEY_MAX_FILE_SIZE]);
        $this->assertSame([], $clean[Config::KEY_EXCLUDED_ENTITIES]);
        $this->assertSame([], $clean[Config::KEY_EXCLUDED_MIME_TYPES]);
        $this->assertSame([], $clean[Config::KEY_OCR_LANGUAGES]);
    }

    public function testSanitizeConvertsMbAndClampsBounds(): void
    {
        $mb = Config::sanitize(['max_file_size_mb' => '10']);
        $this->assertSame(10 * 1024 * 1024, $mb[Config::KEY_MAX_FILE_SIZE]);

        $too_small = Config::sanitize([Config::KEY_MAX_FILE_SIZE => 10]);
        $this->assertSame(Config::MIN_FILE_SIZE, $too_small[Config::KEY_MAX_FILE_SIZE]);

        $too_big = Config::sanitize(['max_file_size_mb' => 99999]);
        $this->assertSame(Config::MAX_FILE_SIZE, $too_big[Config::KEY_MAX_FILE_SIZE]);
    }

    public function testSanitizeFiltersInvalidValues(): void
    {
        $clean = Config::sanitize([
            Config::KEY_DESCRIBER           => 'cloud-llm-not-allowed',
            Config::KEY_EXCLUDED_ENTITIES   => ['3', '1', '3', '-5', 'not-an-id'],
            Config::KEY_EXCLUDED_MIME_TYPES => "VIDEO/*\napplication/octet-stream\ninvalid mime\nvideo/*",
            Config::KEY_OCR_LANGUAGES       => ['fra', 'osd', 'eng', 'bad lang!', 'fra'],
            'update'                        => '1',
        ]);

        $this->assertSame(LocalDescriber::NAME, $clean[Config::KEY_DESCRIBER]);
        $this->assertSame([1, 3], $clean[Config::KEY_EXCLUDED_ENTITIES]);
        $this->assertSame(['application/octet-stream', 'video/*'], $clean[Config::KEY_EXCLUDED_MIME_TYPES]);
        $this->assertSame(['fra', 'eng'], $clean[Config::KEY_OCR_LANGUAGES]);
    }

    public function testConfigUpdateWhitelistsOnlyKnownKeys(): void
    {
        $stored = Config::configUpdate([
            'max_file_size_mb'              => '5',
            Config::KEY_EXCLUDED_ENTITIES   => [2],
            Config::KEY_EXCLUDED_MIME_TYPES => ['image/gif'],
            Config::KEY_OCR_LANGUAGES       => ['eng'],
            'update'                        => '1',
            '_glpi_csrf_token'              => 'secret-token',
        ]);

        $this->assertSame(Config::KEYS, array_keys($stored));
        $this->assertSame(5 * 1024 * 1024, $stored[Config::KEY_MAX_FILE_SIZE]);
        $this->assertSame('[2]', $stored[Config::KEY_EXCLUDED_ENTITIES]);
        $this->assertSame('["image\/gif"]', $stored[Config::KEY_EXCLUDED_MIME_TYPES]);
        $this->assertSame('["eng"]', $stored[Config::KEY_OCR_LANGUAGES]);
    }

    public function testIsMimeExcludedExactAndWildcard(): void
    {
        $patterns = ['application/pdf', 'video/*', 'audio/*'];

        $this->assertTrue(Config::isMimeExcluded('application/pdf', $patterns));
        $this->assertTrue(Config::isMimeExcluded('APPLICATION/PDF', $patterns));
        $this->assertTrue(Config::isMimeExcluded('video/mp4', $patterns));
        $this->assertTrue(Config::isMimeExcluded('audio/ogg', $patterns));
        $this->assertFalse(Config::isMimeExcluded('image/png', $patterns));
        $this->assertFalse(Config::isMimeExcluded('text/plain', $patterns));
        $this->assertFalse(Config::isMimeExcluded('', $patterns));
    }

    public function testIsEntityExcluded(): void
    {
        $this->assertTrue(Config::isEntityExcluded(2, [1, 2, 5]));
        $this->assertFalse(Config::isEntityExcluded(3, [1, 2, 5]));
        $this->assertFalse(Config::isEntityExcluded(0, []));
    }
}
