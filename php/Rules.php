<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Http\Request;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** What the owner of the panel decided, and what a person may do. */
final class Rules
{
    public const string RIGHT = 'ext.importer.import';

    /** Kinds of sources, in the order people see them. `panel` is SFTP with the details filled in. */
    public const array KINDS = ['panel', 'sftp', 'ftp', 'archive', 'git'];

    /** @var array<string, mixed> */
    private const array DEFAULTS = ['kinds' => self::KINDS, 'open_ftp' => false, 'per_node' => 2, 'most_gb' => 100, 'places' => true, 'keep_hours' => 24, 'mail' => true, 'days' => 90];

    /** @return list<Setting> */
    public static function form(): array
    {
        $say = fn (string $key): string => (string) trans("ext-importer::settings.$key");
        $make = fn (string $key, array $rules): Setting => Setting::make($key, $key, self::DEFAULTS[$key], $rules)->label($say($key))->help($say("{$key}_help"));

        return [
            Setting::make('kinds', 'kinds', self::KINDS)->multiselect(array_map(fn (string $kind): array => ['value' => $kind, 'label' => $say("kind_$kind")], self::KINDS))->label($say('kinds'))->help($say('kinds_help')),
            $make('open_ftp', ['boolean'])->field('toggle'),
            $make('per_node', ['integer', 'between:1,20'])->field('number'),
            $make('most_gb', ['integer', 'between:0,100000'])->field('number'),
            $make('places', ['boolean'])->field('toggle'),
            $make('keep_hours', ['integer', 'between:0,168'])->field('number'),
            $make('mail', ['boolean'])->field('toggle'),
            $make('days', ['integer', 'between:1,3650'])->field('number'),
        ];
    }

    private static ?ExtensionSettings $settings = null;

    public static function get(string $key): mixed
    {
        return (self::$settings ?? Extensions::settings('importer'))->get($key, self::DEFAULTS[$key]) ?? self::DEFAULTS[$key];
    }

    /** The queue of the panel is one process for hours, and it keeps what it has read. Each piece of work begins with this. */
    public static function readAgain(): void
    {
        self::$settings = new ExtensionSettings('importer');
    }

    /**
     * Without a server: what the owner of the panel allows at all. With one: of that, what its plan allows.
     *
     * @return list<string>
     */
    public static function kinds(?Server $server = null): array
    {
        $kinds = array_values(array_intersect(self::KINDS, (array) self::get('kinds')));
        if ($server === null) {
            return $kinds;
        }

        return Allowed::open($server) ? array_values(array_intersect($kinds, (array) Allowed::limit($server, 'sources', self::KINDS))) : [];
    }

    /** The most bytes one import may bring to this server by its plan. 0: the plan sets none. */
    public static function planBytes(Server $server): int
    {
        return max(0, (int) Allowed::limit($server, 'size', 0)) * 1024 ** 3;
    }

    /** How many imports this server may start within 24 hours. 0: no limit. */
    public static function daily(Server $server): int
    {
        return max(0, (int) Allowed::limit($server, 'daily', 0));
    }

    /** Our own right, and the panel's for the same thing: bringing files means writing them. */
    public static function may(User $user, Server $server): bool
    {
        return self::missing($user, $server) === [];
    }

    /** @return list<string> read, create, update or import: what this person lacks */
    public static function missing(User $user, Server $server): array
    {
        return array_keys(array_filter(['import' => self::RIGHT, 'read' => 'file.read', 'create' => 'file.create', 'update' => 'file.update'], fn (string $right): bool => ! $user->can($right, $server)));
    }

    /** The panel answers requests of the page in its own language, not in that of the person. */
    public static function language(User $user): void
    {
        app()->setLocale($user->language ?: 'en');
    }

    public static function need(User $user, Server $server, string ...$more): void
    {
        self::language($user);
        abort_unless(self::may($user, $server) && array_all($more, fn (string $right): bool => $user->can($right, $server)), 403, self::say('not_allowed'));
    }

    /** The panel cuts spaces off everything that is sent. In passwords, names of files and lines of YAML they mean something. */
    public static function untrimmed(Request $request): void
    {
        $sent = json_decode($request->getContent(), true);
        if ($request->isJson() && is_array($sent)) {
            $request->json()->replace($sent);
        }
    }

    /** The program beside Wings, or why it cannot be used, in a sentence. @return array{Program|null, string|null} */
    public static function program(Server $server): array
    {
        if (! class_exists(Program::class) || ! Extensions::isAvailable('node')) {
            return [null, self::say('no_node')];
        }
        $program = Program::of($server);
        $reason = $program->whyNot('fetch');

        return $reason === null ? [$program, null] : [null, (new Trouble($reason))->getMessage()];
    }

    /** @param array<string, string|int> $values */
    public static function say(string $key, array $values = []): string
    {
        return (string) trans("ext-importer::server.$key", $values);
    }
}
