<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use Analog\Analog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Twig\Environment;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;
use Twig\Cache\CacheInterface;
use Twig\Cache\FilesystemCache;
use Twig\Loader\FilesystemLoader;
use Twig\Loader\LoaderInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function Safe\mkdir;
use function Safe\preg_replace;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * Make Twig cache
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'dev:twig-cache',
    description: 'Compile Twig templates in cache'
)]
class MakeTwigCache extends AbstractCommand
{
    use TwigCacheDirectories;

    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this
            ->addArgument('plugin', InputArgument::OPTIONAL, 'Extract string from Twig templates of specified plugin directory')
        ;
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $plugin = $input->getArgument('plugin');
        $directory = $this->getTemplatesDirectory($plugin);
        $cache_dir = $this->getCacheDirectory($plugin);

        if (file_exists($cache_dir)) {
            $this->rmdirRecursive($cache_dir);
        }
        mkdir($cache_dir);

        //base templates compiled at the cache root must not mix with themes ones
        if (file_exists($directory . '/' . self::OVERRIDES_CACHE_DIRECTORY)) {
            throw new InvalidOptionException(
                sprintf(
                    'Templates directory "%s" cannot contain a "%s" entry, it is reserved for themes',
                    $directory,
                    self::OVERRIDES_CACHE_DIRECTORY
                )
            );
        }

        //base templates, then the ones overridden by themes; those are compiled
        //apart, and may extend or include base templates
        $sets = [
            [
                'directories' => [$directory],
                'cache' => $cache_dir,
            ]
        ];
        foreach ($this->getOverridesDirectories($plugin) as $theme => $overrides_dir) {
            $sets[] = [
                'directories' => [$overrides_dir, $directory],
                'cache' => $cache_dir . '/' . $this->getOverridesCacheSubdirectory((string)$theme),
            ];
        }

        $progress_bar = new ProgressBar($output);
        foreach ($sets as $set) {
            $loader = new FilesystemLoader($set['directories'], dirname($directory));
            $twig = $this->getMockedTwigEnvironment($loader);
            $cache = $this->getTwigCacheHandler($set['cache']);

            //templates are not loaded: Twig would not write again the ones
            //the current process knows already
            foreach ($progress_bar->iterate($this->getTemplatesFiles($set['directories'][0])) as $file) {
                $cache->write(
                    $cache->generateKey($file, $twig->getTemplateClass($file)),
                    $twig->compileSource($loader->getSourceContext($file))
                );
            }
        }

        $output->writeln(''); // New to next line after progress bar display

        return Command::SUCCESS;
    }

    /**
     * Remove a directory and its content recursively.
     *
     * @param string $path Path to remove
     */
    private function rmdirRecursive(string $path): bool
    {
        if (!empty($path) && is_dir($path)) {
            $dir = new RecursiveDirectoryIterator(
                $path,
                RecursiveDirectoryIterator::SKIP_DOTS
            );
            $files = new RecursiveIteratorIterator(
                $dir,
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($files as $fpath) {
                ($fpath->isDir() && !$fpath->isLink()) ? rmdir($fpath->getPathname()) : unlink($fpath->getPathname());
            }

            rmdir($path);
            return true;
        }
        Analog::log('Remove directory ' . $path . ': not a directory', Analog::INFO);
        return false;
    }

    /**
     * Return template files.
     *
     * @param string $directory Directory to scan
     *
     * @return string[]
     */
    private function getTemplatesFiles(string $directory): array
    {
        $dir_iterator = new RecursiveDirectoryIterator($directory);
        $recursive_iterator = new RecursiveIteratorIterator(
            $dir_iterator,
            RecursiveIteratorIterator::SELF_FIRST
        );

        $files = [];
        /** @var SplFileInfo $file */
        foreach ($recursive_iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $files[] = preg_replace(
                '/^' . preg_quote($directory . DIRECTORY_SEPARATOR, '/') . '/',
                '',
                $file->getRealPath()
            );
        }

        if (!count($files)) {
            throw new InvalidOptionException(
                sprintf('Unable to find templates in directory "%s"', $directory)
            );
        }

        return $files;
    }

    /**
     * Return a mocked Twig environment, with custom functions, filters and tests.
     *
     * @param LoaderInterface $loader Twig loader
     */
    private function getMockedTwigEnvironment(LoaderInterface $loader): Environment
    {
        return new class ($loader) extends Environment {
            /**
             * Custom functions
             *
             * @param string $name Function name
             */
            public function getFunction(string $name): TwigFunction
            {
                $translation_functions = [
                    '__',
                    '_T',
                    '_Tn',
                    '_Tx',
                    '_Tnx',
                ];
                if (in_array($name, $translation_functions, strict: true)) {
                    // Return a function that has its own name as callback
                    // for translation functions, so Twig will generate code following this pattern:
                    // $name($parameter, ...)`, e.g. `_T('str')` or `_Tn('str', 'strs', 5)`.
                    return new TwigFunction($name, $name);
                }
                //variadic, so calls with named arguments compile too
                return parent::getFunction($name) ?? new TwigFunction($name, function (mixed ...$args): void {
                }, ['is_variadic' => true]);
            }

            /**
             * Custom filters
             *
             * @param string $name Filter name
             */
            public function getFilter(string $name): TwigFilter
            {
                return parent::getFilter($name) ?? new TwigFilter($name, function (): void {
                });
            }

            /**
             * Custom tests
             *
             * @param string $name Test name
             */
            public function getTest(string $name): ?TwigTest
            {
                if (in_array($name, ['divisible', 'same'])) {
                    // `same as` and `divisible by` will be search in 2 times.
                    // First check will be done on first word, should return `null` to
                    // trigger second search that will be done on full name.
                    return null;
                }
                return parent::getTest($name) ?? new TwigTest($name, function (): void {
                });
            }
        };
    }

    /**
     * Return a custom Twig cache handler.
     * This handler is useful to be able to preserve filenames of compiled files.
     *
     * @param string $directory Directory to store cache
     */
    private function getTwigCacheHandler(string $directory): CacheInterface
    {
        return new class ($directory) extends FilesystemCache {
            private readonly string $directory;

            /**
             * Default constructor
             *
             * @param string $directory Directory to store cache
             * @param int    $options   Options
             */
            public function __construct(string $directory, int $options = 0)
            {
                $this->directory = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                parent::__construct($directory, $options);
            }

            /**
             * Generate a cache key for the given template class name.
             *
             * @param string $name      The template name
             * @param string $className The template class name
             */
            public function generateKey(string $name, string $className): string
            {
                return $this->directory . $name;
            }
        };
    }
}
