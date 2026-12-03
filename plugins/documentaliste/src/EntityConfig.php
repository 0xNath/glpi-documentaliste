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
use DBConnection;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use Session;

/**
 * Per-entity secret guard policy (`off` / `warn` / `block` / `inherit`).
 *
 * `$rightname` is deliberately NOT redeclared (untyped in GLPI 11, typed `string` in GLPI 12).
 */
final class EntityConfig extends CommonDBTM
{
    public const POLICY_INHERIT = 'inherit';

    public const POLICY_OFF     = 'off';

    public const POLICY_WARN    = 'warn';

    public const POLICY_BLOCK   = 'block';

    private const MAX_ANCESTOR_DEPTH = 32;

    public static function canView(): bool
    {
        return in_array(Session::haveRight(Entity::$rightname, READ), [true, 1], true);
    }

    public static function canUpdate(): bool
    {
        return in_array(Session::haveRight(Entity::$rightname, UPDATE), [true, UPDATE], true);
    }

    public static function getTypeName($nb = 0): string
    {
        return __('Documentaliste', 'documentaliste');
    }

    public static function getIcon(): string
    {
        return 'ti ti-shield-lock';
    }

    /**
     * @return array<string, string>
     */
    public static function getAvailablePolicies(bool $include_inherit = true): array
    {
        $policies = [];
        if ($include_inherit) {
            $policies[self::POLICY_INHERIT] = __('Inheritance of the parent entity', 'documentaliste');
        }

        $policies[self::POLICY_OFF]   = __('Disabled (do not warn or block)', 'documentaliste');
        $policies[self::POLICY_WARN]  = __('Warn only (allow saving with a warning)', 'documentaliste');
        $policies[self::POLICY_BLOCK] = __('Block (refuse saving when sensitive data is detected)', 'documentaliste');

        return $policies;
    }

    public static function normalizePolicy(string $policy, bool $allow_inherit = true): string
    {
        $allowed = $allow_inherit
            ? [self::POLICY_INHERIT, self::POLICY_OFF, self::POLICY_WARN, self::POLICY_BLOCK]
            : [self::POLICY_OFF, self::POLICY_WARN, self::POLICY_BLOCK];

        return in_array($policy, $allowed, true)
            ? $policy
            : ($allow_inherit ? self::POLICY_INHERIT : self::POLICY_OFF);
    }

    /**
     * Raw configured policy for a single entity (without parent inheritance).
     */
    public static function getPolicyForEntity(int $entities_id): string
    {
        if ($entities_id < 0 || !DBConnection::isDbAvailable()) {
            return self::POLICY_INHERIT;
        }

        $config = new self();
        if (!$config->getFromDBByCrit(['entities_id' => $entities_id])) {
            return self::POLICY_INHERIT;
        }

        return self::normalizePolicy(Fields::string($config->fields, 'secret_policy', self::POLICY_INHERIT));
    }

    /**
     * Effective policy for an entity, walking up parent entities when set to `inherit`.
     * Defaults to `off` when no ancestor sets an explicit policy.
     */
    public static function getEffectivePolicy(int $entities_id): string
    {
        if ($entities_id < 0 || !DBConnection::isDbAvailable()) {
            return self::POLICY_OFF;
        }

        $current = $entities_id;
        $visited = [];
        for ($depth = 0; $depth < self::MAX_ANCESTOR_DEPTH; $depth++) {
            if (isset($visited[$current])) {
                break;
            }

            $visited[$current] = true;
            $policy            = self::getPolicyForEntity($current);
            if ($policy !== self::POLICY_INHERIT) {
                return $policy;
            }

            if ($current === 0) {
                break;
            }

            $entity = new Entity();
            if (!$entity->getFromDB($current)) {
                break;
            }

            $parent = Fields::int($entity->fields, 'entities_id', -1);
            if ($parent < 0 || $parent === $current) {
                break;
            }

            $current = $parent;
        }

        return self::POLICY_OFF;
    }

    public static function saveForEntity(int $entities_id, string $policy): bool
    {
        if ($entities_id < 0) {
            return false;
        }

        $clean = self::normalizePolicy($policy, $entities_id > 0);

        $existing = new self();
        if ($existing->getFromDBByCrit(['entities_id' => $entities_id])) {
            return (bool) $existing->update([
                'id'            => $existing->getID(),
                'entities_id'   => $entities_id,
                'secret_policy' => $clean,
            ]);
        }

        return (bool) (new self())->add([
            'entities_id'   => $entities_id,
            'secret_policy' => $clean,
        ]);
    }

    // ---------------------------------------------------------------------
    // UI (tab on Administration > Entities)
    // ---------------------------------------------------------------------

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        if (!$item instanceof Entity || !self::canView()) {
            return '';
        }

        return self::createTabEntry(self::getTypeName(1), 0, null, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if (!$item instanceof Entity || !self::canView()) {
            return false;
        }

        $entities_id = (int) $item->getID();
        $is_root     = $entities_id === 0;
        $raw_policy  = self::getPolicyForEntity($entities_id);
        $effective   = self::getEffectivePolicy($entities_id);
        $policies    = self::getAvailablePolicies(!$is_root);

        TemplateRenderer::getInstance()->display('@documentaliste/entity_config.html.twig', [
            'action'           => self::getFormURL(),
            'entities_id'      => $entities_id,
            'needs_csrf_token' => version_compare(GLPI_VERSION, '12.0.0', '<'),
            'can_edit'         => self::canUpdate(),
            'policy'           => $is_root && $raw_policy === self::POLICY_INHERIT ? self::POLICY_OFF : $raw_policy,
            'effective_label'  => $policies[$effective] ?? $effective,
            'policies'         => $policies,
        ]);

        return true;
    }
}
