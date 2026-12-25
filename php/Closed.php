<?php

declare(strict_types=1);

namespace Importer;

use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Folders in a server that belong to another extension: a trash, worlds that wait, backups on their way. Such an extension stands in front
 * of everything the file manager of the panel can do, so the panel is asked, and one that is added later is respected as well.
 */
final class Closed
{
    /** The folders of our extensions. The same list stands in Switch Game, Automation and Apps. */
    public const array OURS = ['.trash', '.backups-plus', '.network', '.rusttools', '.worlds', '.games', '.market', '.versions', '.saves', '.arktools', '.cfxtools', '.zomboidtools', '.appsx', '.terraria', '.palworld', '.templates'];

    /** Is this path in such a folder? */
    public static function has(Server $server, string $path): bool
    {
        $path = Path::clean($path);
        if ($path === '') {
            return false;
        }
        $top = explode('/', $path)[0];
        if (self::isOurs($top)) {
            return true;
        }
        if ($top[0] !== '.') {
            // Nobody closes an ordinary folder, and the node writes an error into its log for each one that is not there.
            return false;
        }
        try {
            Listing::of($server, "/$path");
        } catch (Refused) {
            // Too full to be read, so nobody closed it.
            return false;
        } catch (DaemonConnectionException $problem) {
            // Not there yet is no refusal. Without an answer nobody knows.
            return $problem->getStatusCode() === 504 ? throw $problem : false;
        } catch (HttpExceptionInterface $problem) {
            return $problem->getStatusCode() === 403;
        }

        return false;
    }

    public static function isOurs(string $name): bool
    {
        return in_array(strtolower($name), self::OURS, true);
    }

    /**
     * What lies in the server and may go when it is emptied: what the file manager shows, without what the egg hides.
     *
     * @return list<string>
     */
    public static function open(Server $server): array
    {
        $hidden = Hidden::of($server);
        $names = [];
        foreach (Listing::of($server) as $one) {
            $name = (string) $one['name'];
            if (! self::isOurs($name) && ! $hidden->has($name, ! ($one['file'] ?? true))) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The first path of a plan that leads into such a folder.
     *
     * @param  list<array{folder: string, names: list<string>, to: string}>  $parts
     */
    public static function first(Server $server, array $parts): ?string
    {
        $paths = [];
        foreach ($parts as $part) {
            // All of them lie at the top of the server and begin with a dot.
            $names = $part['to'] === '' ? array_filter($part['names'], fn (string $name): bool => str_starts_with($name, '.')) : [''];
            array_push($paths, ...array_map(fn (string $name): string => Path::join($part['to'], $name), array_values($names)));
        }

        return array_find(array_unique($paths), fn (string $path): bool => self::has($server, $path));
    }
}
