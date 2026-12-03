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
use DBmysql;
use Glpi\Tests\DbTestCase;
use GlpiPlugin\Documentaliste\ApprovalRequest;
use GlpiPlugin\Documentaliste\Config as PluginConfig;
use GlpiPlugin\Documentaliste\EntityConfig;
use GlpiPlugin\Documentaliste\NotificationHandler;
use GlpiPlugin\Documentaliste\SensitiveContentDetector;
use ITILFollowup;
use ITILSolution;
use NotificationTargetTicket;
use Session;
use Ticket;

final class ApprovalWorkflowTest extends DbTestCase
{
    public function testApprovalNotificationEventsAreRegistered(): void
    {
        $this->login();

        $events = (new NotificationTargetTicket())->getAllEvents();
        $this->assertArrayHasKey(NotificationHandler::EVENT_APPROVAL_REQUESTED, $events);
        $this->assertArrayHasKey(NotificationHandler::EVENT_APPROVAL_DECIDED, $events);
    }

    public function testItilSolutionAndAllowlistAreEnforced(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        EntityConfig::saveForEntity($entity_id, EntityConfig::POLICY_BLOCK);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket pour test solution',
            'content'     => 'Incident reseau standard',
            'entities_id' => $entity_id,
        ]);
        $this->assertInstanceOf(Ticket::class, $ticket);

        // By default, all GDPR/PII and credential categories are denied (allowed_categories = []).
        $this->assertSame([], PluginConfig::getAllowedCategories());

        // ITILSolution with email is blocked when email is not in allowed_categories.
        $blocked_email = (new ITILSolution())->add([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Contactez support.client@example.org',
        ]);
        $this->assertFalse($blocked_email);
        unset($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR]);

        // Admin explicitly allows `email`, while credentials remain denied.
        CoreConfig::setConfigurationValues(
            PluginConfig::CONTEXT,
            PluginConfig::configUpdate([
                PluginConfig::KEY_ALLOWED_CATEGORIES => [SensitiveContentDetector::TYPE_EMAIL],
            ]),
        );

        // ITILSolution with email alone now succeeds.
        $allowed_email = (new ITILSolution())->add([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Contactez support.client@example.org',
        ]);
        $this->assertIsInt($allowed_email);
        $this->assertGreaterThan(0, $allowed_email);

        // ITILSolution with a connection string is still blocked (credentials denied by default).
        $secret_dsn  = 'postgres://admin:SuperSecret99@db.local:5432/prod';
        $blocked_dsn = (new ITILSolution())->add([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'DSN ' . $secret_dsn,
        ]);
        $this->assertFalse($blocked_dsn);
        $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? [];
        unset($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR]);
        $joined = implode(' ', is_array($messages) ? array_filter($messages, is_string(...)) : []);
        $this->assertStringContainsString(SensitiveContentDetector::TYPE_CONNECTION_STRING, $joined);
        $this->assertStringNotContainsString('SuperSecret99', $joined);
    }

    public function testApprovalRequestEncryptsReplaysAndWipesOnApprove(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        EntityConfig::saveForEntity($entity_id, EntityConfig::POLICY_BLOCK);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket avec exception RGPD',
            'content'     => 'Demande de remboursement',
            'entities_id' => $entity_id,
        ]);
        $this->assertInstanceOf(Ticket::class, $ticket);

        $iban    = 'FR76 3000 6000 0112 3456 7890 189';
        $content = 'IBAN client pour remboursement : ' . $iban;
        $user_id = (int) Session::getLoginUserID();

        // Direct followup is blocked by SecretGuard.
        $this->assertFalse((new ITILFollowup())->add([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => $content,
        ]));
        unset($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR]);

        // User submits an exception request on the ticket.
        $request = ApprovalRequest::requestException(
            $ticket,
            ITILFollowup::class,
            ['content' => $content],
            [SensitiveContentDetector::TYPE_IBAN],
            'Required for accounting refund',
            $user_id,
        );
        $this->assertInstanceOf(ApprovalRequest::class, $request);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fields['status']);

        // Raw IBAN must NOT be stored in clear in the database.
        $stored_payload = (string) $request->fields['encrypted_payload'];
        $this->assertNotSame('', $stored_payload);
        $this->assertStringNotContainsString($iban, $stored_payload);

        // Ticket tab renders categories and approve/reject controls, NEVER the raw IBAN.
        $this->assertNotSame('', (new ApprovalRequest())->getTabNameForItem($ticket));
        ob_start();
        $rendered = ApprovalRequest::displayTabContentForItem($ticket);
        $html     = (string) ob_get_clean();
        $this->assertTrue($rendered);
        $this->assertStringContainsString(SensitiveContentDetector::TYPE_IBAN, $html);
        $this->assertStringNotContainsString($iban, $html);

        // Admin approves: followup is created via one-shot bypass and encrypted payload is wiped.
        $this->assertTrue(ApprovalRequest::canApprove());
        $this->assertTrue($request->approve($user_id, 'Validated by DPO'));

        $reloaded = new ApprovalRequest();
        $this->assertTrue($reloaded->getFromDB($request->getID()));
        $this->assertSame(ApprovalRequest::STATUS_APPROVED, $reloaded->fields['status']);
        $this->assertEmpty($reloaded->fields['encrypted_payload']);

        /** @var DBmysql $DB */
        global $DB;
        $followups = $DB->request([
            'FROM'  => ITILFollowup::getTable(),
            'WHERE' => [
                'itemtype' => Ticket::class,
                'items_id' => $ticket->getID(),
            ],
        ]);
        $this->assertSame(1, count($followups));
    }

    public function testApprovalRequestRejectWipesPayloadWithoutPublishing(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        EntityConfig::saveForEntity($entity_id, EntityConfig::POLICY_BLOCK);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket rejet exception',
            'content'     => 'Demande',
            'entities_id' => $entity_id,
        ]);
        $this->assertInstanceOf(Ticket::class, $ticket);

        $user_id = (int) Session::getLoginUserID();
        $request = ApprovalRequest::requestException(
            $ticket,
            ITILFollowup::class,
            ['content' => 'NIR 1 85 05 78 006 084 36'],
            [SensitiveContentDetector::TYPE_NIR],
            'Not actually needed',
            $user_id,
        );
        $this->assertInstanceOf(ApprovalRequest::class, $request);

        $this->assertTrue($request->reject($user_id, 'Use secure HR portal instead'));

        $reloaded = new ApprovalRequest();
        $this->assertTrue($reloaded->getFromDB($request->getID()));
        $this->assertSame(ApprovalRequest::STATUS_REJECTED, $reloaded->fields['status']);
        $this->assertEmpty($reloaded->fields['encrypted_payload']);

        /** @var DBmysql $DB */
        global $DB;
        $followups = $DB->request([
            'FROM'  => ITILFollowup::getTable(),
            'WHERE' => [
                'itemtype' => Ticket::class,
                'items_id' => $ticket->getID(),
            ],
        ]);
        $this->assertSame(0, count($followups));
    }
}
