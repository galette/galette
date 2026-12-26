<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use FilesystemIterator;
use Galette\Core\Plugins\PluginDefinition;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function Safe\fclose;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\fwrite;
use function Safe\glob;
use function Safe\preg_match_all;
use function Safe\preg_replace;
use function Safe\proc_close;
use function Safe\proc_open;
use function Safe\realpath;
use function Safe\stream_get_contents;
use function Safe\tempnam;
use function Safe\unlink;

/**
 * Extract translatable strings, for the core or plugins
 *
 * Templates are compiled, then xgettext reads PHP sources and compiled
 * templates to write lang/<domain>.pot; references to compiled templates
 * are pointed back to the templates, and lang/<domain>_en_US.po is
 * created again from the POT file.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'dev:extract',
    description: 'Extract translatable strings to the POT file, for the core or plugins'
)]
class ExtractStrings extends AbstractCommand
{
    use TwigCacheDirectories;

    private const string CORE_DOMAIN = 'galette';

    private const array CORE_KEYWORDS = ['_T', '__', '_Tn:1,2', '_Tx:1c,2', '_Tnx:1c,2,3'];
    /** xgettext keywords for plugins: calls must give the translation domain, and may give the "nt" flag after it */
    private const array PLUGIN_KEYWORDS = [
        '_T:1,2t',
        '_T:1,3t',
        '__:1,2t',
        '_Tn:1,2,4t',
        '_Tn:1,2,5t',
        '_Tx:1c,2,3t',
        '_Tx:1c,2,4t',
        '_Tnx:1c,2,3,5t',
        '_Tnx:1c,2,3,6t',
    ];

    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this
            ->addArgument(
                'plugin',
                InputArgument::OPTIONAL,
                'Extract strings of specified plugin directory (core by default)'
            )
            ->addOption(
                name: 'all',
                shortcut: 'a',
                mode: InputOption::VALUE_NONE,
                description: 'Extract strings of the core, then of every plugin that has a POT file'
            )
        ;
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $plugin = $input->getArgument('plugin');
        $all = (bool)$input->getOption('all');
        if ($all && $plugin !== null) {
            throw new InvalidArgumentException('A plugin cannot be specified along with --all.');
        }

        $tools = $this->findTools();
        if ($tools === null) {
            return Command::FAILURE;
        }

        $errors = 0;
        foreach ($all ? $this->getAllTargets() : [$plugin] as $target) {
            try {
                [$domain, $messages, $changed] = $this->extract($target, $tools);
            } catch (Throwable $e) {
                if (!$all) {
                    throw $e;
                }
                // no log: reported below, other targets are still extracted
                ++$errors;
                $this->io->error(sprintf('%s: %s', $target ?? self::CORE_DOMAIN, $e->getMessage()));
                continue;
            }
            $this->io->writeln(sprintf(
                '%s: %d message(s), %s',
                $domain,
                $messages,
                $changed ? '<comment>changed</comment>' : 'unchanged'
            ));
        }

        return $errors === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Find gettext tools, and tell about missing ones
     *
     * @return ?array<string,string> Paths to gettext tools, null if one is missing
     */
    private function findTools(): ?array
    {
        $tools = [];
        $missing = [];
        foreach (['xgettext', 'msginit'] as $tool) {
            $path = CompileLocales::findBinary($tool);
            if ($path === null) {
                $missing[] = $tool;
                continue;
            }
            //tools are run from another directory
            $tools[$tool] = realpath($path);
        }
        if ($missing !== []) {
            $this->io->error(sprintf('%s not found; please install gettext tools.', implode(', ', $missing)));
            return null;
        }
        return $tools;
    }

    /**
     * Get the core, and every plugin that has a POT file
     *
     * @return list<?string> Plugins directories names, null for the core
     */
    private function getAllTargets(): array
    {
        $targets = [null];
        foreach (glob(realpath($this->basepath) . '/plugins/*/lang', GLOB_ONLYDIR) as $lang_dir) {
            if (glob($lang_dir . '/*.pot') !== []) {
                $targets[] = basename(dirname($lang_dir));
            }
        }
        return $targets;
    }

    /**
     * Extract strings of the core or of a plugin
     *
     * @param ?string              $plugin Plugin directory name, null for the core
     * @param array<string,string> $tools  Paths to gettext tools
     *
     * @return array{string, int, bool} Domain, number of messages, and whether files have changed
     */
    private function extract(?string $plugin, array $tools): array
    {
        $root = realpath($this->basepath) . ($plugin !== null ? '/plugins/' . $plugin : '');
        $lang_dir = $root . '/lang';
        if (!is_dir($lang_dir)) {
            throw new InvalidArgumentException(
                sprintf('Unable to find lang directory "%s"', $lang_dir)
            );
        }

        $domain = $plugin !== null ? $this->getPluginDomain($root) : self::CORE_DOMAIN;
        $pot = $lang_dir . '/' . $domain . '.pot';
        $en_us = $lang_dir . '/' . $domain . '_en_US.po';
        $previous = [
            $pot => is_file($pot) ? file_get_contents($pot) : null,
            $en_us => is_file($en_us) ? file_get_contents($en_us) : null,
        ];

        try {
            //a plugin may have no template
            $templates = is_dir($root . '/templates/default') && $this->hasTemplatesFiles($root . '/templates/default');
            if ($templates) {
                $this->runCommand(new MakeTwigCache($this->basepath), ['plugin' => $plugin]);
            }
            $this->runXgettext(
                xgettext: $tools['xgettext'],
                lang_dir: $lang_dir,
                domain: $domain,
                plugin: $plugin !== null,
                templates: $templates
            );
            if ($templates) {
                $this->runCommand(new TwigPotReferences($this->basepath), ['pot' => $pot, 'plugin' => $plugin]);
            }

            $this->writeEnUs($tools['msginit'], $pot, $en_us);
            $messages = max(0, preg_match_all('/^msgid /m', file_get_contents($pot)) - 1);
            $changed = $this->keepUnchanged($previous);
        } catch (Throwable $e) {
            //do not leave half-written files
            foreach ($previous as $file => $content) {
                if ($content !== null) {
                    file_put_contents($file, $content);
                } elseif (is_file($file)) {
                    unlink($file);
                }
            }
            throw $e;
        }

        return [$domain, $messages, $changed];
    }

    /**
     * Create the en_US file again from the POT file
     *
     * @param string $msginit Path to msginit
     * @param string $pot     POT file
     * @param string $en_us   en_US file
     */
    private function writeEnUs(string $msginit, string $pot, string $en_us): void
    {
        //msginit would merge into an existing file
        if (is_file($en_us)) {
            unlink($en_us);
        }
        $this->runProcess(
            command: [$msginit, '--no-translator', '-i', '-', '--locale=en_US.utf8', '-o', basename($en_us)],
            cwd: dirname($en_us),
            stdin: str_replace('charset=CHARSET', 'charset=UTF-8', file_get_contents($pot)),
            env: ['LANG' => 'C', 'LC_ALL' => 'C']
        );
        //msginit guesses a package name and version from the name of parent directories
        file_put_contents(
            $en_us,
            preg_replace(
                [
                    '/^(# English translations for ).+( package\.)$/m',
                    '/^(# Copyright \(C\) \d+ THE ).+(\'S COPYRIGHT HOLDER)$/m',
                    '/^(# This file is distributed under the same license as the ).+( package\.)$/m',
                    '/^("Project-Id-Version: ).+(\\\\n")$/m',
                ],
                ['$1PACKAGE$2', '$1PACKAGE$2', '$1PACKAGE$2', '$1PACKAGE VERSION$2'],
                file_get_contents($en_us)
            )
        );
    }

    /**
     * Put files back when nothing but dates would change
     *
     * @param array<string,?string> $previous Previous content of files, null for missing ones
     *
     * @return bool Whether a file has changed
     */
    private function keepUnchanged(array $previous): bool
    {
        $changed = false;
        foreach ($previous as $file => $content) {
            if ($content !== null && $this->withoutDates($content) === $this->withoutDates(file_get_contents($file))) {
                file_put_contents($file, $content);
            } else {
                $changed = true;
            }
        }
        return $changed;
    }

    /**
     * Write the POT file from PHP sources and compiled templates
     *
     * @param string $xgettext  Path to xgettext
     * @param string $lang_dir  Lang directory
     * @param string $domain    Translation domain
     * @param bool   $plugin    Whether strings of a plugin are extracted
     * @param bool   $templates Whether templates have been compiled; a former cache is not read
     */
    private function runXgettext(string $xgettext, string $lang_dir, string $domain, bool $plugin, bool $templates): void
    {
        $cache = $templates ? $this->findFiles($lang_dir, $plugin ? '../tempcache' : '../../tempcache', 'twig') : [];
        //paths relative to the lang directory, they are the references of the POT file
        $sources = $plugin
            ? [
                ...$this->findFiles(lang_dir: $lang_dir, directory: '..', extension: 'php', recursive: false),
                ...$this->findFiles($lang_dir, '../lib', 'php'),
                ...$cache,
            ]
            : [
                ...$this->findFiles(lang_dir: $lang_dir, directory: '..', extension: 'php', recursive: false),
                ...$this->findFiles($lang_dir, '../lib/Galette', 'php'),
                ...$this->findFiles($lang_dir, '../webroot', 'php'),
                ...$this->findFiles($lang_dir, '../includes', 'php'),
                ...$this->findFiles($lang_dir, '../install', 'php'),
                ...$cache,
            ];

        $command = [$xgettext];
        foreach ($plugin ? self::PLUGIN_KEYWORDS : self::CORE_KEYWORDS as $keyword) {
            $command[] = '--keyword=' . $keyword;
        }
        array_push(
            $command,
            '-L',
            'PHP',
            '--from-code=UTF-8',
            '--add-comments=TRANS',
            '--msgid-bugs-address=translations@galette.eu',
            '--force-po'
        );
        //older xgettext do not look at git for the creation date, nor know the option
        if (!$plugin && str_contains($this->runProcess([$xgettext, '--help'], $lang_dir, ''), '--no-git')) {
            $command[] = '--no-git';
        }
        array_push($command, '-o', $domain . '.pot', '--files-from=-');
        $this->runProcess($command, $lang_dir, implode("\n", $sources) . "\n");
    }

    /**
     * Get translation domain of a plugin: the name of its POT file,
     * or its route when strings have never been extracted
     *
     * @param string $root Plugin directory
     */
    private function getPluginDomain(string $root): string
    {
        $pots = glob($root . '/lang/*.pot');
        if ($pots !== []) {
            return basename($pots[0], '.pot');
        }

        $definition = is_file($root . '/_define.php')
            ? (static fn(string $file): mixed => include $file)($root . '/_define.php')
            : null;
        $route = $definition instanceof PluginDefinition ? (string)$definition->route : '';
        if ($route === '') {
            throw new RuntimeException(
                sprintf('Unable to find the translation domain of plugin "%s": no POT file, nor route in its definition', basename($root))
            );
        }
        return $route;
    }

    /**
     * Find files, sorted
     *
     * @param string $lang_dir  Lang directory, paths are relative to
     * @param string $directory Directory to search in, relative to lang directory
     * @param string $extension Extension of files
     * @param bool   $recursive Search in subdirectories
     *
     * @return list<string>
     */
    private function findFiles(string $lang_dir, string $directory, string $extension, bool $recursive = true): array
    {
        $path = $lang_dir . '/' . $directory;
        if (!is_dir($path)) {
            return [];
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
        );
        if (!$recursive) {
            $iterator->setMaxDepth(0);
        }

        $files = [];
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === $extension) {
                $files[] = $directory . substr($file->getPathname(), strlen($path));
            }
        }
        sort($files, SORT_STRING);
        return $files;
    }

    /**
     * Remove dates gettext tools set from a POT or PO file content
     *
     * @param string $content File content
     */
    private function withoutDates(string $content): string
    {
        return preg_replace(
            [
                '/^"(POT-Creation-Date|PO-Revision-Date): .*$/m',
                '/^# (Copyright \(C\)|Automatically generated,) \d+/m',
            ],
            '',
            $content
        );
    }

    /**
     * Run another console command
     *
     * @param Command             $command   Command to run
     * @param array<string,mixed> $arguments Command arguments
     */
    private function runCommand(Command $command, array $arguments): void
    {
        $command->setApplication($this->getApplication());
        $status = $command->run(
            new ArrayInput(array_filter($arguments, static fn(mixed $value): bool => $value !== null)),
            $this->output->isVerbose() ? $this->output : new NullOutput()
        );
        if ($status !== Command::SUCCESS) {
            throw new RuntimeException(sprintf('Command "%s" failed', $command->getName()));
        }
    }

    /**
     * Run a gettext tool
     *
     * @param list<string>         $command Command and its arguments
     * @param string               $cwd     Directory to run command from
     * @param string               $stdin   Standard input
     * @param array<string,string> $env     Environment variables to set
     *
     * @return string Standard output
     */
    private function runProcess(array $command, string $cwd, string $stdin, array $env = []): string
    {
        //errors go to a file: a pipe nobody reads would block the tool once full
        $errors = tempnam(sys_get_temp_dir(), 'galette-extract');
        try {
            $process = proc_open(
                command: implode(' ', array_map(escapeshellarg(...), $command)),
                descriptor_spec: [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']],
                pipes: $pipes,
                cwd: $cwd,
                env_vars: $env + getenv()
            );
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $status = proc_close($process);
            $stderr = trim(file_get_contents($errors));
        } finally {
            unlink($errors);
        }

        if ($status !== 0) {
            throw new RuntimeException($stderr !== '' ? $stderr : sprintf('%s failed', basename($command[0])));
        }
        //warnings on sources
        if ($stderr !== '' && $this->output->isVerbose()) {
            $this->io->writeln($stderr);
        }
        return $stdout;
    }
}
