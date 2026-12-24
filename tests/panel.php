<?php

// Everything through the real panel, its queue and a real node, on a server and an egg of its own that are deleted again.
// It needs a machine to import from: SFTP on 22 and FTP on 21 with the user somebody and the folder old, whose address the program on
// the node is allowed to reach. docker exec -e FAR=<host> -e PLAIN=<host without TLS> -e WORD=<password> <panel> php /tmp/importer-test.php
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Importer\Import;
use Importer\Place;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
foreach ([Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, Illuminate\Routing\Middleware\ThrottleRequests::class] as $class) {
    // Neither the token of the browser nor the limits per minute are looked at here.
    $app->bind($class, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
}
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$content = '';
$ask = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel, &$content, &$server): int {
    $app->forgetScopedInstances();
    $request = Request::create("/api/client/servers/$server->uuid/extensions/importer$path", $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $answer = $kernel->handle($request);
    $content = (string) $answer->getContent();
    if ($answer->getStatusCode() >= 500 && $answer->getStatusCode() !== 503) {
        echo $answer->getStatusCode(), " $method $path: ", substr($content, 0, 700), "\n";
    }

    return $answer->getStatusCode();
};
$json = function (?string $key = null) use (&$content): mixed {
    return data_get(json_decode($content, true), $key);
};

[$far, $plain, $word] = [getenv('FAR'), getenv('PLAIN'), getenv('WORD')];
$sftp = ['kind' => 'sftp', 'host' => $far, 'port' => 22, 'user' => 'somebody', 'password' => $word];
$ftps = ['kind' => 'ftp', 'host' => $far, 'port' => 21, 'user' => 'somebody', 'password' => $word, 'tls' => 'explicit'];
$ftp = [...$ftps, 'host' => $plain, 'tls' => 'none'];

$admin = User::query()->where('username', 'admin')->firstOrFail();
// A part of its own in every name: two runs on one panel leave each other alone.
$run = Str::lower(Str::random(6));
if (extension_loaded('pcntl')) {
    // Stopped from outside, it still takes its things away.
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, fn () => throw new RuntimeException('stopped'));
}
$person = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "importer-$run-$name", 'email' => "importer-$run-$name@example.test", 'name_first' => 'Importer', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
[$full, $without, $noFiles, $stranger] = [$person('full'), $person('without'), $person('nofiles'), $person('stranger')];
$egg = Egg::query()->where('name', 'Test game')->firstOrFail()->replicate();
$egg->forceFill(['uuid' => (string) Str::uuid(), 'name' => "Importer test egg $run", 'file_denylist' => ['*.secret']])->save();
DB::table('egg_variables')->insert(['egg_id' => $egg->id, 'name' => 'Start file', 'description' => '', 'env_variable' => 'SERVER_JARFILE', 'default_value' => 'server.jar', 'user_viewable' => 1, 'user_editable' => 1, 'rules' => 'required|regex:/^([\w\d._-]+)(\.jar)$/']);
$server = app(CreatesServers::class)->create(['name' => "Importer test $run", 'description' => '', 'owner_id' => $admin->id, 'egg_id' => $egg->id, 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => ['SERVER_JARFILE' => 'server.jar'],
    'memory' => 128, 'swap' => 0, 'disk' => 400, 'io' => 500, 'cpu' => 50, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 2, 'allocation_id' => Allocation::query()->whereNull('server_id')->orderByDesc('id')->value('id')]);
$settings = Extensions::settings('importer');
$keys = ['kinds', 'open_ftp', 'per_node', 'most_gb', 'places', 'keep_hours', 'mail', 'days'];
$before = collect($keys)->mapWithKeys(fn (string $key): array => [$key => $settings->get($key)])->all();
$fresh = ['kinds' => ['panel', 'sftp', 'ftp', 'archive', 'git'], 'open_ftp' => true, 'per_node' => 5, 'most_gb' => 100, 'places' => true, 'keep_hours' => 24, 'mail' => true, 'days' => 90];
$files = fn () => Daemon::server($server->fresh())->files();
$names = fn (string $folder = '/'): array => collect($files()->getDirectory($folder))->pluck('name')->sort()->values()->all();
$wait = function (User $user, string $id, int $seconds = 120) use ($ask, $json): string {
    for ($until = time() + $seconds; time() < $until; usleep(500_000)) {
        $ask($user, 'GET', "/imports/$id");
        if ($json('status') !== 'running') {
            return $json('status').($json('problem.code') ? ' '.$json('problem.code') : '');
        }
    }

    return 'still '.$json('step').' '.json_encode($json('state'));
};
$log = fn (string $event): ?ActivityLog => ActivityLog::query()->where('event', $event)->whereHas('subjects', fn ($one) => $one->where('subject_type', 'server')->where('subject_id', $server->id))->latest('id')->first();

try {
    array_map($settings->forget(...), $keys);
    $is('open FTP is off at first', false, Importer\Rules::get('open_ftp'));
    $settings->setMany($fresh);
    for ($n = 0; $n < 300 && $server->fresh()->status !== null; $n++) {
        sleep(1);
    }
    $is('installed', null, $server->fresh()->status);
    $right = 'ext.importer.import';
    Subuser::query()->forceCreate(['user_id' => $full->id, 'server_id' => $server->id, 'permissions' => [$right, 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'control.stop', 'backup.create', 'startup.read', 'startup.update']]);
    Subuser::query()->forceCreate(['user_id' => $without->id, 'server_id' => $server->id, 'permissions' => ['file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete']]);
    Subuser::query()->forceCreate(['user_id' => $noFiles->id, 'server_id' => $server->id, 'permissions' => [$right, 'file.read']]);

    // Rights on every route.
    $id = (string) Str::uuid();
    $routes = [['GET', '/'], ['POST', '/panel'], ['POST', '/panel/server'], ['POST', '/look'], ['POST', '/imports'], ['GET', '/here'], ['POST', "/imports/$id/settle"], ['GET', "/imports/$id"], ['DELETE', "/imports/$id"], ['POST', "/imports/$id/again"], ['GET', "/imports/$id/after"], ['POST', "/imports/$id/after"], ['POST', "/imports/$id/variables"], ['DELETE', '/places/1']];
    foreach ($routes as [$method, $path]) {
        $is("nobody $method $path", 401, $ask(null, $method, $path));
        $is("stranger $method $path", 404, $ask($stranger, $method, $path));
        $is("without the right $method $path", 403, $ask($without, $method, $path));
        $is("without files $method $path", 403, $ask($noFiles, $method, $path));
    }
    $ask($noFiles, 'GET', '/');
    $is('says which rights are missing', true, str_contains((string) ($json('message') ?? $json('errors.0.detail')), 'create files, change files'));
    $noFiles->forceFill(['language' => 'de'])->save();
    $ask($noFiles, 'GET', '/');
    $is('in the language of the person', true, str_contains((string) ($json('message') ?? $json('errors.0.detail')), 'Dateien erstellen'));
    $is('index', 200, $ask($full, 'GET', '/'));
    $is('ready', [true, null], [$json('ready'), $json('why')]);
    $is('may', ['stop' => true, 'empty' => true, 'copy' => true, 'settings' => true, 'variables' => true], $json('may'));
    $is('admin', 200, $ask($admin, 'GET', '/'));

    // Wrong input.
    foreach ([
        ['/look', [], 422], ['/look', ['source' => ['kind' => 'smb']], 422], ['/look', ['source' => [...$sftp, 'port' => 0]], 422], ['/look', ['source' => [...$sftp, 'host' => 'a b;c']], 422],
        ['/look', ['place' => 999999], 404], ['/look', ['source' => ['kind' => 'archive', 'address' => 'file:///etc/passwd']], 422], ['/imports', [], 422],
        ['/imports', ['source' => $sftp, 'picked' => [['folder' => 'old', 'names' => ['../x']]]], 422], ['/imports', ['source' => $sftp, 'to' => 'a.secret'], 422], ['/imports', ['source' => $sftp, 'replace' => 'maybe'], 422],
        ['/imports', ['source' => $sftp, 'picked' => [['folder' => '/a', 'names' => []], ['folder' => 'b', 'names' => []]]], 422], ['/imports', ['source' => ['kind' => 'archive', 'address' => 'https://example.com/a.zip'], 'trial' => true], 422],
        ['/panel', ['address' => 'x'], 422], ['/panel', ['address' => 'http://127.0.0.1', 'key' => 'ptlc_x'], 422], ['/panel', ['address' => 'https://10.0.0.1', 'key' => 'ptlc_x'], 422], ['/panel', ['address' => 'https://example.com', 'key' => 'ptla_x'], 422],
        ["/imports/$id/again", [], 404], ["/imports/$id/after", ['changes' => []], 404],
    ] as [$path, $body, $status]) {
        $is("wrong $path ".substr(str_replace((string) $word, '*', json_encode($body)), 0, 90), $status, $ask($full, 'POST', $path, $body));
        $is('says why', true, is_string($json('message')) || is_string($json('errors.0.detail')));
        $is('without the password', false, str_contains($content, $word));
    }

    // The key of an unknown machine, once for each person.
    $is('unknown machine', 409, $ask($full, 'POST', '/look', ['source' => $sftp]));
    $is('code', 'confirm', $json('code'));
    $key = $json('key');
    $is('a fingerprint', 1, preg_match('/^SHA256:/', (string) $key));
    $is('not started without it', 409, $ask($full, 'POST', '/imports', ['source' => $sftp]));
    $is('a made up key', 409, $ask($full, 'POST', '/look', ['source' => $sftp, 'confirm' => 'SHA256:abc']));
    $is('confirmed', 200, $ask($full, 'POST', '/look', ['source' => $sftp, 'confirm' => $key]));
    $is('sees', ['old'], array_values(array_filter(array_column($json('items'), 'name'), fn (string $name): bool => $name === 'old')));
    $is('known now', 200, $ask($full, 'POST', '/look', ['source' => $sftp, 'folder' => 'old/world']));
    $is('unknown to another', 409, $ask($admin, 'POST', '/look', ['source' => $sftp]));
    DB::table('impo_machines')->where('user_id', $full->id)->update(['key' => 'SHA256:another']);
    $is('changed key', 409, $ask($full, 'POST', '/look', ['source' => $sftp, 'confirm' => $key]));
    $is('says before', 'SHA256:another', $json('before'));
    $is('changed on purpose', 200, $ask($full, 'POST', '/look', ['source' => $sftp, 'confirm' => $key, 'changed' => true]));
    $says = fn (array $source, string $folder = ''): array => [$ask($full, 'POST', '/look', ['source' => $source, 'folder' => $folder]), $json('code')];
    $is('wrong password', [422, 'look_sign_in'], $says([...$sftp, 'password' => 'no']));
    $is('no such folder', [422, 'look_no_folder'], $says($sftp, 'nothere'));
    $is('nobody there', [422, 'look_no_connection'], $says([...$sftp, 'port' => 2]));
    $is('unknown host', [422, 'look_unknown'], $says([...$sftp, 'host' => 'nothing.example.invalid']));
    $is('private', [422, 'address_private'], $says([...$sftp, 'host' => '10.99.0.1']));
    $is('private archive, the same words', [422, 'address_private'], $says(['kind' => 'archive', 'address' => 'https://10.99.0.1/a.zip']));

    // Only compare.
    $is('trial', 202, $ask($full, 'POST', '/imports', ['source' => $sftp, 'picked' => [['folder' => 'old', 'names' => []]], 'trial' => true]));
    $trial = $json('id');
    $is('trial ends', 'done', $wait($full, $trial));
    $is('trial brings nothing', false, in_array('world', $names(), true));
    $is('trial counts', true, $json('state.looked.files') > 300 && $json('state.looked.missing') === $json('state.looked.files'));
    $is('trial can go on', true, $json('ready'));
    $is('trial does not belong to others', [false, false], [$ask($admin, 'GET', "/imports/$trial") !== 200, $json('ready')]);

    // The real thing, from what was compared, without the password again.
    $files()->putContent('/server.properties', "motd=Here\n");
    $is('bring', 202, $ask($full, 'POST', "/imports/$trial/again", ['replace' => 'never', 'on' => false, 'trial' => false]));
    $import = $json('id');
    $is('one at a time', 409, $ask($admin, 'POST', '/imports', ['source' => ['kind' => 'archive', 'address' => 'https://example.com/a.zip']]));
    // The server has never run: its folder belongs to the machine until Wings has started it once.
    $is('never ran, may not start it', 'failed not_ours', $wait($full, $import));
    $sub = Subuser::query()->where('user_id', $full->id)->where('server_id', $server->id)->first();
    $sub->forceFill(['permissions' => [...$sub->permissions, 'control.start']])->save();
    $is('goes on with the right', 202, $ask($full, 'POST', "/imports/$import/again", ['on' => true]));
    $is('brought', 'done', $wait($full, $import));
    $is('is off again', 'offline', Daemon::server($server->fresh())->details()['state'] ?? null);
    $all = $json('state.checked.files');
    // What the game wrote in the moment it was started is gone again: only the file of the person counts as kept.
    $is('kept mine', ["motd=Here\n", 1], [$files()->getContent('/server.properties'), $json('state.sums.kept')]);
    $is('links are left out', false, in_array('way', $names(), true));
    $is('files are here', true, in_array('a name with spaces.txt', $names(), true) && count($names('/world')) > 300);
    $is('the check counts', [0, true], [$json('state.checked.missing'), $all > 300]);
    $is('forgotten', [false, false], [$json('ready'), str_contains(json_encode(Import::query()->where('uuid', $import)->first()->source), $word)]);
    $is('in the log', ['server:importer.done', $full->id], [$log('server:importer.done')?->event, $log('server:importer.done')?->actor_id]);
    $is('log without password', 0, ActivityLog::query()->where('properties', 'like', "%$word%")->count());

    // What is left to do.
    $files()->putContent('/server.properties', "motd=Here\r\nserver-ip=203.0.113.7\r\nserver-port=1\r\n");
    $is('after', 200, $ask($full, 'GET', "/imports/$import/after"));
    $changes = $json('settings');
    $is('settings', ['server-ip=', "server-port={$server->allocation->port}"], array_column($changes, 'want'));
    $is('start file', ['SERVER_JARFILE', ['paper-1.21.4.jar']], [$json('start.env'), $json('start.files')]);
    $is('wrong line', 409, $ask($full, 'POST', "/imports/$import/after", ['changes' => [['file' => 'server.properties', 'line' => 2, 'now' => 'x', 'want' => 'y']]]));
    $is('two lines in one', 422, $ask($full, 'POST', "/imports/$import/after", ['changes' => [['file' => 'server.properties', 'line' => 1, 'now' => 'motd=Here', 'want' => "a\nb"]]]));
    $is('hidden file', 422, $ask($full, 'POST', "/imports/$import/after", ['changes' => [['file' => 'x.secret', 'line' => 1, 'now' => '', 'want' => 'b']]]));
    $is('change', 200, $ask($full, 'POST', "/imports/$import/after", ['changes' => array_map(fn (array $one): array => array_intersect_key($one, array_flip(['file', 'line', 'now', 'want'])), $changes)]));
    $is('changed', "motd=Here\r\nserver-ip=\r\nserver-port={$server->allocation->port}\r\n", $files()->getContent('/server.properties'));
    $is('the change is in the log', true, $log('server:file.write') !== null);
    $is('start file refused', 422, $ask($full, 'POST', "/imports/$import/variables", ['values' => ['SERVER_JARFILE' => 'a b']]));
    $is('unknown variable', 422, $ask($full, 'POST', "/imports/$import/variables", ['values' => ['NOPE' => 'x']]));
    $is('start file set', 200, $ask($full, 'POST', "/imports/$import/variables", ['values' => ['SERVER_JARFILE' => 'paper-1.21.4.jar']]));
    $is('start file is set', 'paper-1.21.4.jar', (string) $server->fresh()->variables()->where('env_variable', 'SERVER_JARFILE')->first()?->server_value);

    // Again: only what is new.
    $is('again needs the password', 409, $ask($full, 'POST', "/imports/$import/again", ['replace' => 'newer']));
    $is('says so', 'secret', $json('code'));
    $is('again', 202, $ask($full, 'POST', "/imports/$import/again", ['replace' => 'newer', 'password' => $word]));
    $is('again ends', 'done', $wait($full, $json('id')));
    $is('nothing twice', [0, "motd=Here\r\nserver-ip=\r\nserver-port={$server->allocation->port}\r\n"], [$json('state.sums.files'), $files()->getContent('/server.properties')]);

    // Empty first, after a backup, while it runs.
    Daemon::server($server->fresh())->power('start');
    for ($n = 0; $n < 60 && Daemon::server($server->fresh())->details()['state'] === 'offline'; $n++) {
        sleep(1);
    }
    sleep(4);
    $is('runs', 409, $ask($full, 'POST', '/imports', ['source' => $sftp, 'picked' => [['folder' => 'old', 'names' => ['plugins', 'server.properties']]]]));
    $is('may not empty', 403, $ask($noFiles, 'POST', '/imports', ['source' => $sftp, 'empty' => true]));
    $is('empty and copy', 202, $ask($full, 'POST', '/imports', ['source' => $sftp, 'picked' => [['folder' => 'old', 'names' => ['plugins', 'server.properties']], ['folder' => 'old/world', 'names' => ['1.dat']]], 'empty' => true, 'copy' => true, 'stop' => true, 'keep_as' => "My old host $run", 'goes' => $names()]));
    $is('empty and copy ends', 'done', $wait($full, $json('id'), 240));
    // The game writes files of its own while it runs: whatever came after the list was seen stays, and is named.
    $is('only what was picked', ['plugins', 'server.properties', 'world'], array_values(array_diff($names(), ['.trash'], $json('state.stayed') ?? [])));
    $is('its folder', ['1.dat'], $names('/world'));
    $is('there is a backup', 1, $server->backups()->nonFailed()->whereNotNull('completed_at')->count());
    $is('emptying is in the log', true, $log('server:importer.empty') !== null);

    // Nearly full and without a backup: what goes away must not lie in a trash and keep the space. 20 MiB twice do not fit into 30.
    $files()->deleteFiles('/', $names());
    $region = ['source' => $sftp, 'picked' => [['folder' => 'old/world/region', 'names' => ['r.0.1.mca']]]];
    $is('fills it', 202, $ask($full, 'POST', '/imports', $region));
    $is('filled', 'done', $wait($full, $json('id')));
    $server->fresh()->forceFill(['disk' => 30])->save();
    $is('empties the full one', 202, $ask($full, 'POST', '/imports', [...$region, 'empty' => true, 'goes' => $names()]));
    $is('has room again', 'done', $wait($full, $json('id')));
    $is('nothing in a trash', ['r.0.1.mca'], $names());
    $server->fresh()->forceFill(['disk' => 400])->save();

    // Places.
    $ask($full, 'GET', '/');
    $place = $json('places.0.id');
    $is('kept', ["My old host $run", false], [$json('places.0.name'), str_contains($content, $word)]);
    $is('encrypted', false, str_contains((string) DB::table('impo_places')->where('id', $place)->value('source'), $word));
    $is('only mine', 404, $ask($admin, 'POST', '/look', ['place' => $place]));
    $is('use it', 200, $ask($full, 'POST', '/look', ['place' => $place, 'folder' => 'old']));
    $is('import from it', 202, $ask($full, 'POST', '/imports', ['place' => $place, 'picked' => [['folder' => 'old/logs', 'names' => []]], 'to' => 'from/place']));
    $is('import from it ends', 'done', $wait($full, $json('id')));
    $is('to a folder', ['latest.log'], $names('/from/place'));
    $is('not theirs to forget', 404, $ask($admin, 'DELETE', "/places/$place"));
    $is('forget', 204, $ask($full, 'DELETE', "/places/$place"));

    // No room.
    $server->fresh()->forceFill(['disk' => 20])->save();
    $is('no room', 202, $ask($full, 'POST', '/imports', ['source' => $sftp, 'picked' => [['folder' => 'old', 'names' => []]]]));
    $is('no room ends', 'failed no_room', $wait($full, $json('id')));
    $is('nothing came', false, in_array('a name with spaces.txt', $names(), true));
    $server->fresh()->forceFill(['disk' => 400])->save();

    // FTP, with a certificate nobody vouches for, and open.
    $is('ftps', 409, $ask($full, 'POST', '/look', ['source' => $ftps]));
    $is('ftps confirmed', 200, $ask($full, 'POST', '/look', ['source' => $ftps, 'confirm' => $json('key'), 'folder' => 'old']));
    $is('ftps import', 202, $ask($full, 'POST', '/imports', ['source' => $ftps, 'picked' => [['folder' => 'old/world/region', 'names' => []]], 'to' => 'ftps']));
    $is('ftps ends', 'done', $wait($full, $json('id')));
    $is('ftps came', ['r.0.0.mca', 'r.0.1.mca'], $names('/ftps'));
    $is('open ftp', 200, $ask($full, 'POST', '/look', ['source' => $ftp, 'folder' => 'old']));
    $is('open ftp import', 202, $ask($full, 'POST', '/imports', ['source' => $ftp, 'picked' => [['folder' => 'old/plugins', 'names' => []]], 'to' => 'ftp']));
    $is('open ftp ends', 'done', $wait($full, $json('id')));
    $settings->setMany(['open_ftp' => false]);
    $is('open ftp refused', 422, $ask($full, 'POST', '/look', ['source' => $ftp]));
    $settings->setMany(['open_ftp' => true, 'kinds' => ['archive']]);
    $is('kind refused', 403, $ask($full, 'POST', '/look', ['source' => $sftp]));
    $is('panel refused', 403, $ask($full, 'POST', '/panel', ['address' => 'https://example.com', 'key' => 'x']));
    $settings->setMany($fresh);

    // Waiting in line, and stopping there.
    $settings->setMany(['per_node' => 1]);
    $other = Server::query()->where('name', 'Survival')->firstOrFail();
    $first = Import::query()->forceCreate(['uuid' => (string) Str::uuid(), 'server_id' => $other->id, 'user_id' => $admin->id, 'kind' => 'sftp', 'label' => 'x', 'source' => $sftp, 'plan' => [], 'step' => 'fetch', 'wake_at' => now()->addHour()]);
    $is('in line', 202, $ask($full, 'POST', '/imports', ['source' => $sftp, 'picked' => [['folder' => 'old', 'names' => []]]]));
    $line = $json('id');
    sleep(4);
    $ask($full, 'GET', "/imports/$line");
    $is('waits', ['running', 'slot', 'node'], [$json('status'), $json('step'), $json('state.waits')]);
    $is('stop', 202, $ask($full, 'DELETE', "/imports/$line"));
    $is('stopped', 'stopped', $wait($full, $line, 30));
    $first->delete();
    $settings->setMany($fresh);
    $is('go on', 202, $ask($full, 'POST', "/imports/$line/again", ['on' => true]));
    $is('it is the same one', $line, $json('id'));
    $is('goes on', 'done', $wait($full, $line));
    $is('not twice', 409, $ask($full, 'POST', "/imports/$line/again", ['on' => true, 'password' => $word]));
    $is('out of the list', 204, $ask($full, 'DELETE', "/imports/$line"));
    $is('is out', 404, $ask($full, 'GET', "/imports/$line"));

    // Emptying: only what was seen goes, and never a folder of another extension.
    $files()->deleteFiles('/', $names());
    $files()->createDirectory('mine', '/');
    $files()->putContent('/old.txt', 'x');
    $is('what goes', 200, $ask($full, 'GET', '/here'));
    $is('its names', ['mine', 'old.txt'], collect($json('names'))->sort()->values()->all());
    $few = ['source' => $sftp, 'picked' => [['folder' => 'old', 'names' => ['server.properties']]]];
    $is('emptying unseen', [409, 'empty_unseen'], [$ask($full, 'POST', '/imports', [...$few, 'empty' => true]), $json('code')]);
    $is('a strange name', 422, $ask($full, 'POST', '/imports', [...$few, 'empty' => true, 'goes' => ['../x']]));
    $seen = ['mine', 'old.txt'];
    $files()->putContent('/later.txt', 'x');
    $is('empties what was seen', 202, $ask($full, 'POST', '/imports', [...$few, 'empty' => true, 'goes' => $seen]));
    $is('emptied', 'done', $wait($full, $json('id')));
    $is('later ones stay and are named', [['later.txt', 'server.properties'], ['later.txt']], [array_values(array_diff($names(), ['.trash'])), $json('state.stayed')]);
    foreach ([...Importer\Closed::OURS, '.trash/x', './/.Trash/../.trash', '.versions/a'] as $to) {
        $is("not into $to", 422, $ask($full, 'POST', '/imports', [...$few, 'to' => $to]));
    }
    foreach (Importer\Closed::OURS as $name) {
        $files()->createDirectory($name, '/');
        $files()->putContent("/$name/keep.txt", 'x');
    }
    $ask($full, 'GET', '/here');
    $is('never on the list', [], array_values(array_intersect($json('names'), Importer\Closed::OURS)));
    $is('named by hand', 202, $ask($full, 'POST', '/imports', [...$few, 'empty' => true, 'goes' => [...Importer\Closed::OURS, 'later.txt']]));
    $is('and still there', ['done', count(Importer\Closed::OURS)], [$wait($full, $json('id')), count(array_intersect($names(), Importer\Closed::OURS))]);
    $files()->deleteFiles('/', Importer\Closed::OURS);
    $files()->putContent('/later.txt', 'x');
    $is('everything, but not those', 202, $ask($full, 'POST', '/imports', ['source' => $sftp, 'picked' => [['folder' => 'whole', 'names' => []]]]));
    $is('says so', ['done', ['.trash', '.worlds']], [$wait($full, $json('id')), collect($json('plan.apart'))->sort()->values()->all()]);
    $is('only the others came', [true, true, false, false], array_map(fn (string $name): bool => in_array($name, $names(), true), ['a.txt', '.hiddenfile', '.trash', '.worlds']));
    $files()->deleteFiles('/', ['a.txt', '.hiddenfile']);
    // vsftpd as it is delivered lists such names only when it is asked for them (Node 1.2.0).
    $is('names with a dot over FTP', 202, $ask($full, 'POST', '/imports', ['source' => $ftp, 'picked' => [['folder' => 'whole', 'names' => []]]]));
    $is('they came', ['done', true, false], [$wait($full, $json('id')), in_array('.hiddenfile', $names(), true), in_array('.trash', $names(), true)]);
    $files()->deleteFiles('/', ['a.txt', '.hiddenfile']);
    $is('not by its name', 422, $ask($full, 'POST', '/imports', ['source' => $sftp, 'picked' => [['folder' => 'old', 'names' => ['.versions', 'eula.txt']]]]));

    // One piece at a time, by hand: what each step asks for right before it.
    $sub = Subuser::query()->where('user_id', $full->id)->where('server_id', $server->id)->first();
    $rights = $sub->permissions;
    $piece = function (string $step, array $state = [], array $plan = []) use ($server, $full, $sftp): Import {
        app()->forgetScopedInstances();
        $import = new Import();
        $import->forceFill(['uuid' => (string) Str::uuid(), 'server_id' => $server->id, 'user_id' => $full->id, 'user_name' => 'x', 'kind' => 'sftp', 'label' => 'x', 'trial' => false, 'source' => $sftp, 'step' => $step, 'busy_at' => now(), 'state' => ['part' => 0, ...$state],
            'plan' => ['replace' => 'always', 'empty' => true, 'copy' => true, 'stop' => true, 'trial' => false, 'to' => '', 'unwrap' => false, 'parts' => [['folder' => 'old', 'names' => ['eula.txt'], 'to' => ''], ['folder' => 'old/logs', 'names' => [], 'to' => 'logs']], ...$plan]])->save();
        app(Importer\Steps::class)->go($import);

        return $import;
    };
    $lose = fn (string $right) => $sub->forceFill(['permissions' => array_values(array_diff($rights, [$right]))])->save();
    $backups = fn (): int => $server->backups()->count();
    $had = $backups();
    $lose('backup.create');
    $is('no copy without the right', ['failed', 'no_copy', $had], [($one = $piece('copy'))->status, $one->problem['code'] ?? '', $backups()]);
    $lose('file.delete');
    $is('no emptying without the right', ['failed', 'no_empty', true], [($one = $piece('empty', ['goes' => ['later.txt']]))->status, $one->problem['code'] ?? '', in_array('later.txt', $names(), true)]);
    $sub->forceFill(['permissions' => $rights])->save();
    $is('emptying nobody has seen', 'empty_unseen', $piece('empty')->problem['code'] ?? '');
    Daemon::server($server->fresh())->power('start');
    for ($n = 0; $n < 120 && (Daemon::server($server->fresh())->details()['state'] ?? '') !== 'running'; $n++) {
        // A crowded machine fails a start now and then, and nobody tells.
        if ($n % 30 === 29) {
            Daemon::server($server->fresh())->power('start');
        }
        sleep(1);
    }
    $lose('control.stop');
    $is('no stopping without the right', ['failed', 'no_stop'], [($one = $piece('off'))->status, $one->problem['code'] ?? '']);
    $is('it still runs', 'running', Daemon::server($server->fresh())->details()['state'] ?? '');
    $sub->forceFill(['permissions' => $rights])->save();
    $is('started before the second folder', ['failed', 'runs'], [($one = $piece('fetch', ['part' => 1]))->status, $one->problem['code'] ?? '']);
    $is('started before the check', ['done', true], [($one = $piece('check', ['sums' => ['files' => 1]]))->status, $one->get('unchecked')]);
    $is('not all came, then started', 'partial', $piece('check', ['sums' => ['files' => 1, 'failed' => 1]])->status);
    Daemon::server($server->fresh())->power('kill');
    for ($n = 0; $n < 60 && (Daemon::server($server->fresh())->details()['state'] ?? '') !== 'offline'; $n++) {
        sleep(1);
    }
    // At the limit a backup is refused, and no older one goes.
    $limit = $server->backup_limit;
    $server->fresh()->forceFill(['backup_limit' => 1])->save();
    $one = $piece('copy');
    $is('no room for a copy', ['failed', 'copy_full', $had], [$one->status, $one->problem['code'] ?? '', $backups()]);
    $server->fresh()->forceFill(['backup_limit' => $limit])->save();
    $settings->setMany(['most_gb' => 1]);
    $server->fresh()->forceFill(['disk' => 0])->save();
    $one = $piece('fetch', ['part' => 1, 'job' => null]);
    $is('a server without a limit goes on', ['running', null], [$one->status, $one->problem['code'] ?? null]);
    $much = new ReflectionMethod(Importer\Steps::class, 'notTooMuch');
    $steps = app(Importer\Steps::class);
    new ReflectionProperty($steps, 'server')->setValue($steps, $server->fresh());
    new ReflectionProperty($steps, 'import')->setValue($steps, $one);
    $said = '';
    try {
        $much->invoke($steps, 2 * 1024 ** 3);
    } catch (Importer\Refused $problem) {
        $said = $problem->word;
    }
    $is('but not without end', 'too_much', $said);
    $server->fresh()->forceFill(['disk' => 400])->save();
    $settings->setMany($fresh);
    Import::query()->where('server_id', $server->id)->where('user_name', 'x')->delete();

    // Going on with what somebody else began: the yes to emptying is asked again.
    $files()->putContent('/precious.txt', 'x');
    $half = $piece('empty', ['goes' => ['later.txt', 'precious.txt'], 'touched' => null], ['copy' => false, 'stop' => false]);
    $half->forceFill(['status' => 'stopped', 'busy_at' => null, 'state' => ['goes' => ['later.txt', 'precious.txt']]])->save();
    $files()->putContent('/precious.txt', 'x');
    $ask($admin, 'POST', '/look', ['source' => $sftp]);
    $ask($admin, 'POST', '/look', ['source' => $sftp, 'confirm' => $json('key')]);
    $go = "/imports/$half->uuid/again";
    $is('another must see it', [409, 'empty_unseen'], [$ask($admin, 'POST', $go, ['on' => true, 'password' => $word]), $json('code')]);
    $is('nothing is gone', true, in_array('precious.txt', $names(), true));
    $is('the one who began, too', 409, $ask($full, 'POST', $go, ['on' => true]));
    $is('with a yes of his own', 202, $ask($admin, 'POST', $go, ['on' => true, 'password' => $word, 'goes' => ['server.properties']]));
    $is('goes on, emptying only that', 'done', $wait($admin, $half->uuid));
    $is('precious is there', true, in_array('precious.txt', $names(), true));

    // One file cannot be read there: not complete, named, and tried again.
    $chmod = function (string $mode) use ($plain, $word): void {
        $curl = curl_init("ftp://$plain/");
        curl_setopt_array($curl, [CURLOPT_USERPWD => "somebody:$word", CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_QUOTE => ["SITE CHMOD $mode old/broken/closed.txt"]]);
        curl_exec($curl) === false && print('chmod: '.curl_error($curl)."\n");
    };
    $chmod('000');
    $broken = ['source' => $ftp, 'picked' => [['folder' => 'old/broken', 'names' => []]], 'to' => 'broken'];
    $is('one is closed', 202, $ask($full, 'POST', '/imports', $broken));
    $part = $json('id');
    $is('not complete', 'partial', $wait($full, $part));
    $is('named', [1, 'closed.txt', true], [$json('state.lacks'), basename((string) ($json('state.sums.problems.0.0') ?? $json('state.checked.differ.0.0'))), $json('ready')]);
    $is('in the log as such', 'server:importer.partial', $log('server:importer.partial')?->event);
    $chmod('644');
    $is('tried again', 202, $ask($full, 'POST', "/imports/$part/again", ['on' => true]));
    $is('now it is', ['done', 0], [$wait($full, $part), $json('state.lacks')]);
    $is('the file', ["closed\n", ['closed.txt', 'open.txt']], [$files()->getContent('/broken/closed.txt'), $names('/broken')]);
    $is('forgotten then', false, $json('ready'));

    // Done with it, or a day later: nothing of the other panel is left.
    $row = fn (array $more): Import => tap(new Import(), fn (Import $one) => $one->forceFill(['uuid' => (string) Str::uuid(), 'server_id' => $server->id, 'user_id' => $full->id, 'user_name' => 'x', 'kind' => 'panel', 'label' => 'x', 'trial' => false, 'source' => $sftp, 'plan' => ['to' => ''], 'state' => [], 'status' => 'partial', 'old' => ['variables' => []], 'ended_at' => now(), ...$more])->save());
    $one = $row([]);
    $is('done with it', 200, $ask($full, 'POST', "/imports/$one->uuid/settle"));
    $is('nothing left', [null, false, true], [$one->fresh()->old, $one->fresh()->source()->isWhole(), $json('state.settled')]);
    [$new, $day] = [$row(['ended_at' => now()->subHours(23)]), $row(['ended_at' => now()->subHours(25)])];
    Importer\Work::tend();
    Importer\Work::tidy();
    $is('after a day', [true, null], [$new->fresh()->old !== null, $day->fresh()->old]);
    Import::query()->where('server_id', $server->id)->where('user_name', 'x')->delete();

    // The command that unpacks starts the whole panel, so it runs only when an archive waits.
    $schedule = new Illuminate\Console\Scheduling\Schedule();
    app(Pterodactyl\Services\Extensions\ExtensionConsoleRegistry::class)->schedule($schedule);
    $unpack = collect($schedule->events())->first(fn ($event): bool => str_contains((string) $event->command, 'importer:unpack'));
    $due = fn (): bool => $unpack->filtersPass(app());
    $is('nothing waits, nothing starts', false, $due());
    $files()->putContent('/packed.txt', 'packed');
    $zip = $files()->compressFiles('/', ['packed.txt'])['name'] ?? '';
    $files()->deleteFiles('/', ['packed.txt']);
    $archive = fn (array $more = [], array $state = []): Import => $row(['kind' => 'archive', 'status' => 'running', 'step' => 'unpack', 'ended_at' => null, 'plan' => ['to' => '', 'trial' => false, 'parts' => [['folder' => '', 'names' => [], 'to' => '']]], 'state' => ['archive' => $zip, 'by_wings' => true, ...$state], ...$more]);
    $host = gethostname();
    $alive = proc_open(['php', '-r', 'sleep(60);', 'importer:unpack'], [], $pipes);
    // The scheduler of the panel runs beside this test, so what must not be taken is asked for and gone again at once.
    $look = function (Import $one) use ($due): bool {
        $said = $due();
        $one->delete();

        return $said;
    };
    $is('somebody is at it', false, $look($archive(['busy_at' => now()], ['unpacker' => "$host ".proc_get_status($alive)['pid']])));
    $is('another machine is at it', false, $look($archive(['busy_at' => now()], ['unpacker' => 'elsewhere 1'])));
    proc_terminate($alive);
    $is('not for ever', true, $look($archive(['busy_at' => now()->subHours(3)], ['unpacker' => 'elsewhere 1'])));
    $within = function (Import $one): string {
        for ($n = 0; $n < 100 && $one->fresh()->status === 'running'; $n++) {
            sleep(1);
        }

        return $one->fresh()->status;
    };
    if ($zip !== '') {
        // Broken off in the middle: whoever had it is gone. The scheduler finds it within a minute.
        $broken = $archive(['busy_at' => now()], ['unpacker' => "$host 999999999"]);
        $is('one that broke off waits', true, $due());
        $is('and goes on by itself', ['done', true, false], [$within($broken), in_array('packed.txt', $names(), true), in_array($zip, $names(), true)]);
        $files()->deleteFiles('/', ['packed.txt']);
    }
    $is('an archive', true, $zip !== '');
    $is('then nothing starts again', false, $due());
    Import::query()->where('server_id', $server->id)->where('user_name', 'x')->delete();

    // Two at once, and a file that cannot be written.
    $lock = Illuminate\Support\Facades\Cache::lock("importer:$server->id", 30);
    $lock->get();
    $is('somebody is starting one', [409, 'starts_now'], [$ask($full, 'POST', '/imports', [...$few, 'trial' => true]), $json('code')]);
    $lock->release();
    $one = $row(['status' => 'done']);
    $files()->putContent('/a.txt', "a\n");
    $files()->putContent('/b.txt', "b\n");
    app()->bind(Pterodactyl\Contracts\Files\WritesFileContents::class, fn () => new class implements Pterodactyl\Contracts\Files\WritesFileContents
    {
        public function write(Server $server, string $path, string $contents): void
        {
            $path === 'b.txt' ? throw new RuntimeException('test: cannot write') : Daemon::server($server)->files()->putContent($path, $contents);
        }
    });
    $kernelSays = $ask($full, 'POST', "/imports/$one->uuid/after", ['changes' => [['file' => 'a.txt', 'line' => 1, 'now' => 'a', 'want' => 'A'], ['file' => 'b.txt', 'line' => 1, 'now' => 'b', 'want' => 'B']]]);
    $is('says which are changed', [502, 'change_some', true, true], [$kernelSays, $json('code'), str_contains((string) $json('message'), 'a.txt'), str_contains((string) $json('message'), 'b.txt')]);
    $is('and it is so', ["A\n", "b\n"], [$files()->getContent('/a.txt'), $files()->getContent('/b.txt')]);
    $one->delete();

    // A right taken away in the middle stops it.
    $is('begins', 202, $ask($full, 'POST', '/imports', ['source' => $sftp, 'picked' => [['folder' => 'old', 'names' => []]], 'to' => 'late']));
    $late = $json('id');
    Subuser::query()->where('user_id', $full->id)->where('server_id', $server->id)->delete();
    $is('ends without the right', 'failed not_allowed', $wait($admin, $late, 60));
    $is('nothing else holds it up', 0, Import::query()->where('server_id', $server->id)->where('status', 'running')->count());
} finally {
    $settings->setMany(array_filter($before, fn (mixed $one): bool => $one !== null));
    array_map($settings->forget(...), array_keys(array_filter($before, is_null(...))));
    Place::query()->whereIn('user_id', [$full->id, $admin->id])->where('name', "My old host $run")->delete();
    foreach ($server->backups()->get() as $backup) {
        app(Pterodactyl\Contracts\Backups\DeletesBackups::class)->delete($backup);
    }
    app(DeletesServers::class)->withForce()->delete($server->fresh());
    DB::table('egg_variables')->where('egg_id', $egg->id)->delete();
    $egg->delete();
    User::query()->whereIn('id', array_map(fn (User $one): int => $one->id, [$full, $without, $noFiles, $stranger]))->delete();
    DB::table('impo_machines')->where('user_id', $admin->id)->where('machine', 'like', '%importer-%')->delete();
}
echo $wrong === 0 ? "All $asked fine.\n" : "$wrong of $asked wrong.\n";
exit($wrong === 0 ? 0 : 1);
