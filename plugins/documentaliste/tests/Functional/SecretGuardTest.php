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
use Entity;
use Glpi\Tests\DbTestCase;
use GlpiPlugin\Documentaliste\EntityConfig;
use GlpiPlugin\Documentaliste\SecretGuard;
use GlpiPlugin\Documentaliste\SensitiveContentDetector;
use ITILFollowup;
use Ticket;
use TicketTask;

final class SecretGuardTest extends DbTestCase
{
    public function testEntityPolicyInheritsFromParent(): void
    {
        $this->login();
        $root_id  = getItemByTypeName('Entity', '_test_root_entity', true);
        $child_id = getItemByTypeName('Entity', '_test_child_1', true);

        // Default is off everywhere.
        $this->assertSame(EntityConfig::POLICY_OFF, EntityConfig::getEffectivePolicy($child_id));

        // Root = warn, child = inherit -> effective warn on child.
        $this->assertTrue(EntityConfig::saveForEntity($root_id, EntityConfig::POLICY_WARN));
        $this->assertSame(EntityConfig::POLICY_WARN, EntityConfig::getEffectivePolicy($child_id));

        // Child overrides with block.
        $this->assertTrue(EntityConfig::saveForEntity($child_id, EntityConfig::POLICY_BLOCK));
        $this->assertSame(EntityConfig::POLICY_BLOCK, EntityConfig::getEffectivePolicy($child_id));
    }

    public function testEntityConfigTabRenders(): void
    {
        $this->login();
        $root_id = getItemByTypeName('Entity', '_test_root_entity', true);
        $entity  = new Entity();
        $this->assertTrue($entity->getFromDB($root_id));

        $this->assertNotSame('', (new EntityConfig())->getTabNameForItem($entity));

        ob_start();
        $rendered = EntityConfig::displayTabContentForItem($entity);
        $html     = (string) ob_get_clean();

        $this->assertTrue($rendered);
        $this->assertStringContainsString('secret_policy', $html);
    }

    public function testWarnPolicyAllowsSaveAndWarnsWithoutLeakingSecret(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        EntityConfig::saveForEntity($entity_id, EntityConfig::POLICY_WARN);

        $secret = 'WarnOnly#Secret99';
        $ticket = new Ticket();
        $id     = $ticket->add([
            'name'        => 'Ticket avec mot de passe',
            'content'     => '<p>mot de passe: ' . $secret . '</p>',
            'entities_id' => $entity_id,
        ]);

        $this->assertIsInt($id);
        $this->assertGreaterThan(0, $id);

        $messages = $this->consumeSessionMessages(WARNING);
        $this->assertNotEmpty($messages);
        $joined = implode(' ', $messages);
        $this->assertStringContainsString(SensitiveContentDetector::TYPE_PASSWORD, $joined);
        $this->assertStringNotContainsString($secret, $joined);
    }

    public function testBlockPolicyRefusesTicketFollowupTaskAndUpdateWithoutLeakingSecret(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        EntityConfig::saveForEntity($entity_id, EntityConfig::POLICY_BLOCK);

        // Clean ticket is allowed.
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket propre',
            'content'     => 'Demande d acces imprimante.',
            'entities_id' => $entity_id,
        ]);
        $this->assertInstanceOf(Ticket::class, $ticket);

        // 1. Ticket add with secret is blocked.
        $secret_ticket = 'BlkTicket!42';
        $blocked_add   = (new Ticket())->add([
            'name'        => 'Acces VPN',
            'content'     => 'password: ' . $secret_ticket,
            'entities_id' => $entity_id,
        ]);
        $this->assertFalse($blocked_add);
        $this->assertBlockedWithoutSecret($secret_ticket, SensitiveContentDetector::TYPE_PASSWORD);

        // 2. Ticket update with secret is blocked.
        $secret_update = 'BlkUpdate!88';
        $this->assertFalse($ticket->update([
            'id'      => $ticket->getID(),
            'content' => 'mot de passe: ' . $secret_update,
        ]));
        $this->assertBlockedWithoutSecret($secret_update, SensitiveContentDetector::TYPE_PASSWORD);

        // 3. ITILFollowup with secret is blocked (entity resolved from parent Ticket).
        $secret_fup = 'BlkFollowup!77';
        $followup   = (new ITILFollowup())->add([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => '<p>mdp: ' . $secret_fup . '</p>',
        ]);
        $this->assertFalse($followup);
        $this->assertBlockedWithoutSecret($secret_fup, SensitiveContentDetector::TYPE_PASSWORD);

        // 4. TicketTask with secret is blocked (entity resolved from parent Ticket).
        $secret_task = 'BlkTask!55';
        $task        = (new TicketTask())->add([
            'tickets_id' => $ticket->getID(),
            'content'    => 'password: ' . $secret_task,
        ]);
        $this->assertFalse($task);
        $this->assertBlockedWithoutSecret($secret_task, SensitiveContentDetector::TYPE_PASSWORD);
    }

    public function testDocumentPreAddGuardsSmallTextAttachments(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        EntityConfig::saveForEntity($entity_id, EntityConfig::POLICY_BLOCK);

        // Small text attachment with secret -> blocked synchronously.
        $secret   = 'DocSecret!2026';
        $filename = uniqid('documentaliste_guard_', true) . '.txt';
        file_put_contents(GLPI_TMP_DIR . '/' . $filename, 'password: ' . $secret);

        $blocked = (new Document())->add([
            'filename'    => $filename,
            'entities_id' => $entity_id,
            '_filename'   => [$filename],
        ]);
        $this->assertFalse($blocked);
        $this->assertBlockedWithoutSecret($secret, SensitiveContentDetector::TYPE_PASSWORD);
        @unlink(GLPI_TMP_DIR . '/' . $filename);

        // Large text attachment (> 64 KiB) is NOT blocked synchronously (handled asynchronously by cron).
        $large_name = uniqid('documentaliste_large_', true) . '.txt';
        file_put_contents(
            GLPI_TMP_DIR . '/' . $large_name,
            str_repeat("ligne normale\n", 5000) . 'password: ' . $secret,
        );
        $this->assertGreaterThan(SecretGuard::MAX_SYNC_ATTACHMENT_BYTES, filesize(GLPI_TMP_DIR . '/' . $large_name));

        $allowed = $this->createItem(Document::class, [
            'filename'    => $large_name,
            'entities_id' => $entity_id,
            '_filename'   => [$large_name],
        ]);
        $this->assertInstanceOf(Document::class, $allowed);
    }

    private function assertBlockedWithoutSecret(string $secret, string $expected_category): void
    {
        $messages = $this->consumeSessionMessages(ERROR);
        $this->assertNotEmpty($messages);
        $joined = implode(' ', $messages);
        $this->assertStringContainsString($expected_category, $joined);
        $this->assertStringNotContainsString($secret, $joined);
    }

    /**
     * @return list<string>
     */
    private function consumeSessionMessages(int $level): array
    {
        $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'][$level] ?? [];
        unset($_SESSION['MESSAGE_AFTER_REDIRECT'][$level]);

        return is_array($messages) ? array_values(array_filter($messages, is_string(...))) : [];
    }
}
