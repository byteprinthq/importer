<?php

declare(strict_types=1);

namespace Importer;

use Pterodactyl\Contracts\Files\ListsDirectories;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Extensions\ExtensionActionDecorators;
use UnexpectedValueException;

/**
 * What lies in a folder of a server. The panel's own reading checks every entry with its validator: with 20,000 files it needs more than
 * the 128 MB of the queue, and the worker of the whole panel dies with it. Here the answer of the node is read in small pieces.
 * Extensions that close folders stand in front of it all the same, as they do in front of the panel's.
 */
final class Listing implements ListsDirectories
{
    public const int MOST = 50_000;

    private const int BYTES = 24 * 1024 * 1024;

    /** @return list<array{name: string, size: int, directory: bool, file: bool, symlink: bool}> */
    public static function of(Server $server, string $folder = '/'): array
    {
        return app(ExtensionActionDecorators::class)->decorate(ListsDirectories::class, new self())->list($server, $folder);
    }

    public function list(Server $server, string $directory = '/'): array
    {
        $answer = DaemonConnection::forNode($server->node)->request('GET', "/api/servers/$server->uuid/files/list-directory", ['query' => ['directory' => $directory]]);
        $body = trim($answer->body());
        // A quote inside a name is escaped, so this counts entries and nothing else.
        if (strlen($body) > self::BYTES || substr_count($body, '"name":') > self::MOST) {
            throw new Refused('folder_full', ['most' => number_format(self::MOST, 0, '', ' ')]);
        }

        return self::read($body) ?? throw new DaemonConnectionException(new UnexpectedValueException('Wings did not return a list of files.'), response: $answer);
    }

    /** @return list<array{name: string, size: int, directory: bool, file: bool, symlink: bool}>|null null: this is no list */
    public static function read(string $body): ?array
    {
        if ($body === 'null') {
            // How Wings writes a list without entries when the folder of the server was not made yet.
            return [];
        }
        if (! str_starts_with($body, '[') || ! str_ends_with($body, ']')) {
            return null;
        }
        $all = [];
        $end = strlen($body) - 1;
        for ($at = 1; $at < $end; $at = $next + 1) {
            // About 64 KB at once, up to a place between two entries. A name that ends with "},{" looks like one too, but what is cut there
            // cannot be read, so the next place is taken.
            $next = $at + 65536;
            do {
                $next = $next < $end ? strpos($body, '},{"', $next) : false;
                $next = $next === false ? $end : $next + 1;
                $piece = json_decode('['.substr($body, $at, $next - $at).']', true, 16);
            } while ($piece === null && $next < $end);
            if (! is_array($piece)) {
                return null;
            }
            foreach ($piece as $one) {
                if (! is_array($one) || ! is_string($one['name'] ?? null)) {
                    return null;
                }
                $all[] = ['name' => $one['name'], 'size' => is_int($one['size'] ?? null) ? $one['size'] : 0, 'directory' => ($one['directory'] ?? null) === true, 'file' => ($one['file'] ?? null) === true, 'symlink' => ($one['symlink'] ?? null) === true];
            }
        }

        return $all;
    }
}
