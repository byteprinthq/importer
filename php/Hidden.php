<?php

declare(strict_types=1);

namespace Importer;

use Pterodactyl\Models\Server;

/** What the egg hides (`file_denylist`), read like a .gitignore. Wings refuses to open these files, so their names do not appear either. */
final readonly class Hidden
{
    /** @var list<array{expression: string, folder: bool, not: bool}> */
    private array $rules;

    /** @param iterable<mixed> $lines */
    public function __construct(iterable $lines)
    {
        $rules = [];
        foreach ($lines as $line) {
            $rule = is_string($line) ? self::rule($line) : null;
            if ($rule !== null && @preg_match($rule['expression'], '') !== false) {
                $rules[] = $rule;
            }
        }
        $this->rules = $rules;
    }

    public static function of(Server $server): self
    {
        return new self((array) ($server->egg->inherit_file_denylist ?? []));
    }

    /** Whether the path or a folder above it is hidden. */
    public function has(string $path, bool $folder = false): bool
    {
        if ($this->rules === [] || $path === '') {
            return false;
        }
        $parts = explode('/', $path);
        for ($n = 1; $n <= count($parts); $n++) {
            if ($this->one(implode('/', array_slice($parts, 0, $n)), $folder || $n < count($parts))) {
                return true;
            }
        }

        return false;
    }

    private function one(string $path, bool $folder): bool
    {
        // The last rule that fits decides.
        foreach (array_reverse($this->rules) as $rule) {
            if (($folder || ! $rule['folder']) && preg_match($rule['expression'], $path) === 1) {
                return ! $rule['not'];
            }
        }

        return false;
    }

    /** @return array{expression: string, folder: bool, not: bool}|null */
    private static function rule(string $line): ?array
    {
        $line = rtrim($line, " \t\r\n");
        if ($line === '' || $line[0] === '#') {
            return null;
        }
        $not = $line[0] === '!';
        $line = $not ? substr($line, 1) : $line;
        $folder = str_ends_with($line, '/');
        $line = rtrim($line, '/');
        if ($line === '') {
            return null;
        }
        $bound = str_contains($line, '/');
        $all = '';
        foreach (preg_split('~(\\\\.|\*\*/|/\*\*$|\*+|\?|\[[!^]?\]?[^\]]*\])~', ltrim($line, '/'), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $all .= match (true) {
                $part[0] === '\\' && strlen($part) > 1 => preg_quote(substr($part, 1), '~'),
                $part === '**/' => '(?:.*/)?',
                $part === '/**' => '/.+',
                $part[0] === '*' => '[^/]*',
                $part === '?' => '[^/]',
                $part[0] === '[' && strlen($part) > 2 => '['.($part[1] === '!' || $part[1] === '^' ? '^' : '').addcslashes(ltrim(substr($part, 1, -1), '!^'), '\\[]~').']',
                default => preg_quote($part, '~'),
            };
        }

        return ['expression' => '~^'.($bound ? '' : '(?:.*/)?').$all.'$~sD', 'folder' => $folder, 'not' => $not];
    }
}
