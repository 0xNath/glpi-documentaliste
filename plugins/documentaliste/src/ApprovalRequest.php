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

namespace GlpiPlugin\Documentaliste;

use CommonDBTM;
use CommonGLPI;
use DBmysql;
use Document;
use Document_Item;
use Glpi\Application\View\TemplateRenderer;
use GLPIKey;
use ITILFollowup;
use ITILSolution;
use NotificationEvent;
use Safe\Exceptions\JsonException;
use Session;
use Ticket;
use TicketTask;
use User;

use function Safe\json_decode;

/**
 * Admin exception / approval workflow for blocked sensitive content on tickets.
 *
 * When a user's followup, solution, task, or document is refused by SecretGuard,
 * they can submit an exception request directly on the ticket. The target payload
 * is stored encrypted via `GLPIKey` and wiped immediately once an admin approves
 * (replaying the target item with a one-shot bypass) or rejects the request.
 *
 * `$rightname` is deliberately NOT redeclared (untyped in GLPI 11, typed `string` in GLPI 12).
 */
final class ApprovalRequest extends CommonDBTM
{
    public const RIGHT_NAME = 'plugin_documentaliste_approve';

    public const STATUS_PENDING  = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const ALLOWED_TARGET_ITEMTYPES = [
        ITILFollowup::class,
        ITILSolution::class,
        TicketTask::class,
        Document::class,
    ];

    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_documentaliste_approvals';
    }

    public static function canView(): bool
    {
        return self::canApprove() || in_array(Session::haveRight(Ticket::$rightname, READ), [true, 1], true);
    }

    public static function canApprove(): bool
    {
        return in_array(Session::haveRight(self::RIGHT_NAME, UPDATE), [true, UPDATE], true);
    }

    public static function getTypeName($nb = 0): string
    {
        return _n('Sensitive data approval', 'Sensitive data approvals', $nb, 'documentaliste');
    }

    public static function getIcon(): string
    {
        return 'ti ti-shield-check';
    }

    /**
     * Submit a pending exception request for a ticket, encrypting the payload with `GLPIKey`.
     *
     * @param array<string, mixed> $payload
     * @param list<string>         $detected_types
     */
    public static function requestException(
        Ticket $ticket,
        string $target_itemtype,
        array $payload,
        array $detected_types,
        string $reason,
        int $requester_id,
    ): ?self {
        if (!in_array($target_itemtype, self::ALLOWED_TARGET_ITEMTYPES, true)) {
            return null;
        }

        $ticket_id = (int) $ticket->getID();
        if ($ticket_id <= 0) {
            return null;
        }

        $json      = json_encode($payload, JSON_THROW_ON_ERROR);
        $encrypted = (new GLPIKey())->encrypt($json);

        $request = new self();
        $id      = $request->add([
            'items_id'           => $ticket_id,
            'itemtype'           => Ticket::class,
            'entities_id'        => Fields::int($ticket->fields, 'entities_id'),
            'users_id_requester' => $requester_id,
            'target_itemtype'    => $target_itemtype,
            'detected_types'     => json_encode(array_values(array_unique($detected_types)), JSON_THROW_ON_ERROR),
            'reason'             => mb_substr(trim($reason), 0, 2000),
            'status'             => self::STATUS_PENDING,
            'users_id_validator' => 0,
            'decision_comment'   => null,
            'encrypted_payload'  => $encrypted,
        ]);

        if (!is_int($id) || $id <= 0 || !$request->getFromDB($id)) {
            return null;
        }

        NotificationEvent::raiseEvent(
            NotificationHandler::EVENT_APPROVAL_REQUESTED,
            $ticket,
            ['approvals_id' => $id],
        );

        return $request;
    }

    /**
     * Approve a pending request: decrypts the payload, replays the target item with a
     * one-shot SecretGuard bypass, wipes the encrypted payload immediately, and notifies.
     */
    public function approve(int $validator_id, string $comment = ''): bool
    {
        if (Fields::string($this->fields, 'status') !== self::STATUS_PENDING) {
            return false;
        }

        $encrypted = Fields::string($this->fields, 'encrypted_payload');
        if ($encrypted === '') {
            return false;
        }

        $decrypted = (new GLPIKey())->decrypt($encrypted);
        if (!is_string($decrypted) || $decrypted === '') {
            return false;
        }

        try {
            $payload = json_decode($decrypted, true);
        } catch (JsonException) {
            return false;
        }

        if (!is_array($payload)) {
            return false;
        }

        $target_itemtype = Fields::string($this->fields, 'target_itemtype');
        $ticket_id       = Fields::int($this->fields, 'items_id');
        $entities_id     = Fields::int($this->fields, 'entities_id');

        $created = SecretGuard::runBypassed(
            static fn(): bool => self::replayPayload($target_itemtype, $ticket_id, $entities_id, $payload),
        );

        if (!$created) {
            return false;
        }

        $updated = (bool) $this->update([
            'id'                 => $this->getID(),
            'status'             => self::STATUS_APPROVED,
            'users_id_validator' => $validator_id,
            'decision_comment'   => mb_substr(trim($comment), 0, 2000),
            'encrypted_payload'  => null,
        ]);

        if ($updated) {
            ComplianceEvent::record(
                $entities_id,
                $this->getDetectedTypes(),
                ComplianceEvent::ACTION_APPROVED,
                $target_itemtype,
            );
            $this->raiseDecidedEvent();
        }

        return $updated;
    }

    /**
     * Reject a pending request and immediately wipe the encrypted payload.
     */
    public function reject(int $validator_id, string $comment = ''): bool
    {
        if (Fields::string($this->fields, 'status') !== self::STATUS_PENDING) {
            return false;
        }

        $updated = (bool) $this->update([
            'id'                 => $this->getID(),
            'status'             => self::STATUS_REJECTED,
            'users_id_validator' => $validator_id,
            'decision_comment'   => mb_substr(trim($comment), 0, 2000),
            'encrypted_payload'  => null,
        ]);

        if ($updated) {
            ComplianceEvent::record(
                Fields::int($this->fields, 'entities_id'),
                $this->getDetectedTypes(),
                ComplianceEvent::ACTION_REJECTED,
                Fields::string($this->fields, 'target_itemtype'),
            );
            $this->raiseDecidedEvent();
        }

        return $updated;
    }

    /**
     * One-click "Redact & submit" helper: replaces only disallowed categories with
     * `[REDACTED:<TYPE>]` and publishes the target item directly without waiting for approval.
     */
    public static function submitRedacted(
        Ticket $ticket,
        string $target_itemtype,
        string $content,
    ): bool {
        if (!in_array($target_itemtype, [ITILFollowup::class, ITILSolution::class, TicketTask::class], true)) {
            return false;
        }

        $ticket_id = (int) $ticket->getID();
        if ($ticket_id <= 0 || trim($content) === '') {
            return false;
        }

        $detector   = new SensitiveContentDetector();
        $allowed    = Config::getAllowedCategories();
        $detected   = $detector->detect(SecretGuard::htmlToPlainText($content));
        $disallowed = array_values(array_diff($detected, $allowed));
        $redacted   = $detector->redactDisallowed($content, $allowed);

        $entities_id = Fields::int($ticket->fields, 'entities_id');
        $created     = self::replayPayload($target_itemtype, $ticket_id, $entities_id, ['content' => $redacted]);
        if ($created && $disallowed !== []) {
            ComplianceEvent::record($entities_id, $disallowed, ComplianceEvent::ACTION_REDACTED, $target_itemtype);
        }

        return $created;
    }

    /**
     * @return list<string>
     */
    public function getDetectedTypes(): array
    {
        $json = $this->fields['detected_types'] ?? null;
        if (!is_string($json) || $json === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, is_string(...)));
    }

    /**
     * @return list<self>
     */
    public static function getForTicket(int $tickets_id): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $rows = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'itemtype' => Ticket::class,
                'items_id' => $tickets_id,
            ],
            'ORDER'  => ['id DESC'],
        ]);

        $results = [];
        foreach ($rows as $row) {
            $item = new self();
            if (is_array($row) && $item->getFromDB(Fields::int($row, 'id'))) {
                $results[] = $item;
            }
        }

        return $results;
    }

    // ---------------------------------------------------------------------
    // UI (tab on Ticket)
    // ---------------------------------------------------------------------

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        if (!$item instanceof Ticket || (int) $item->getID() <= 0 || !self::canView()) {
            return '';
        }

        $count = count(self::getForTicket((int) $item->getID()));
        return self::createTabEntry(self::getTypeName(2), $count, null, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if (!$item instanceof Ticket || !self::canView()) {
            return false;
        }

        $ticket_id = (int) $item->getID();
        $rows      = [];
        foreach (self::getForTicket($ticket_id) as $request) {
            $requester_id = Fields::int($request->fields, 'users_id_requester');
            $validator_id = Fields::int($request->fields, 'users_id_validator');

            $rows[] = [
                'id'               => $request->getID(),
                'target_itemtype'  => Fields::string($request->fields, 'target_itemtype'),
                'detected_types'   => $request->getDetectedTypes(),
                'reason'           => Fields::string($request->fields, 'reason'),
                'status'           => Fields::string($request->fields, 'status'),
                'requester_name'   => self::getUserDisplayName($requester_id),
                'validator_name'   => $validator_id > 0 ? self::getUserDisplayName($validator_id) : '',
                'decision_comment' => Fields::string($request->fields, 'decision_comment'),
                'date_creation'    => Fields::string($request->fields, 'date_creation'),
            ];
        }

        TemplateRenderer::getInstance()->display('@documentaliste/approval_tab.html.twig', [
            'action'           => self::getFormURL(),
            'tickets_id'       => $ticket_id,
            'needs_csrf_token' => version_compare(GLPI_VERSION, '12.0.0', '<'),
            'can_approve'      => self::canApprove(),
            'requests'         => $rows,
            'target_types'     => [
                ITILFollowup::class => __('Followup', 'documentaliste'),
                ITILSolution::class => __('Solution', 'documentaliste'),
                TicketTask::class   => __('Task', 'documentaliste'),
            ],
        ]);

        return true;
    }

    // ---------------------------------------------------------------------

    /**
     * @param array<mixed> $payload
     */
    private static function replayPayload(
        string $target_itemtype,
        int $ticket_id,
        int $entities_id,
        array $payload,
    ): bool {
        if ($target_itemtype === ITILFollowup::class) {
            $input = [
                'itemtype' => Ticket::class,
                'items_id' => $ticket_id,
                'content'  => Fields::string($payload, 'content'),
            ];
            if (isset($payload['is_private'])) {
                $input['is_private'] = Fields::int($payload, 'is_private');
            }

            return (bool) (new ITILFollowup())->add($input);
        }

        if ($target_itemtype === ITILSolution::class) {
            return (bool) (new ITILSolution())->add([
                'itemtype' => Ticket::class,
                'items_id' => $ticket_id,
                'content'  => Fields::string($payload, 'content'),
            ]);
        }

        if ($target_itemtype === TicketTask::class) {
            $input = [
                'tickets_id' => $ticket_id,
                'content'    => Fields::string($payload, 'content'),
            ];
            if (isset($payload['is_private'])) {
                $input['is_private'] = Fields::int($payload, 'is_private');
            }

            return (bool) (new TicketTask())->add($input);
        }

        if ($target_itemtype === Document::class) {
            /** @var array<string, mixed> $doc_input */
            $doc_input = $payload + ['entities_id' => $entities_id];
            $doc       = new Document();
            $doc_id    = $doc->add($doc_input);
            if (!is_int($doc_id) || $doc_id <= 0) {
                return false;
            }

            (new Document_Item())->add([
                'documents_id' => $doc_id,
                'itemtype'     => Ticket::class,
                'items_id'     => $ticket_id,
            ]);

            return true;
        }

        return false;
    }

    private function raiseDecidedEvent(): void
    {
        $ticket = new Ticket();
        if ($ticket->getFromDB(Fields::int($this->fields, 'items_id'))) {
            NotificationEvent::raiseEvent(
                NotificationHandler::EVENT_APPROVAL_DECIDED,
                $ticket,
                ['approvals_id' => (int) $this->getID()],
            );
        }
    }

    private static function getUserDisplayName(int $users_id): string
    {
        if ($users_id <= 0) {
            return '';
        }

        $user = new User();
        if ($user->getFromDB($users_id)) {
            return Fields::string($user->fields, 'name');
        }

        return '#' . $users_id;
    }
}
