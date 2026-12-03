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
use Document_Item;
use DocumentType;
use Glpi\Tests\DbTestCase;
use GlpiPlugin\Documentaliste\Analyzer;
use GlpiPlugin\Documentaliste\Description;
use GlpiPlugin\Documentaliste\NotificationHandler;
use GlpiPlugin\Documentaliste\SensitiveContentDetector;
use NotificationTargetTicket;
use Ticket;

final class NotificationTest extends DbTestCase
{
    public function testTicketNotificationTargetExposesSensitiveDocumentEvent(): void
    {
        $this->login();

        $target = new NotificationTargetTicket();
        $events = $target->getAllEvents();

        $this->assertArrayHasKey(NotificationHandler::EVENT_SENSITIVE_DOCUMENT, $events);
    }

    public function testTicketNotificationTargetPopulatesDocumentTagsWithoutLeakingSecrets(): void
    {
        $this->login();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket avec piece jointe sensible',
            'content'     => 'Contenu du ticket',
            'entities_id' => $entity_id,
        ]);
        $this->assertInstanceOf(Ticket::class, $ticket);

        // Authorize `.eml` uploads in GLPI's DocumentType allowlist for this test.
        $this->createItem(DocumentType::class, [
            'name'          => 'Email message',
            'ext'           => 'eml',
            'mime'          => 'message/rfc822',
            'is_uploadable' => 1,
        ]);

        $secret   = 'K9!SecretMail42';
        $filename = uniqid('documentaliste_notif_', true) . '.eml';
        $eml      = "From: user@example.invalid\r\nSubject: Acces VPN\r\n\r\nmot de passe: " . $secret;
        file_put_contents(GLPI_TMP_DIR . '/' . $filename, $eml);

        $document = $this->createItem(Document::class, [
            'filename'    => $filename,
            'entities_id' => $entity_id,
            '_filename'   => [$filename],
        ]);
        $this->assertInstanceOf(Document::class, $document);

        $this->createItem(Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => Ticket::class,
            'items_id'     => $ticket->getID(),
        ]);

        $description = Description::getForDocument($document->getID());
        $this->assertNotNull($description);
        $description->process(Analyzer::createDefault());

        $target = new NotificationTargetTicket($entity_id, NotificationHandler::EVENT_SENSITIVE_DOCUMENT, $ticket, [
            'documents_id' => $document->getID(),
        ]);
        $data = $target->getForTemplate(NotificationHandler::EVENT_SENSITIVE_DOCUMENT, [
            'documents_id'      => $document->getID(),
            'additionnaloption' => ['usertype' => NotificationTargetTicket::GLPI_USER],
        ]);

        $this->assertArrayHasKey(NotificationHandler::TAG_DESCRIPTION, $data);
        $this->assertArrayHasKey(NotificationHandler::TAG_SENSITIVITY, $data);
        $this->assertArrayHasKey(NotificationHandler::TAG_DETECTED_TYPES, $data);

        $top_description = (string) $data[NotificationHandler::TAG_DESCRIPTION];
        $this->assertStringContainsString('Email of', $top_description);
        $this->assertStringNotContainsString($secret, $top_description);
        $this->assertSame(
            Description::getSensitivityLabel(SensitiveContentDetector::LEVEL_SECRET),
            $data[NotificationHandler::TAG_SENSITIVITY],
        );
        $this->assertStringContainsString(
            SensitiveContentDetector::TYPE_PASSWORD,
            (string) $data[NotificationHandler::TAG_DETECTED_TYPES],
        );

        $this->assertArrayHasKey('documents', $data);
        $this->assertIsArray($data['documents']);
        $this->assertNotEmpty($data['documents']);
        $first_doc = $data['documents'][0];
        $this->assertIsArray($first_doc);
        $this->assertSame($top_description, $first_doc[NotificationHandler::TAG_DESCRIPTION]);
        $this->assertSame(
            Description::getSensitivityLabel(SensitiveContentDetector::LEVEL_SECRET),
            $first_doc[NotificationHandler::TAG_SENSITIVITY],
        );
    }
}
