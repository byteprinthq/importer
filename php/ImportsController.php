<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Server;

/** Imports of one server: what there is, a new one, stop, go on. */
final class ImportsController
{
    private const array CHOICES = ['replace' => ['always', 'never', 'newer']];

    public function index(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Rules::language($user);
        $missing = Rules::missing($user, $server);
        // Somebody who sees the page but may not use it is told what is missing and who can help.
        abort_if($missing !== [] && $user->can(Rules::RIGHT, $server), 403, Rules::say('rights_missing', ['rights' => implode(', ', array_map(fn (string $right): string => Rules::say("right_$right"), $missing))]));
        Rules::need($user, $server);
        [$program, $why] = Rules::program($server);
        $kept = $server->backups()->nonFailed()->count();

        return new JsonResponse([
            'ready' => $program !== null,
            'why' => $why,
            'kinds' => $kinds = Rules::kinds($server),
            // What the plan of this server sets: the largest import in bytes, and imports within 24 hours. 0: no limit.
            'limits' => ['bytes' => Rules::planBytes($server), 'daily' => $daily = Rules::daily($server), 'used' => $daily > 0 ? count(self::today($server)) : 0],
            'open_ftp' => (bool) Rules::get('open_ftp'),
            'keep_hours' => (int) Rules::get('keep_hours'),
            'may' => [
                'stop' => $user->can('control.stop', $server),
                'empty' => $user->can('file.delete', $server),
                'copy' => $user->can('backup.create', $server) && $kept < $server->backup_limit,
                'settings' => $user->can('file.read-content', $server),
                'variables' => $user->can('startup.update', $server),
            ],
            'backups' => ['kept' => $kept, 'most' => (int) $server->backup_limit],
            'can_keep' => (bool) Rules::get('places'),
            'places' => Rules::get('places') ? Place::query()->where('user_id', $user->id)->orderBy('name')->get()->filter(fn (Place $place): bool => in_array((new Source($place->source))->kind(), $kinds, true))->values()->map->shown() : [],
            'imports' => Import::query()->where('server_id', $server->id)->orderByDesc('id')->limit(30)->get()->map(fn (Import $import): array => $import->shown($user)),
        ]);
    }

    public function show(Request $request, Server $server, string $id): JsonResponse
    {
        Rules::need($request->user(), $server);

        return new JsonResponse(self::find($server, $id)->shown($request->user()));
    }

    /** What is deleted when the server is emptied now. The page shows it, and sends back what the person has seen. */
    public function here(Request $request, Server $server): JsonResponse
    {
        Rules::need($request->user(), $server, 'file.delete');

        $names = Closed::open($server);
        if (count($names) > Path::NAMES) {
            throw new Refused('too_many_here', ['count' => count($names), 'most' => Path::NAMES]);
        }

        return new JsonResponse(['names' => $names]);
    }

    public function start(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Rules::need($user, $server);
        Rules::untrimmed($request);
        $data = $request->validate([
            'source' => ['required_without:place', 'array'], 'place' => ['nullable', 'integer'], 'keep_as' => ['nullable', 'string', 'max:80'],
            'picked' => ['array', 'min:1', 'max:'.Path::PARTS], 'picked.*.folder' => ['present', 'nullable', 'string', 'max:2048'], 'picked.*.names' => ['present', 'array', 'max:5000'], 'picked.*.names.*' => ['string', 'max:255'],
            'to' => ['nullable', 'string', 'max:1024'], 'unwrap' => ['boolean'],
            'panel' => ['nullable', 'array'], 'panel.address' => ['required_with:panel', 'string', 'max:500'], 'panel.key' => ['required_with:panel', 'string', 'max:200'], 'panel.server' => ['required_with:panel', 'string', 'max:40'],
        ] + $this->choices());
        $source = LookController::source($request, $server);
        [$program, $why] = Rules::program($server);
        $folders = $source->hasFolders();
        abort_if($program === null && $source->kind() !== 'archive', 503, (string) $why);
        $plan = $this->plan($request, $server, $program !== null);
        abort_if(! $folders && $plan['trial'], 422, Rules::say('no_compare'));

        $picked = [];
        foreach ($folders ? ($data['picked'] ?? []) : [] as $one) {
            abort_unless(array_all($one['names'], Path::isName(...)), 422, Rules::say('bad_name'));
            $folder = (string) $one['folder'];
            $picked[$folder] = array_merge($picked[$folder] ?? [], $one['names']);
        }
        $absolute = array_filter(array_keys($picked), fn (int|string $folder): bool => str_starts_with((string) $folder, '/'));
        abort_if(count($absolute) !== 0 && count($absolute) !== count($picked), 422, Rules::say('bad_name'));
        $to = Path::clean($data['to'] ?? '');
        abort_if($to !== '' && Hidden::of($server)->has($to, true), 422, Rules::say('bad_name'));
        $plan['parts'] = Path::parts($picked ?: ['' => []], $to);
        $this->notClosed($server, $plan['parts']);
        $plan['to'] = $to;
        $plan['unwrap'] = ! $folders && $program !== null && $request->boolean('unwrap');

        if ($folders) {
            // Once more, with the key of the machine: it goes with the import.
            [$source, $seen] = $source->look($program, $user, $plan['parts'][0]['folder']);
            $all = array_map(strval(...), array_column($seen['items'] ?? [], 'name'));
            $apart = array_values(array_filter($all, Closed::isOurs(...)));
            if ($apart !== [] && $plan['parts'][0]['names'] === []) {
                // "Everything" of a server with such folders: they stay there, and the result says so.
                abort_if($seen['more'] ?? false, 422, Rules::say('closed', ['name' => $apart[0]]));
                $plan['parts'][0]['names'] = array_values(array_diff($all, $apart)) ?: throw new Refused('nothing');
                $plan['apart'] = $apart;
            }
        }
        $state = $this->goes($request, $plan);
        $old = isset($data['panel']) ? new OtherPanel($data['panel']['address'], trim($data['panel']['key']))->server($data['panel']['server']) : null;

        $place = $request->filled('place') ? $request->integer('place') : null;
        if ($place === null && trim($data['keep_as'] ?? '') !== '' && Rules::get('places')) {
            abort_if(Place::query()->where('user_id', $user->id)->count() >= Place::MOST, 422, Rules::say('places_full', ['count' => Place::MOST]));
            $place = Place::query()->create(['user_id' => $user->id, 'name' => trim($data['keep_as']), 'source' => $source->data])->id;
        }

        return $this->begin($request, $server, ['source' => $source->data, 'place_id' => $place, 'kind' => $old === null ? $source->kind() : 'panel', 'label' => $source->label(), 'old' => $old, 'trial' => $plan['trial'], 'plan' => $plan, 'state' => $state]);
    }

    /** `on`: the same import goes on where it stopped. Otherwise a new one from the same place, for what has changed since. */
    public function again(Request $request, Server $server, string $id): JsonResponse
    {
        $user = $request->user();
        Rules::need($user, $server);
        Rules::untrimmed($request);
        $request->validate(['on' => ['boolean'], 'password' => ['nullable', 'string', 'max:1000'], 'key' => ['nullable', 'string', 'max:20000'], 'passphrase' => ['nullable', 'string', 'max:1000'], 'address' => ['nullable', 'string', 'max:2048'], 'confirm' => ['nullable', 'string', 'max:191'], 'changed' => ['boolean']] + ($request->boolean('on') ? ['stop' => ['boolean']] : $this->choices()));
        $before = self::find($server, $id);
        abort_if($before->status === 'running', 409, Rules::say('runs_already'));
        $kinds = Rules::kinds($server);
        abort_unless(in_array($before->source()->kind(), $kinds, true) || in_array($before->kind, $kinds, true), 403, Rules::say('kind_off'));

        $source = $before->source();
        if ($request->filled('password') || $request->filled('key') || $request->filled('address')) {
            $source = $source->with($request->only(['password', 'key', 'passphrase', 'address']));
        } elseif (! $before->hasSecretFor($user)) {
            return new JsonResponse(['message' => Rules::say('secret_gone'), 'code' => 'secret'], 409);
        } elseif (! $source->isWhole()) {
            $source = new Source($source->data + Place::query()->whereKey($before->place_id)->where('user_id', $user->id)->firstOrFail()->source);
        }
        [$program, $why] = Rules::program($server);
        abort_if($program === null && $source->kind() !== 'archive', 503, (string) $why);
        if ($source->hasFolders()) {
            [$source] = $source->look($program, $user, $before->plan['parts'][0]['folder'], $request->filled('confirm') ? $request->string('confirm')->toString() : null, $request->boolean('changed'));
        }

        $place = $before->user_id === $user->id ? $before->place_id : null;
        if ($request->boolean('on')) {
            abort_if($before->status === 'done', 409, Rules::say('is_done'));
            $plan = $before->plan;
            $plan['stop'] = $this->stops($request, $server);
            $this->notClosed($server, $plan['parts']);
            $this->allowed($request, $server, $plan, $before->get('copied') === true && $before->get('touched') === true, $before->get('emptied') === true);
            // Nothing was changed yet, and the server may have run since: then the backup is made anew.
            $keep = array_intersect_key($before->state, array_flip(['emptied', 'looked', 'total', 'total_files', 'stayed', 'touched', ...($before->get('touched') === true ? ['copied'] : [])]));
            if ($before->status === 'partial' && $plan['replace'] === 'always') {
                // Only what is missing. If somebody has played since, what is newer here stays.
                $plan['replace'] = 'newer';
            }
            if ($before->get('emptied') !== true) {
                // Whoever goes on says yes to what is deleted now, also to what somebody else has planned.
                $keep += $this->goes($request, $plan);
            }

            return $this->begin($request, $server, ['source' => $source->data, 'place_id' => $place, 'plan' => $plan, 'state' => $keep], $before);
        }
        $plan = [...$before->plan, ...$this->plan($request, $server, $program !== null)];
        abort_if(! $source->hasFolders() && $plan['trial'], 422, Rules::say('no_compare'));
        $this->notClosed($server, $plan['parts']);

        return $this->begin($request, $server, ['source' => $source->data, 'place_id' => $place, 'kind' => $before->kind, 'label' => $source->label(), 'old' => $before->old, 'trial' => $plan['trial'], 'plan' => $plan, 'state' => $this->goes($request, $plan)]);
    }

    /** The person is done with it: the password and what the other panel said are forgotten at once. */
    public function settle(Request $request, Server $server, string $id): JsonResponse
    {
        Rules::need($request->user(), $server);
        $import = self::find($server, $id);
        abort_if($import->status === 'running', 409, Rules::say('runs_already'));
        Steps::forget($import);
        $import->old = null;
        $import->put(['settled' => true]);
        $import->save();

        return new JsonResponse($import->shown($request->user()));
    }

    /** Stops a running one; what has arrived stays. One that has ended leaves the list. */
    public function stop(Request $request, Server $server, string $id): JsonResponse
    {
        Rules::need($request->user(), $server);
        $import = self::find($server, $id);
        if ($import->status !== 'running') {
            $import->delete();

            return new JsonResponse(null, 204);
        }
        abort_if($import->step === 'unpack', 409, Rules::say('unpacks'));
        Import::query()->whereKey($import->id)->update(['stop' => true]);
        // Without waiting for the next look. If a piece is being worked on right now, that one hears it.
        Work::next($import->refresh());

        return new JsonResponse(null, 202);
    }

    public function forgetPlace(Request $request, Server $server, int $place): JsonResponse
    {
        Rules::need($request->user(), $server);
        abort_if(Place::query()->whereKey($place)->where('user_id', $request->user()->id)->delete() === 0, 404, Rules::say('place_gone'));

        return new JsonResponse(null, 204);
    }

    /**
     * The imports of this server that were started within the last 24 hours, each once. The activity log is read, not our own
     * list, because an entry can be taken off that one.
     *
     * @return list<string>
     */
    public static function today(Server $server): array
    {
        return ActivityLog::query()->where('event', 'server:importer.start')->where('timestamp', '>', now()->subDay())
            ->whereHas('subjects', fn ($query) => $query->where('subject_type', $server->getMorphClass())->where('subject_id', $server->id))
            ->get()->map(fn (ActivityLog $entry): string => (string) $entry->properties->get('import', "entry-$entry->id"))->unique()->values()->all();
    }

    public static function find(Server $server, string $id): Import
    {
        return Import::query()->where('server_id', $server->id)->where('uuid', $id)->first() ?? throw new Refused('import_gone', status: 404);
    }

    /** @return array<string, list<mixed>> */
    private function choices(): array
    {
        return ['replace' => ['nullable', Rule::in(self::CHOICES['replace'])], 'empty' => ['boolean'], 'copy' => ['boolean'], 'stop' => ['boolean'], 'trial' => ['boolean']];
    }

    /** @return array<string, mixed> */
    private function plan(Request $request, Server $server, bool $program): array
    {
        $trial = $request->boolean('trial');
        $empty = ! $trial && $request->boolean('empty');
        $plan = [
            // Wings can only unpack over what is there.
            'replace' => $program ? $request->string('replace', 'always')->toString() ?: 'always' : 'always',
            'empty' => $empty,
            'copy' => ! $trial && $request->boolean('copy'),
            'stop' => ! $trial && $this->stops($request, $server),
            'trial' => $trial,
        ];
        $this->allowed($request, $server, $plan);

        return $plan;
    }

    /** A running server writes over what is brought, so it is stopped first, or the person does it. */
    private function stops(Request $request, Server $server): bool
    {
        if ($request->boolean('trial') || (Daemon::server($server)->details()['state'] ?? 'offline') === 'offline') {
            return false;
        }
        if (! $request->boolean('stop')) {
            throw new Refused('runs', status: 409);
        }

        return true;
    }

    /**
     * What goes when the server is emptied: the names the person has seen, no others.
     *
     * @param  array<string, mixed>  $plan
     * @return array{goes?: list<string>}
     */
    private function goes(Request $request, array $plan): array
    {
        if (! $plan['empty']) {
            return [];
        }
        $names = $request->input('goes');
        if (! is_array($names)) {
            throw new Refused('empty_unseen', status: 409);
        }
        abort_unless(count($names) <= Path::NAMES && array_all($names, fn (mixed $name): bool => is_string($name) && Path::isName($name)), 422, Rules::say('bad_name'));

        return ['goes' => array_values($names)];
    }

    /** @param list<array{folder: string, names: list<string>, to: string}> $parts */
    private function notClosed(Server $server, array $parts): void
    {
        $path = Closed::first($server, $parts);
        abort_if($path !== null, 422, Rules::say('closed', ['name' => (string) $path]));
    }

    /** @param array<string, mixed> $plan */
    private function allowed(Request $request, Server $server, array $plan, bool $copied = false, bool $emptied = false): void
    {
        $can = fn (string $right): bool => $request->user()->can($right, $server);
        abort_if($plan['stop'] && ! $can('control.stop'), 403, Rules::say('no_stop'));
        abort_if($plan['empty'] && ! $emptied && ! $can('file.delete'), 403, Rules::say('no_empty'));
        abort_if($plan['copy'] && ! $copied && ! $can('backup.create'), 403, Rules::say('no_copy'));
        abort_if($plan['copy'] && ! $copied && $server->backups()->nonFailed()->count() >= $server->backup_limit, 422, Rules::say('copy_full'));
    }

    /** @param array<string, mixed> $values */
    private function begin(Request $request, Server $server, array $values, ?Import $import = null): JsonResponse
    {
        abort_unless($server->isInstalled() && ! $server->isSuspended() && $server->transfer === null, 409, Rules::say('not_ready'));
        $user = $request->user();
        // Two presses at the same moment are one import.
        $make = function () use ($server, $values, $import, $user): Import {
            abort_if(Import::query()->where('server_id', $server->id)->where('status', 'running')->exists(), 409, Rules::say('runs_already'));
            $import ??= new Import(['uuid' => (string) Str::uuid(), 'server_id' => $server->id]);
            $trial = (bool) ($values['trial'] ?? $import->trial);
            // Going on with an import that was counted within the last day costs nothing again.
            if (! $trial && ($most = Rules::daily($server)) > 0) {
                $counted = self::today($server);
                if (! in_array($import->uuid, $counted, true) && count($counted) >= $most) {
                    throw new Refused('day_full', ['used' => count($counted), 'most' => $most], 429);
                }
            }
            // The size the plan gives is the one of the moment the run began.
            $values['state'] = ['most' => Rules::planBytes($server)] + ($values['state'] ?? []);
            $import->fill($values)->fill([
                'user_id' => $user->id, 'user_name' => $user->username, 'status' => 'running', 'step' => 'slot', 'problem' => null, 'ended_at' => null, 'forget_at' => null, 'busy_at' => null, 'stop' => false,
                'wake_at' => now(),
            ])->save();
            if (! $trial) {
                // Written inside the lock: these entries are what is counted.
                Activity::event('server:importer.start')->subject($server)->property(['from' => $import->label, 'to' => '/'.$import->plan['to'], 'import' => $import->uuid])->log();
            }

            return $import;
        };
        try {
            $import = Cache::lock("importer:$server->id", 10)->block(5, $make);
        } catch (LockTimeoutException) {
            throw new Refused('starts_now', status: 409);
        }
        Work::next($import);

        return new JsonResponse($import->shown($user), 202);
    }
}
