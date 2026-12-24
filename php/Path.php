<?php

declare(strict_types=1);

namespace Importer;

/** Names and paths, here and there. Nothing in here asks anybody. */
final class Path
{
    /** Most folders things can be picked from in one import: each is a job of its own on the node. */
    public const int PARTS = 30;

    /** As many names go with one import, and are kept with it. */
    public const int NAMES = 5000;

    /** A path from the root of the server, without a slash in front. '' is the root. Nothing leads out of it. */
    public static function clean(string ...$parts): string
    {
        $path = [];
        foreach (explode('/', str_replace('\\', '/', implode('/', $parts))) as $part) {
            if ($part === '..') {
                array_pop($path);
            } elseif ($part !== '' && $part !== '.') {
                $path[] = $part;
            }
        }

        return implode('/', $path);
    }

    public static function join(string $folder, string $name): string
    {
        return $folder === '' || $name === '' ? $folder.$name : rtrim($folder, '/').'/'.$name;
    }

    public static function isName(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..' && strlen($name) <= 255 && ! preg_match('~[/\x00-\x1f\x7f]~', $name);
    }

    /**
     * What was ticked, as jobs: one for each folder something was ticked in. Where the ticked things meet is the top, and what lay
     * below it keeps its folders here.
     *
     * @param  array<string, list<string>>  $picked  folder there => names in it; no names: everything
     * @return list<array{folder: string, names: list<string>, to: string}>
     */
    public static function parts(array $picked, string $to): array
    {
        $top = self::top(array_map(strval(...), array_keys($picked)));
        $parts = [];
        foreach ($picked as $folder => $names) {
            $below = self::clean(substr(self::clean((string) $folder), strlen($top)));
            $parts[] = ['folder' => (string) $folder, 'names' => array_values(array_unique($names)), 'to' => self::join(self::clean($to), $below)];
        }
        usort($parts, fn (array $a, array $b): int => $a['folder'] <=> $b['folder']);

        return $parts;
    }

    /** @param list<string> $folders */
    public static function top(array $folders): string
    {
        $top = null;
        foreach ($folders as $folder) {
            $steps = self::clean($folder) === '' ? [] : explode('/', self::clean($folder));
            $top ??= $steps;
            $same = 0;
            while (isset($top[$same], $steps[$same]) && $top[$same] === $steps[$same]) {
                $same++;
            }
            $top = array_slice($top, 0, $same);
        }

        return implode('/', $top ?? []);
    }
}
