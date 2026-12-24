<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Contracts\Files\ReadsFileContents;
use Pterodactyl\Contracts\Files\WritesFileContents;
use Pterodactyl\Contracts\Servers\UpdatesServerVariable;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Http\Server\FileSizeTooLargeException;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;
use Throwable;

/** What is left to do after an import: lines that still name the old host, variables, the name of the start file. */
final class AfterController
{
    private const int MOST_BYTES = 512 * 1024;

    private const int MOST_FILES = 40;

    public function __construct(private readonly ReadsFileContents $files) {}

    public function index(Request $request, Server $server, string $id): JsonResponse
    {
        $user = $request->user();
        Rules::need($user, $server);
        $import = ImportsController::find($server, $id);
        $old = $import->old ?? [];
        $seesStart = $user->can('startup.read', $server);

        return new JsonResponse([
            'settings' => $user->can('file.read-content', $server) ? $this->settings($import, $server) : null,
            'start' => $seesStart ? $this->start($server) : null,
            'variables' => $seesStart ? OtherPanel::compare($server, $old['variables'] ?? []) : [],
            'databases' => $user->can('database.read', $server) ? ($old['databases'] ?? []) : [],
        ]);
    }

    /** @return list<array{file: string, line: int, now: string, want: string, why: string}> */
    private function settings(Import $import, Server $server): array
    {
        $old = $import->old ?? [];
        $main = $server->allocation;
        $host = (string) ($main?->ip_alias ?: $main?->ip);
        $source = $import->source()->data;
        $ports = array_filter($old['ports'] ?? [], is_array(...));
        $names = [$source['host'] ?? '', $old['host'] ?? '', ...array_column($ports, 'ip'), ...array_column($ports, 'alias'), $import->get('told', [])['host'] ?? ''];
        $hosts = Leftovers::hosts($names, $host, (string) $main?->ip);
        $leftovers = new Leftovers(
            $host,
            (int) $main?->port,
            array_values($server->allocations()->pluck('port')->map(intval(...))->all()),
            $hosts,
            array_find($ports, fn (array $one): bool => (bool) $one['main'])['port'] ?? $import->get('told', [])['port'] ?? null,
            Leftovers::byEgg($server->egg?->inherit_config_files),
        );
        $all = [];
        foreach ($this->places($import, $server, $hosts) as $file) {
            $text = $this->read($server, $file);
            $all = [...$all, ...($text === null ? [] : $leftovers->in($file, $text))];
        }

        return array_slice($all, 0, 200);
    }

    /** Changes the lines the person has chosen. */
    public function change(Request $request, Server $server, string $id, WritesFileContents $writer): JsonResponse
    {
        Rules::need($request->user(), $server, 'file.read-content');
        ImportsController::find($server, $id);
        Rules::untrimmed($request);
        $data = $request->validate(['changes' => ['required', 'array', 'min:1', 'max:200'], 'changes.*.file' => ['required', 'string', 'max:1024'], 'changes.*.line' => ['required', 'integer', 'min:1'],
            'changes.*.now' => ['present', 'string', 'max:2000'], 'changes.*.want' => ['present', 'nullable', 'string', 'max:2000', 'not_regex:/[\r\n]/']]);
        $hidden = Hidden::of($server);
        $files = [];
        foreach ($data['changes'] as $one) {
            $file = Path::clean($one['file']);
            abort_if($file === '' || $hidden->has($file), 422, Rules::say('bad_name'));
            $files[$file][] = ['line' => (int) $one['line'], 'now' => $one['now'], 'want' => (string) $one['want']];
        }
        // First all are looked at, so that it is all of them or none.
        $new = [];
        foreach ($files as $file => $changes) {
            $text = $this->read($server, (string) $file);
            $new[$file] = $text === null ? null : Leftovers::change($text, $changes);
            abort_if($new[$file] === null, 409, Rules::say('file_changed', ['file' => $file]));
        }
        $done = [];
        foreach ($new as $file => $text) {
            self::each((string) $file, $done, fn () => $writer->write($server, (string) $file, $text));
        }

        return new JsonResponse(['files' => count($new)]);
    }

    public function variables(Request $request, Server $server, string $id, UpdatesServerVariable $variables): JsonResponse
    {
        Rules::need($request->user(), $server, 'startup.update');
        $import = ImportsController::find($server, $id);
        Rules::untrimmed($request);
        $data = $request->validate(['take' => ['required_without:values', 'array', 'min:1', 'max:200'], 'take.*' => ['string', 'max:191'], 'values' => ['array', 'min:1', 'max:200'], 'values.*' => ['nullable', 'string', 'max:4000']]);
        // What is taken over stays here: the browser only names it.
        $there = array_column($import->old['variables'] ?? [], 'value', 'env');
        $values = array_intersect_key($there, array_flip($data['take'] ?? [])) + ($data['values'] ?? []);
        abort_if($values === [], 422, Rules::say('bad_value', ['name' => mb_substr(implode(', ', $data['take'] ?? []), 0, 100)]));
        $known = $server->variables()->where('user_viewable', true)->where('user_editable', true)->get()->keyBy('env_variable');
        foreach ($values as $env => $value) {
            $variable = $known->get($env);
            abort_unless($variable instanceof EggVariable && OtherPanel::fits($variable, (string) $value), 422, Rules::say('bad_value', ['name' => $variable->name ?? mb_substr((string) $env, 0, 100)]));
        }
        $done = [];
        foreach ($values as $env => $value) {
            self::each($known->get($env)->name, $done, fn () => $variables->update($server, $known->get($env)->id, (string) $value));
        }

        return new JsonResponse(['count' => count($values)]);
    }

    /**
     * One of several changes. When it fails, the person is told which ones are made already.
     *
     * @param  list<string>  $done
     */
    private static function each(string $name, array &$done, callable $change): void
    {
        try {
            $change();
        } catch (Throwable $problem) {
            report($problem);
            throw $done === [] ? new Refused('change_none', ['name' => $name], 502) : new Refused('change_some', ['name' => $name, 'done' => implode(', ', $done)], 502);
        }
        $done[] = $name;
    }

    /** @param list<string> $hosts @return list<string> */
    private function places(Import $import, Server $server, array $hosts): array
    {
        $to = $import->plan['to'] ?? '';
        try {
            // Wings has no gentle answer for a file that is not there, so it is asked for the names first.
            $there = array_column(Listing::of($server, '/'.$to), 'name');
        } catch (DaemonConnectionException|Refused) {
            $there = [];
        }
        $places = array_map(fn (string $name): string => Path::join($to, $name), array_values(array_intersect(['server.properties', 'velocity.toml', 'config.yml'], $there)));
        if ($hosts !== [] && class_exists(Program::class) && ($program = Program::of($server))->can('search')) {
            try {
                foreach ($hosts as $host) {
                    $hits = $program->search(['text' => $host, 'look_in' => 'text', 'folder' => $to, 'only' => ['*.{yml,yaml,properties,toml,conf,cfg,ini,json,txt}'], 'except' => ['logs', 'cache', 'crash-reports'], 'hits' => 300, 'per_file' => 1, 'seconds' => 8]);
                    foreach ($hits as $hit) {
                        $places[] = (string) $hit['path'];
                    }
                }
            } catch (Trouble) {
                // The files everybody has are looked at all the same.
            }
        }

        return array_slice(array_values(array_unique($places)), 0, self::MOST_FILES);
    }

    /** The start file is named in a variable. If no file has that name, one of these is probably meant. @return array<string, mixed>|null */
    private function start(Server $server): ?array
    {
        $variable = $server->variables()->where('user_viewable', true)->where('user_editable', true)->get()->first(fn (EggVariable $one): bool => str_contains($one->env_variable, 'JAR'));
        if ($variable === null) {
            return null;
        }
        $now = (string) ($variable->server_value ?? $variable->default_value);
        try {
            $names = array_map(fn (array $one): string => $one['file'] ? $one['name'] : '', Listing::of($server));
        } catch (Refused) {
            // Too many to look for it.
            return null;
        }
        $jars = array_values(array_filter($names, fn (string $name): bool => str_ends_with(strtolower($name), '.jar') && OtherPanel::fits($variable, $name)));

        return in_array($now, $names, true) || str_contains($now, '/') || $jars === [] ? null : ['env' => $variable->env_variable, 'name' => $variable->name, 'now' => $now, 'files' => array_slice($jars, 0, 50)];
    }

    private function read(Server $server, string $file): ?string
    {
        if (Hidden::of($server)->has($file)) {
            return null;
        }
        try {
            return $this->files->read($server, '/'.$file, self::MOST_BYTES);
        } catch (FileSizeTooLargeException) {
            return null;
        } catch (DaemonConnectionException) {
            // Gone meanwhile, or a folder.
            return null;
        }
    }
}
