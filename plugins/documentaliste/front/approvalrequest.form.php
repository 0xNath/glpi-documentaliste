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

use GlpiPlugin\Documentaliste\ApprovalRequest;
use GlpiPlugin\Documentaliste\Fields;
use GlpiPlugin\Documentaliste\SecretGuard;
use GlpiPlugin\Documentaliste\SensitiveContentDetector;

Session::checkLoginUser();

$action = Fields::string($_POST, 'action');
$user_id = (int) Session::getLoginUserID();

if ($action === 'redact_submit') {
    $tickets_id      = Fields::int($_POST, 'tickets_id');
    $target_itemtype = Fields::string($_POST, 'target_itemtype');
    $content         = Fields::string($_POST, 'content');

    $ticket = new Ticket();
    if ($tickets_id > 0 && $ticket->getFromDB($tickets_id) && $ticket->can($tickets_id, READ)) {
        if (ApprovalRequest::submitRedacted($ticket, $target_itemtype, $content)) {
            Session::addMessageAfterRedirect(__('Redacted content published on the ticket.', 'documentaliste'));
        }
    }
} elseif ($action === 'request') {
    $tickets_id      = Fields::int($_POST, 'tickets_id');
    $target_itemtype = Fields::string($_POST, 'target_itemtype');
    $content         = Fields::string($_POST, 'content');
    $reason          = Fields::string($_POST, 'reason');

    $ticket = new Ticket();
    if ($tickets_id > 0 && $ticket->getFromDB($tickets_id) && $ticket->can($tickets_id, READ)) {
        $detected = (new SensitiveContentDetector())->detect(SecretGuard::htmlToPlainText($content));
        $created  = ApprovalRequest::requestException(
            $ticket,
            $target_itemtype,
            ['content' => $content],
            $detected,
            $reason,
            $user_id,
        );
        if ($created instanceof ApprovalRequest) {
            Session::addMessageAfterRedirect(__('Exception request submitted for administrator approval.', 'documentaliste'));
        }
    }
} elseif ($action === 'approve' || $action === 'reject') {
    if (!ApprovalRequest::canApprove()) {
        Session::addMessageAfterRedirect(__('You do not have permission to decide approval requests.', 'documentaliste'), false, ERROR);
        Html::back();
    }

    $id      = Fields::int($_POST, 'id');
    $comment = Fields::string($_POST, 'decision_comment');
    $request = new ApprovalRequest();

    if ($id > 0 && $request->getFromDB($id)) {
        $ok = $action === 'approve'
            ? $request->approve($user_id, $comment)
            : $request->reject($user_id, $comment);

        if ($ok) {
            Session::addMessageAfterRedirect(
                $action === 'approve'
                    ? __('Exception request approved and content published.', 'documentaliste')
                    : __('Exception request rejected and payload wiped.', 'documentaliste'),
            );
        }
    }
}

Html::back();
