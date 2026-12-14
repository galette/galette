<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use Galette\Core\FeatureFlagManager;
use Galette\Core\Preferences;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Feature flags status console command
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:feature:status',
    description: 'List all feature flags and their status'
)]
class FeatureStatus extends AbstractCommand
{
    /**
     * Constructor
     *
     * @param string       $basepath    Base path to Galette installation
     * @param ?Preferences $preferences Preferences holding the stored flags, once Galette is installed
     */
    public function __construct(string $basepath, private readonly ?Preferences $preferences = null)
    {
        parent::__construct($basepath);
    }

    /**
     * Command execution
     *
     * @param InputInterface  $input  Input interface
     * @param OutputInterface $output Output interface
     *
     * @return int Command exit code
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln([
            '<info><href=https://galette.eu>Galette</> Feature Flags Status</info>',
            '<info>===================================</info>',
            ''
        ]);

        $io = new SymfonyStyle($input, $output);
        $featureFlags = new FeatureFlagManager($this->preferences);

        // Get all flags with their status
        $allFlags = $featureFlags->getAllFlagsWithStatus();
        $registryFlags = $featureFlags->getRegistryFlags();

        if ($allFlags === []) {
            $io->section('Available Feature Flags');
            $io->warning('No feature flags found in registry.');
            $io->writeln([
                'To add feature flags, refer to <comment>galette/doc/FEATURE_FLAGS_QUICK_REF.pd</comment>:',
            ]);
            return Command::SUCCESS;
        }

        // Display all flags from registry with their status
        $io->section('All Feature Flags');

        $tableRows = [];
        foreach ($allFlags as $flag => $info) {
            // Show dependencies if any
            $dependencies = !empty($info['requires'])
                ? '<fg=yellow>→ ' . implode(', ', $info['requires']) . '</>'
                : '';

            $tableRows[] = [
                $flag,
                $info['enabled']
                    ? '<info>✓ ENABLED</info>'
                    : '<error>✗ DISABLED</error>',
                $info['source'] ?? '-',
                $info['description'],
                $dependencies,
                $this->getBadges($info, isset($registryFlags[$flag])),
                $this->getNote($info, isset($registryFlags[$flag]), $allFlags)
            ];
        }

        $io->table(
            ['Flag Name', 'Status', 'Source', 'Description', 'Dependencies', 'State', 'Note'],
            $tableRows
        );

        // Display statistics
        $enabledCount = count(array_filter($allFlags, fn($info) => $info['enabled']));
        $declaredCount = count(array_filter($allFlags, fn($info) => $info['declared']));
        $accessedCount = count(array_filter($allFlags, fn($info) => $info['accessed']));
        $registeredCount = count($registryFlags);

        $io->writeln([
            '',
            '<info>Statistics:</info>',
            sprintf('  - Total registered flags: %d', $registeredCount),
            sprintf('  - Enabled flags: %d', $enabledCount),
            sprintf('  - Declared (config, environment, database): %d', $declaredCount),
            sprintf('  - Used in code: %d', $accessedCount),
            ''
        ]);

        // Display warnings if any
        $unregistered = array_filter($allFlags, fn($info) => !isset($registryFlags[array_search($info, $allFlags)]));
        if ($unregistered !== []) {
            $io->warning(
                sprintf(
                    'Found %d unregistered flag(s) used in code. Please register them',
                    count($unregistered)
                )
            );
        }

        // Display usage information
        if ($enabledCount > 0) {
            $io->success(sprintf('%d feature flag(s) currently active.', $enabledCount));
        } else {
            $io->note('No flags are currently enabled. Turn them on from the advanced configuration page or with galette:feature:enable.');
        }

        return Command::SUCCESS;
    }

    /**
     * Get state badges of a flag
     *
     * @param array{declared: bool, accessed: bool, ...} $info       Flag status details
     * @param bool                                       $registered Is flag registered?
     */
    private function getBadges(array $info, bool $registered): string
    {
        $badges = [];
        if ($info['declared']) {
            $badges[] = '<comment>[active]</comment>';
        }
        if ($info['accessed']) {
            $badges[] = '<fg=cyan>[used]</>';
        }
        if (!$registered) {
            $badges[] = '<fg=red>[⚠ not registered]</>';
        }

        return $badges !== [] ? implode(' ', $badges) : '<fg=gray>[available]</>';
    }

    /**
     * Get note explaining why a flag is not active
     *
     * @param array{declared: bool, requires: array<string>, dependencies_satisfied: bool, ...} $info       Flag status details
     * @param bool                                                                              $registered Is flag registered?
     * @param array<string, array{enabled: bool, ...}>                                          $allFlags   All flags status details
     */
    private function getNote(array $info, bool $registered, array $allFlags): string
    {
        if (!empty($info['requires']) && !$info['dependencies_satisfied']) {
            $missing = $info['requires'];
            // Filter to show only missing dependencies
            $actuallyMissing = array_filter($missing, fn($dep) => !($allFlags[$dep]['enabled'] ?? false));
            if ($actuallyMissing !== []) {
                return sprintf('<error>(missing: %s)</error>', implode(', ', $actuallyMissing));
            }
        } elseif (!$info['declared'] && !$registered) {
            return '<error>unregistered</error>';
        } elseif (!$info['declared']) {
            return '<comment>not enabled</comment>';
        }
        return '';
    }
}
