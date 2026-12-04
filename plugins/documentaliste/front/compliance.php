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

use GlpiPlugin\Documentaliste\ComplianceEvent;
use GlpiPlugin\Documentaliste\Fields;

Session::checkLoginUser();

if (!ComplianceEvent::canView()) {
    Html::displayRightError();
}

$from_date = Fields::string($_GET, 'from_date') ?: null;
$to_date   = Fields::string($_GET, 'to_date') ?: null;
$entity_id = isset($_GET['entities_id']) && $_GET['entities_id'] !== '' && is_numeric($_GET['entities_id'])
    ? (int) $_GET['entities_id']
    : null;

if (Fields::string($_GET, 'export') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="documentaliste-compliance.csv"');
    echo ComplianceEvent::exportCsv($from_date, $to_date, $entity_id);
    exit;
}

Html::header(ComplianceEvent::getTypeName(1), $_SERVER['PHP_SELF'], 'admin', ComplianceEvent::class);
ComplianceEvent::displayDashboard($from_date, $to_date, $entity_id);
Html::footer();
