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

use Glpi\Plugin\Hooks;
use GlpiPlugin\Documentaliste\ApprovalRequest;
use GlpiPlugin\Documentaliste\ComplianceEvent;
use GlpiPlugin\Documentaliste\Config as PluginConfig;
use GlpiPlugin\Documentaliste\Description;
use GlpiPlugin\Documentaliste\DocumentListener;
use GlpiPlugin\Documentaliste\EntityConfig;
use GlpiPlugin\Documentaliste\NotificationHandler;
use GlpiPlugin\Documentaliste\Profile as PluginProfile;
use GlpiPlugin\Documentaliste\SecretGuard;

/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define('PLUGIN_DOCUMENTALISTE_VERSION', '0.2.0');

// Minimal GLPI version, inclusive
/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define('PLUGIN_DOCUMENTALISTE_MIN_GLPI_VERSION', '11.0.0');

// Maximum GLPI version, exclusive
/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define('PLUGIN_DOCUMENTALISTE_MAX_GLPI_VERSION', '12.0.99');

/**
 * Init hooks of the plugin.
 */
function plugin_init_documentaliste(): void
{
    /** @var array<string, array<string, mixed>> $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    // Queue documents for analysis whenever a file is added or replaced.
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['documentaliste'] = [
        Document::class => DocumentListener::onDocumentAdd(...),
    ];
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['documentaliste'] = [
        Document::class => DocumentListener::onDocumentUpdate(...),
    ];
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['documentaliste'] = [
        Document::class => DocumentListener::onDocumentPurge(...),
    ];

    // Notifications: expose document tags and raise "sensitive document added" on Ticket.
    $PLUGIN_HOOKS[Hooks::ITEM_GET_EVENTS]['documentaliste'] = [
        NotificationTargetTicket::class => NotificationHandler::onGetEvents(...),
    ];
    $PLUGIN_HOOKS[Hooks::ITEM_GET_DATA]['documentaliste'] = [
        NotificationTargetTicket::class  => NotificationHandler::onGetData(...),
        NotificationTargetChange::class  => NotificationHandler::onGetData(...),
        NotificationTargetProblem::class => NotificationHandler::onGetData(...),
    ];
    $PLUGIN_HOOKS[Description::HOOK_DESCRIBED]['documentaliste'] = [
        Description::class => NotificationHandler::onDocumentDescribed(...),
    ];

    // Synchronous sensitive-content guard (per-entity policy: off / warn / block).
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['documentaliste'] = [
        Ticket::class       => SecretGuard::onPreItemAdd(...),
        ITILFollowup::class => SecretGuard::onPreItemAdd(...),
        ITILSolution::class => SecretGuard::onPreItemAdd(...),
        TicketTask::class   => SecretGuard::onPreItemAdd(...),
        Document::class     => SecretGuard::onPreItemAdd(...),
    ];
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['documentaliste'] = [
        Ticket::class       => SecretGuard::onPreItemUpdate(...),
        ITILFollowup::class => SecretGuard::onPreItemUpdate(...),
        ITILSolution::class => SecretGuard::onPreItemUpdate(...),
        TicketTask::class   => SecretGuard::onPreItemUpdate(...),
        Document::class     => SecretGuard::onPreItemUpdate(...),
    ];

    // Configuration page (redirects to the Documentaliste tab in Setup > General).
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['documentaliste'] = 'front/config.form.php';

    // Compliance / statistics dashboard in Administration menu and Assistance > Statistics.
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['documentaliste'] = [
        'admin' => ComplianceEvent::class,
    ];
    $PLUGIN_HOOKS[Hooks::STATS]['documentaliste'] = [
        'front/compliance.php' => ComplianceEvent::getTypeName(1),
    ];

    // Tabs on Document, Config, Profile, Entity, and Ticket (exception approvals).
    Plugin::registerClass(Description::class, ['addtabon' => [Document::class]]);
    Plugin::registerClass(PluginConfig::class, ['addtabon' => [Config::class]]);
    Plugin::registerClass(PluginProfile::class, ['addtabon' => [Profile::class]]);
    Plugin::registerClass(EntityConfig::class, ['addtabon' => [Entity::class]]);
    Plugin::registerClass(ApprovalRequest::class, ['addtabon' => [Ticket::class]]);
}

/**
 * Get the name and the version of the plugin.
 *
 * @return array{
 *      name: string,
 *      version: string,
 *      author: string,
 *      license: string,
 *      homepage: string,
 *      requirements: array{
 *          glpi: array{
 *              min: string,
 *              max: string,
 *          }
 *      }
 * }
 */
function plugin_version_documentaliste(): array
{
    return [
        'name'           => 'Documentaliste',
        'version'        => PLUGIN_DOCUMENTALISTE_VERSION,
        'author'         => 'Documentaliste plugin team',
        'license'        => 'MIT',
        'homepage'       => '',
        'requirements'   => [
            'glpi' => [
                'min' => PLUGIN_DOCUMENTALISTE_MIN_GLPI_VERSION,
                'max' => PLUGIN_DOCUMENTALISTE_MAX_GLPI_VERSION,
            ],
        ],
    ];
}

/**
 * Check pre-requisites before install.
 */
function plugin_documentaliste_check_prerequisites(): bool
{
    if (!class_exists(ZipArchive::class)) {
        echo __('The PHP "zip" extension is required.', 'documentaliste');
        return false;
    }

    return true;
}

/**
 * Check configuration process.
 */
function plugin_documentaliste_check_config(bool $verbose = false): bool
{
    return true;
}
