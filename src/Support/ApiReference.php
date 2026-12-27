<?php

/*
 * This file is a part of the D.PHP project.
 *
 * Copyright (c) 2020-present David Cole <david.cole1340@gmail.com>
 *
 * This source file is subject to the GNU Affero General Public License v3.0 or later
 * that is bundled with this source code in the LICENSE.md file.
 */

namespace DPHP\Support;

use FilesystemIterator;
use phpDocumentor\Reflection\File\LocalFile;
use phpDocumentor\Reflection\Php\Class_;
use phpDocumentor\Reflection\Php\Method;
use phpDocumentor\Reflection\Php\Project;
use phpDocumentor\Reflection\Php\ProjectFactory;
use phpDocumentor\Reflection\Php\Visibility;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

class ApiReference
{
    private const SOURCE_DIRECTORY = 'vendor/team-reflex/discord-php/src';
    private const REFERENCE_URL = 'https://discord-php.github.io/DiscordPHP/namespaces/discord.html';

    private ?Project $project = null;

    /**
     * Search DiscordPHP source and return a concise support response.
     */
    public function lookup(string $query): string
    {
        $query = trim(ltrim($query, '\\'));
        $query = $this->shorten($query, 100);
        if ($query === '') {
            return 'Enter a fully qualified class name or `Class::method`, for example `Discord\\Discord::listenCommand`. See the [DiscordPHP API reference]('.self::REFERENCE_URL.').';
        }

        $results = $this->search($query);
        if ($results === []) {
            return sprintf('No API result found for `%s`. Search the [DiscordPHP API reference](%s) or try a fully qualified name such as `Discord\\Discord::listenCommand`.', $query, self::REFERENCE_URL);
        }

        if (count($results) > 10) {
            return sprintf('`%s` matched %d API entries. Narrow the query to a fully qualified class or use `Class::method`. [Open the API reference](%s).', $query, count($results), self::REFERENCE_URL);
        }

        if (count($results) === 1) {
            return $this->formatResult($results[0]);
        }

        $lines = [sprintf('**API results for `%s`**', $query)];
        foreach ($results as $result) {
            $lines[] = '`'.$this->fqsen($result).'`';
        }
        $lines[] = '[Open the DiscordPHP API reference]('.self::REFERENCE_URL.')';

        return $this->shorten(implode("\n", $lines), 1800);
    }

    /**
     * @return array<Class_|Method>
     */
    private function search(string $query): array
    {
        $results = [];
        $methodSearch = strpos($query, '::') !== false;
        $normalizedQuery = strtolower($query);

        foreach ($this->project()->getFiles() as $file) {
            foreach ($file->getClasses() as $class) {
                $className = $this->fqsen($class);

                if ($methodSearch) {
                    foreach ($class->getMethods() as $method) {
                        if ($method->getVisibility() !== Visibility::PUBLIC_) {
                            continue;
                        }

                        $methodName = $className.'::'.$method->getFqsen()->getName();
                        if (stripos($methodName, $normalizedQuery) !== false) {
                            $results[] = $method;
                        }
                    }
                } elseif (stripos($className, $normalizedQuery) !== false) {
                    $results[] = $class;
                }
            }
        }

        return $results;
    }

    /** @param Class_|Method $result */
    private function formatResult($result): string
    {
        if ($result instanceof Method) {
            $signature = $this->signature($result);
            $summary = $result->getDocBlock() ? (string) $result->getDocBlock()->getSummary() : 'No summary is documented.';

            return sprintf("**`%s`**\n%s\n[Open the API reference](%s)", $this->shorten($signature, 700), $this->shorten($summary, 1000), self::REFERENCE_URL);
        }

        $summary = $result->getDocBlock() ? (string) $result->getDocBlock()->getSummary() : 'No summary is documented.';

        return sprintf("**`%s`**\n%s\nLook up a method with `Class::method`. [Open the API reference](%s)", $this->fqsen($result), $this->shorten($summary, 1200), self::REFERENCE_URL);
    }

    private function signature(Method $method): string
    {
        $arguments = [];
        foreach ($method->getArguments() as $argument) {
            $type = (string) $argument->getType();
            $arguments[] = ($type !== '' ? $type.' ' : '').'$'.$argument->getName();
        }

        $returnType = (string) $method->getReturnType();
        $suffix = $returnType !== '' ? ': '.$returnType : '';

        return $this->fqsen($method).'('.implode(', ', $arguments).')'.$suffix;
    }

    /** @param Class_|Method $element */
    private function fqsen($element): string
    {
        return ltrim((string) $element->getFqsen(), '\\');
    }

    private function project(): Project
    {
        if ($this->project !== null) {
            return $this->project;
        }

        $sourceDirectory = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.self::SOURCE_DIRECTORY;
        if (! is_dir($sourceDirectory)) {
            throw new RuntimeException('DiscordPHP source is missing; install Composer dependencies first.');
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDirectory, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (! $file->isDir() && $file->getExtension() === 'php') {
                $files[] = new LocalFile($file->getPathname());
            }
        }

        $this->project = ProjectFactory::createInstance()->create('DiscordPHP', $files);

        return $this->project;
    }

    private function shorten(string $text, int $maxBytes): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }

        if (function_exists('mb_strcut')) {
            $shortened = mb_strcut($text, 0, $maxBytes, 'UTF-8');
        } else {
            $shortened = substr($text, 0, $maxBytes);
            while ($shortened !== '' && preg_match('//u', $shortened) !== 1) {
                $shortened = substr($shortened, 0, -1);
            }
        }

        return rtrim($shortened).'…';
    }
}
