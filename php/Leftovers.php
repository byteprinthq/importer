<?php

declare(strict_types=1);

namespace Importer;

/**
 * Lines in settings that still name the old host, each with a proposal. Works on text alone; After fetches the files.
 */
final readonly class Leftovers
{
    /**
     * @param  string  $host  what players type here
     * @param  int  $port  the main port here
     * @param  list<int>  $ports  all ports here
     * @param  list<string>  $oldHosts  names and addresses of the old host
     * @param  int|null  $oldPort  the main port there, when it is known
     * @param  array<string, list<string>>  $byEgg  file => keys the egg writes by itself at every start
     */
    public function __construct(private string $host, private int $port, private array $ports, private array $oldHosts, private ?int $oldPort, private array $byEgg = []) {}

    /**
     * What the egg puts right by itself (config_files): naming it would only be noise.
     *
     * @return array<string, list<string>>
     */
    public static function byEgg(?string $json): array
    {
        $all = [];
        foreach ((array) json_decode((string) $json, true) as $file => $about) {
            $keys = is_array($about) && is_array($about['find'] ?? null) ? array_keys($about['find']) : [];
            // In .properties a dot belongs to the name. Elsewhere it is a step down, and the last one is what stands in the line.
            $whole = is_array($about) && ($about['parser'] ?? '') === 'properties';
            $all[Path::clean((string) $file)] = array_map(fn (int|string $key): string => $whole ? (string) $key : (string) preg_replace('/^.*[.\]](?=[^.\]]+$)/', '', (string) $key), $keys);
        }

        return $all;
    }

    /** What a server.properties says about the place it comes from. @return array{host: string, port: int|null} */
    public static function told(string $text): array
    {
        $value = fn (string $key): string => preg_match('/^[ \t]*'.preg_quote($key, '/').'[ \t]*[=:][ \t]*(\S+)/m', $text, $found) === 1 ? $found[1] : '';

        return ['host' => mb_substr(mb_scrub($value('server-ip')), 0, 253), 'port' => (int) $value('server-port') ?: null];
    }

    /** Names that could be the old host's, without those every machine has. @param list<string> $names @return list<string> */
    public static function hosts(array $names, string ...$here): array
    {
        $common = ['', 'localhost', '0.0.0.0', '::', '::1', ...array_map(strtolower(...), $here)];
        $names = array_map(fn (string $name): string => strtolower(trim($name)), $names);

        return array_values(array_unique(array_filter($names, fn (string $name): bool => ! in_array($name, $common, true) && ! str_starts_with($name, '127.') && strlen($name) >= 4)));
    }

    /**
     * @return list<array{file: string, line: int, now: string, want: string, why: string}>
     */
    public function in(string $file, string $text): array
    {
        $found = [];
        $name = strtolower(basename($file));
        foreach (explode("\n", $text) as $number => $line) {
            $line = rtrim($line, "\r");
            if (strlen($line) > 2000 || trim($line) === '' || preg_match('/^\s*(#|\/\/|;)/', $line) === 1 || ! mb_check_encoding($line, 'UTF-8')) {
                continue;
            }
            [$want, $why] = $this->known($name, $line, $text) ?? $this->address($line);
            if ($want !== $line && ! $this->isDoneByEgg($file, $line)) {
                $found[] = ['file' => $file, 'line' => $number + 1, 'now' => $line, 'want' => $want, 'why' => $why];
            }
        }

        return $found;
    }

    /** Files whose keys we know. @return array{string, string}|null */
    private function known(string $name, string $line, string $text): ?array
    {
        if ($name === 'server.properties' && preg_match('/^(\s*)(server-port|query\.port|server-ip)(\s*[=:]\s*)(.*?)\s*$/', $line, $found) === 1) {
            [, $before, $key, $is, $value] = $found;

            return match (true) {
                $key === 'server-ip' => [in_array($value, ['', '0.0.0.0'], true) ? $line : $before.$key.$is, 'bound'],
                $key === 'server-port' => [(int) $value === $this->port ? $line : $before.$key.$is.$this->port, 'port'],
                default => [in_array((int) $value, $this->ports, true) ? $line : $before.$key.$is.$this->port, 'port'],
            };
        }
        $bound = match (true) {
            $name === 'velocity.toml' => '/^(\s*bind\s*=\s*["\'])([^"\']*):(\d+)(["\'].*)$/',
            $name === 'config.yml' && str_contains($text, 'listeners:') => '/^(\s*(?:-\s*)?host:\s*["\']?)([^"\'\s]*):(\d+)(["\']?\s*)$/',
            default => null,
        };
        if ($bound !== null && preg_match($bound, $line, $found) === 1) {
            $fine = in_array((int) $found[3], $this->ports, true) && in_array($found[2], ['0.0.0.0', '[::]'], true);

            return [$fine ? $line : $found[1].'0.0.0.0:'.$this->port.$found[4], 'port'];
        }
        if ($bound !== null && $name === 'config.yml' && preg_match('/^(\s*(?:-\s*)?query_port:\s*)(\d+)(\s*)$/', $line, $found) === 1) {
            return [in_array((int) $found[2], $this->ports, true) ? $line : $found[1].$this->port.$found[3], 'port'];
        }

        return null;
    }

    /** The old name or address anywhere in a line, with the old port behind it or without. @return array{string, string} */
    private function address(string $line): array
    {
        $want = $line;
        // What a program listens on is not the address people type.
        $host = preg_match('/^\s*(-\s*)?["\']?(bind|bind[-_]?(address|host|ip)|listen([-_]?(address|host|ip))?)["\']?\s*[=:]/i', $line) === 1 ? '0.0.0.0' : $this->host;
        foreach ($this->oldHosts as $old) {
            $want = (string) preg_replace_callback(
                '/(?<![\w.-])'.preg_quote($old, '/').'(?![\w-]|\.\w)(:\d{1,5}\b)?/i',
                fn (array $found): string => $host.match (true) {
                    ! isset($found[1]) => '',
                    (int) substr($found[1], 1) === $this->oldPort => ':'.$this->port,
                    default => $found[1],
                },
                $want,
            );
        }

        return [$want, 'address'];
    }

    private function isDoneByEgg(string $file, string $line): bool
    {
        foreach ($this->byEgg[$file] ?? [] as $key) {
            if ($key !== '' && preg_match('/^\s*(-\s*)?["\']?'.preg_quote($key, '/').'["\']?\s*[=:]/', $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Puts lines in their place, but only where the file still says what the person saw.
     *
     * @param  list<array{line: int, now: string, want: string}>  $changes
     */
    public static function change(string $text, array $changes): ?string
    {
        $lines = explode("\n", $text);
        foreach ($changes as $one) {
            $line = $lines[$one['line'] - 1] ?? null;
            if ($line === null || rtrim($line, "\r") !== $one['now']) {
                return null;
            }
            $lines[$one['line'] - 1] = $one['want'].(str_ends_with($line, "\r") ? "\r" : '');
        }

        return implode("\n", $lines);
    }
}
