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

use CommonGLPI;
use Html;
use Profile as CoreProfile;
use Session;

/**
 * Dedicated rights tab on GLPI profiles.
 *
 * `$rightname` is deliberately NOT redeclared (untyped in GLPI 11, typed `string` in GLPI 12).
 */
final class Profile extends CommonGLPI
{
    public static function canView(): bool
    {
        return in_array(Session::haveRight(CoreProfile::$rightname, READ), [true, 1], true);
    }

    public static function canUpdate(): bool
    {
        return in_array(Session::haveRight(CoreProfile::$rightname, UPDATE), [true, UPDATE], true);
    }

    public static function getTypeName($nb = 0): string
    {
        return __('Documentaliste', 'documentaliste');
    }

    public static function getIcon(): string
    {
        return 'ti ti-file-description';
    }

    /**
     * Rights definitions for `Profile::displayRightsChoiceMatrix()`.
     *
     * @return list<array{
     *     field: string,
     *     label: string,
     *     rights: array<int, string>,
     * }>
     */
    public static function getAllRights(): array
    {
        return [
            [
                'field'  => Description::RIGHT_NAME,
                'label'  => __('Document descriptions', 'documentaliste'),
                'rights' => [
                    READ => __('Read'),
                ],
            ],
            [
                'field'  => Description::RIGHT_SENSITIVITY,
                'label'  => __('Sensitivity levels and detected sensitive content', 'documentaliste'),
                'rights' => [
                    READ => __('Read'),
                ],
            ],
            [
                'field'  => ApprovalRequest::RIGHT_NAME,
                'label'  => __('Approve sensitive data exception requests', 'documentaliste'),
                'rights' => [
                    UPDATE => __('Approve', 'documentaliste'),
                ],
            ],
        ];
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        if (!$item instanceof CoreProfile || (int) $item->getID() <= 0 || !self::canView()) {
            return '';
        }

        return self::createTabEntry(self::getTypeName(1), 0, null, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if (!$item instanceof CoreProfile || !self::canView()) {
            return false;
        }

        $profiles_id = (int) $item->getID();
        if ($profiles_id <= 0) {
            return false;
        }

        $profile = new CoreProfile();
        if (!$profile->getFromDB($profiles_id)) {
            return false;
        }

        $canedit = self::canUpdate();
        if ($canedit) {
            echo '<form method="post" action="' . htmlspecialchars(CoreProfile::getFormURL(), ENT_QUOTES, 'UTF-8') . '">';
        }

        $profile->displayRightsChoiceMatrix(
            self::getAllRights(),
            [
                'title'   => self::getTypeName(1),
                'canedit' => $canedit,
            ],
        );

        if ($canedit) {
            echo '<div class="center mt-3">';
            echo Html::hidden('id', ['value' => $profiles_id]);
            echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
            echo '</div>';
            Html::closeForm();
        }

        return true;
    }
}
