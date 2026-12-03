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

use DBmysql;
use Glpi\Tests\DbTestCase;
use GlpiPlugin\Documentaliste\ApprovalRequest;
use GlpiPlugin\Documentaliste\ComplianceEvent;
use GlpiPlugin\Documentaliste\EntityConfig;
use GlpiPlugin\Documentaliste\SensitiveContentDetector;
use ITILFollowup;
use Ticket;

final class RedactAndComplianceTest extends DbTestCase
{
    public function testSubmitRedactedPublishesWithoutSecretAndRecordsComplianceCounter(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        EntityConfig::saveForEntity($entity_id, EntityConfig::POLICY_BLOCK);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket caviardage',
            'content'     => 'Incident standard',
            'entities_id' => $entity_id,
        ]);
        $this->assertInstanceOf(Ticket::class, $ticket);

        $secret = 'TopSecret!2026';
        $ok     = ApprovalRequest::submitRedacted(
            $ticket,
            ITILFollowup::class,
            'Acces serveur principal, mot de passe: ' . $secret,
        );
        $this->assertTrue($ok);

        // Followup was published with [REDACTED:PASSWORD] and without the secret.
        /** @var DBmysql $DB */
        global $DB;
        $rows = $DB->request([
            'FROM'  => ITILFollowup::getTable(),
            'WHERE' => [
                'itemtype' => Ticket::class,
                'items_id' => $ticket->getID(),
            ],
        ]);
        $this->assertSame(1, count($rows));
        $row = $rows->current();
        $this->assertIsArray($row);
        $this->assertStringContainsString('[REDACTED:PASSWORD]', (string) $row['content']);
        $this->assertStringNotContainsString($secret, (string) $row['content']);

        // Aggregated compliance counter recorded `redacted` for `password` with ZERO raw values.
        $summary = ComplianceEvent::getSummary(entity_id: $entity_id);
        $this->assertGreaterThanOrEqual(1, $summary['totals_by_action'][ComplianceEvent::ACTION_REDACTED]);
        $this->assertArrayHasKey(SensitiveContentDetector::TYPE_PASSWORD, $summary['totals_by_category']);
    }

    public function testComplianceDashboardAndCsvExportAggregateAllActions(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        EntityConfig::saveForEntity($entity_id, EntityConfig::POLICY_BLOCK);

        // Trigger a blocked Ticket add (increments `blocked` counter).
        $secret = 'NeverStored#42';
        $this->assertFalse((new Ticket())->add([
            'name'        => 'Acces',
            'content'     => 'password: ' . $secret,
            'entities_id' => $entity_id,
        ]));
        unset($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR]);

        // Also record a warned event to test aggregation.
        ComplianceEvent::record($entity_id, [SensitiveContentDetector::TYPE_IBAN], ComplianceEvent::ACTION_WARNED, Ticket::class);

        $summary = ComplianceEvent::getSummary(entity_id: $entity_id);
        $this->assertGreaterThanOrEqual(1, $summary['totals_by_action'][ComplianceEvent::ACTION_BLOCKED]);
        $this->assertGreaterThanOrEqual(1, $summary['totals_by_action'][ComplianceEvent::ACTION_WARNED]);

        // CSV export contains headers and categories, NEVER any raw secret.
        $csv = ComplianceEvent::exportCsv(entity_id: $entity_id);
        $this->assertStringContainsString('date,entity,category,action,itemtype,count', $csv);
        $this->assertStringContainsString('password,blocked', $csv);
        $this->assertStringContainsString('iban,warned', $csv);
        $this->assertStringNotContainsString($secret, $csv);

        // Dashboard renders cleanly.
        ob_start();
        ComplianceEvent::displayDashboard(entity_id: $entity_id);
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('DPO / RSSI compliance dashboard', $html);
        $this->assertStringContainsString('export=csv', $html);
        $this->assertStringNotContainsString($secret, $html);
    }
}
