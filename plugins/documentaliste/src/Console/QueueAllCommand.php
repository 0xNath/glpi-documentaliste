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

namespace GlpiPlugin\Documentaliste\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Documentaliste\Description;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Queue existing GLPI documents for Documentaliste analysis.
 *
 * GLPI requires all plugin commands to live under the `plugins:<plugin_key>:` namespace.
 */
final class QueueAllCommand extends AbstractCommand
{
    public const NAME = 'plugins:documentaliste:queue-all';

    protected function configure(): void
    {
        parent::configure();

        $this->setName(self::NAME);
        $this->setDescription(__('Queue existing GLPI documents for Documentaliste analysis', 'documentaliste'));

        $this->addOption(
            'force',
            'f',
            InputOption::VALUE_NONE,
            __('Re-queue documents even if they already have an up-to-date description', 'documentaliste'),
        );
        $this->addOption(
            'entity',
            'e',
            InputOption::VALUE_REQUIRED,
            __('Restrict to a single entity ID', 'documentaliste'),
        );
        $this->addOption(
            'limit',
            'l',
            InputOption::VALUE_REQUIRED,
            __('Maximum number of documents to queue in this run', 'documentaliste'),
        );
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            __('Report how many documents would be queued without modifying the database', 'documentaliste'),
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $force   = (bool) $input->getOption('force');
        $dry_run = (bool) $input->getOption('dry-run');

        $entity_option = $input->getOption('entity');
        $entity_id     = null;
        if ($entity_option !== null) {
            if (!is_numeric($entity_option) || (int) $entity_option < 0) {
                $output->writeln('<error>' . __('Option --entity must be a non-negative integer.', 'documentaliste') . '</error>');
                return Command::INVALID;
            }

            $entity_id = (int) $entity_option;
        }

        $limit_option = $input->getOption('limit');
        $limit        = null;
        if ($limit_option !== null) {
            if (!is_numeric($limit_option) || (int) $limit_option <= 0) {
                $output->writeln('<error>' . __('Option --limit must be a positive integer.', 'documentaliste') . '</error>');
                return Command::INVALID;
            }

            $limit = (int) $limit_option;
        }

        $stats = Description::queueExistingDocuments(
            force: $force,
            entity_id: $entity_id,
            limit: $limit,
            dry_run: $dry_run,
        );

        $prefix = $dry_run ? '[dry-run] ' : '';
        $output->writeln(sprintf(
            '<info>%s%s</info>',
            $prefix,
            sprintf(
                __('Queued: %d | Already pending: %d | Up to date: %d | Excluded: %d | Too large: %d', 'documentaliste'),
                $stats['queued'],
                $stats['skipped_pending'],
                $stats['skipped_up_to_date'],
                $stats['skipped_excluded'],
                $stats['skipped_too_large'],
            ),
        ));

        return Command::SUCCESS;
    }
}
