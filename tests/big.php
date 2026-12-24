<?php

// A crowded folder (20 000 files) with the 128 MB of the queue, names that clash, links; and what happens when a piece takes its process
// with it or the node does not answer. Through the real panel, its queue, its schedule and a real node. Run by run.sh, which starts the far host.
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Importer\Import;
use Importer\Listing;
use Importer\Steps;
use Importer\Work;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

// As much as the queue has, whatever this process was given.
ini_set('memory_limit', '128M');
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
// The queue has one as well; other extensions ask it for the language of the reader.
$app->instance('request', Request::create('/'));
foreach ([Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, Illuminate\Routing\Middleware\ThrottleRequests::class] as $class) {
    $app->bind($class, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
}
pcntl_async_signals(true);
pcntl_signal(SIGTERM, fn () => throw new RuntimeException('stopped'));

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', substr((string) json_encode($got), 0, 700), "\n";
    }
};
$note = function (string $text): void {
    echo '  ', $text, "\n";
};
$workers = function (): array {
    $all = [];
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
        if (str_contains((string) @file_get_contents($file), 'queue:work')) {
            $all[] = basename(dirname($file));
        }
    }

    return $all;
};

// The moment of the last restart that somebody asked for: an installation does that, and then other workers are no sign of a crash.
$restart = fn (): mixed => Illuminate\Support\Facades\Cache::get('illuminate:queue:restart');
$same = function (string $what) use ($is, $note, $workers, $restart, &$before, &$asked_restart): void {
    if ($restart() !== $asked_restart) {
        $note("$what: not looked at, because somebody restarted the queue meanwhile");
        [$before, $asked_restart] = [$workers(), $restart()];

        return;
    }
    $is($what, $before, $workers());
};

$run = Str::lower(Str::random(6));
$sftp = ['kind' => 'sftp', 'host' => getenv('FAR'), 'port' => 22, 'user' => 'somebody', 'password' => getenv('WORD')];
$admin = User::query()->where('username', 'admin')->firstOrFail();
$egg = Egg::query()->where('name', 'Test game')->firstOrFail()->replicate();
$egg->forceFill(['uuid' => (string) Str::uuid(), 'name' => "Importer test egg $run"])->save();
$server = null;
$ask = function (string $method, string $path, array $body = []) use ($app, $kernel, $admin, &$server): array {
    $app->forgetScopedInstances();
    $request = Request::create("/api/client/servers/$server->uuid/extensions/importer$path", $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($admin->fresh());
    $answer = $kernel->handle($request);

    return [$answer->getStatusCode(), json_decode((string) $answer->getContent(), true)];
};
$wait = function (string $id, int $seconds = 480) use ($ask): array {
    for ($until = time() + $seconds; time() < $until; sleep(1)) {
        $now = $ask('GET', "/imports/$id")[1];
        if (($now['status'] ?? '') !== 'running') {
            return $now;
        }
    }

    return $now;
};
$bring = function (string $folder, string $to, array $more = []) use ($ask, $sftp, $wait): array {
    [$status, $said] = $ask('POST', '/imports', ['source' => $sftp, 'picked' => [['folder' => $folder, 'names' => []]], 'to' => $to, 'replace' => 'always', ...$more]);

    return $status === 202 ? $wait($said['id']) : ['status' => "refused $status ".json_encode($said)];
};
$files = function () use (&$server) {
    return Daemon::server($server->fresh())->files();
};
$short = fn (array $one): string => json_encode(['status' => $one['status'], 'step' => $one['step'] ?? null, 'arrived' => $one['state']['files'] ?? null, 'problem' => $one['problem'] ?? null, 'sums' => $one['state']['sums'] ?? null, 'checked' => $one['state']['checked'] ?? null, 'lacks' => $one['state']['lacks'] ?? null], JSON_UNESCAPED_UNICODE);

try {
    $server = app(CreatesServers::class)->create(['name' => "Importer big test $run", 'description' => '', 'owner_id' => $admin->id, 'egg_id' => $egg->id, 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
        'memory' => 128, 'swap' => 0, 'disk' => 600, 'io' => 500, 'cpu' => 50, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 0, 'allocation_id' => Allocation::query()->whereNull('server_id')->orderByDesc('id')->value('id')]);
    try {
        $raw = Pterodactyl\Services\Daemon\DaemonConnection::forNode($server->node)->request('GET', "/api/servers/$server->uuid/files/list-directory", ['query' => ['directory' => '/']])->body();
        $note('while it is installed, Wings says: '.substr($raw, 0, 80));
        $is('nothing there yet is an empty list', true, is_array(Listing::read(trim($raw))));
    } catch (Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException $problem) {
        $note('while it is installed, Wings says: '.$problem->getStatusCode());
    }
    for ($n = 0; $n < 300 && $server->fresh()->status !== null; $n++) {
        sleep(1);
    }
    if ($server->fresh()->status !== null) {
        throw new RuntimeException('the node did not install the server in 5 minutes, so nothing was tried');
    }
    $files()->createDirectory('nothing', '/');
    $is('an empty folder', [], Listing::of($server->fresh(), '/nothing'));
    $files()->deleteFiles('/', ['nothing']);
    [$status, $seen] = $ask('POST', '/look', ['source' => $sftp, 'folder' => 'many']);
    if (($seen['code'] ?? '') !== '' && isset($seen['key'])) {
        [$status, $seen] = $ask('POST', '/look', ['source' => $sftp, 'folder' => 'many', 'confirm' => $seen['key']]);
    }
    $is('the far folder: 5 000 are shown, all are counted', [200, 20001, 5000, true], [$status, $seen['all'] ?? $seen, count($seen['items'] ?? []), $seen['more'] ?? null]);

    // 20 000 files into the top of the server, where most steps look.
    [$before, $asked_restart] = [$workers(), $restart()];
    $is('there are workers of the queue', true, $before !== []);
    $start = time();
    $done = $bring('many', '');
    $note('20 000 files: '.(time() - $start).' s, '.$short($done));
    $is('20 000 files arrive', ['done', 20001, 0], [$done['status'], $done['state']['sums']['files'] ?? null, $done['state']['lacks'] ?? null]);
    $same('the workers of the queue are the same');
    gc_collect_cycles();
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $start = microtime(true);
    $list = Listing::of($server->fresh());
    $note(count($list).' entries read in '.round(microtime(true) - $start, 1).' s, '.round((memory_get_peak_usage() - $base) / 1048576).' MB more at the peak');
    $is('all are listed', [20001, true], [count(array_filter($list, fn (array $one): bool => str_starts_with($one['name'], 'player-') || $one['name'] === 'server.properties')), in_array('player-20000.dat', array_column($list, 'name'), true)]);
    unset($list);
    $is('the hint was found among them', '25999', (string) (Import::query()->where('uuid', $done['id'] ?? '')->first()?->get('told', [])['port'] ?? ''));
    $is('the page afterwards', 200, $ask('GET', '/imports/'.($done['id'] ?? '').'/after')[0]);
    $is('too many to delete, in words', [422, 'too_many_here'], [($here = $ask('GET', '/here'))[0], $here[1]['code'] ?? null]);
    $again = $bring('many', '', ['replace' => 'newer']);
    $note('once more: '.$short($again));
    $is('once more: nothing to bring', ['done', 0], [$again['status'], $again['state']['sums']['files'] ?? null]);
    $same('and still the same workers');

    // A file here is a folder there, and the other way round.
    $files()->createDirectory('clash', '/');
    $files()->createDirectory('thing', '/clash');
    $files()->putContent('/clash/thing/keep.txt', 'mine');
    $files()->putContent('/clash/stuff', 'mine');
    $clash = $bring('clash', 'clash');
    $note('clash: '.$short($clash));
    $is('clash: not complete, and it says so', ['partial', true], [$clash['status'], ($clash['state']['lacks'] ?? 0) > 0]);
    $is('clash: what was here stays', ['mine', 'mine'], [$files()->getContent('/clash/thing/keep.txt'), $files()->getContent('/clash/stuff')]);
    $is('clash: the rest arrives', "fine\n", $files()->getContent('/clash/fine.txt'));

    // Links are left out, wherever they lead. Only one to a file comes, as the file it means.
    $links = $bring('links', 'links');
    $note('links: '.$short($links));
    $is('links: done', 'done', $links['status']);
    $kinds = [];
    foreach (Listing::of($server->fresh(), '/links') as $one) {
        $kinds[$one['name']] = $one['symlink'] ? 'link' : ($one['directory'] ? 'folder' : 'file');
    }
    ksort($kinds);
    $is('links: nothing here is a link', ['file' => 'file', 'real' => 'folder'], $kinds);
    $is('links: four are counted as left out', 4, $links['state']['sums']['left_out'] ?? null);

    // The same two in archives, as Wings unpacks them when Node is not there. The schedule of the panel starts it.
    $archive = function (string $name, string $folder) use ($server, $admin, $wait): array {
        $one = Import::query()->forceCreate(['uuid' => (string) Str::uuid(), 'server_id' => $server->id, 'user_id' => $admin->id, 'user_name' => 'x', 'kind' => 'archive', 'label' => 'x', 'trial' => false, 'status' => 'running', 'step' => 'unpack',
            'source' => ['kind' => 'archive', 'address' => 'https://example.com/a'], 'plan' => ['to' => $folder, 'trial' => false, 'parts' => [['folder' => '', 'names' => [], 'to' => $folder]]], 'state' => ['archive' => $name, 'by_wings' => true]]);

        return $wait($one->uuid, 150);
    };
    $work = "/tmp/impo-run/archives-$run";
    $here = "$work/in";
    mkdir("$here/stuff", 0700, true);
    file_put_contents("$here/thing", 'far');
    file_put_contents("$here/stuff/inner.txt", 'far');
    file_put_contents("$here/fine.txt", 'fine');
    shell_exec("cd $here && tar -czf $work/clash.tar.gz .");
    mkdir("$work/links/real", 0700, true);
    file_put_contents("$work/links/real/fine.txt", 'fine');
    shell_exec("cd $work/links && ln -s real/fine.txt file && ln -s /etc outside && ln -s nowhere dead && tar -czf $work/links.tar.gz .");
    foreach (['clash', 'links'] as $name) {
        $folder = "packed-$name";
        $files()->createDirectory($folder, '/');
        if ($name === 'clash') {
            $files()->createDirectory('thing', "/$folder");
            $files()->putContent("/$folder/thing/keep.txt", 'mine');
            $files()->putContent("/$folder/stuff", 'mine');
        }
        $files()->putContent("/$folder/a.tar.gz", (string) file_get_contents("$work/$name.tar.gz"));
        $said = $archive('a.tar.gz', $folder);
        $list = array_column(Listing::of($server->fresh(), "/$folder"), null, 'name');
        $note("archive with $name: ".$short($said).' '.json_encode(array_map(fn (array $one): string => $one['symlink'] ? 'link' : ($one['directory'] ? 'folder' : 'file'), $list)));
        $is("archive with $name: the archive itself is gone", false, isset($list['a.tar.gz']));
        if ($name === 'clash') {
            $is('archive with a clash: it says that it failed', 'failed', $said['status']);
            $is('archive with a clash: what was here stays', ['mine', 'mine'], [$files()->getContent("/$folder/thing/keep.txt"), $files()->getContent("/$folder/stuff")]);
        } else {
            $is('archive with links: the real file is there or it says that it failed', true, $said['status'] === 'failed' || $files()->getContent("/$folder/real/fine.txt") === 'fine');
        }
    }

    // A piece that takes its process with it each time is given up, not begun for ever.
    $row = fn (array $state, array $more = []): Import => Import::query()->forceCreate(['uuid' => (string) Str::uuid(), 'server_id' => $server->id, 'user_id' => $admin->id, 'user_name' => 'x', 'kind' => 'sftp', 'label' => 'x', 'trial' => true, 'status' => 'running', 'step' => 'look',
        'source' => $sftp, 'plan' => ['to' => '', 'trial' => true, 'stop' => false, 'copy' => false, 'empty' => false, 'replace' => 'always', 'parts' => []], 'state' => $state, ...$more]);
    $one = $row(['broken' => 2], ['busy_at' => now()->subMinutes(5)]);
    Work::tend();
    $is('the third time is the last', ['failed', 'broke_down', null], [$one->fresh()->status, $one->fresh()->problem['code'] ?? null, $one->fresh()->busy_at]);
    $one = $row([], ['busy_at' => now()->subMinutes(5)]);
    Work::tend();
    $is('the first time it goes on', true, $one->fresh()->problem === null || $one->fresh()->problem['code'] !== 'broke_down');
    $wait($one->uuid, 60);
    $one = $row(['archive' => 'none.zip', 'by_wings' => true, 'unpack_tries' => 9], ['step' => 'unpack', 'trial' => false, 'busy_at' => now(), 'plan' => ['to' => '', 'parts' => [['folder' => '', 'names' => [], 'to' => '']]]]);
    app(Steps::class)->unpack($one);
    $is('unpacking is not tried for ever either', ['failed', 'broke_down'], [$one->status, $one->problem['code'] ?? null]);
    $one->save();

    // Stop, while the node does not answer: only when it has let go of the job is this stopped. The node is only wrong inside this transaction.
    $one = $row(['job' => 'none'], ['stop' => true, 'busy_at' => now(), 'step' => 'fetch']);
    DB::beginTransaction();
    try {
        DB::table('nodes')->where('id', $server->node_id)->update(['fqdn' => 'nobody.invalid']);
        $app->forgetScopedInstances();
        $waits = app(Steps::class)->go($one);
        $is('no answer: it waits and keeps the job', ['running', true, 'none'], [$one->status, $waits > 0, $one->get('job')]);
    } finally {
        DB::rollBack();
        $app->forgetScopedInstances();
    }
    app(Steps::class)->go($one);
    $is('an answer: stopped', ['stopped', null], [$one->status, $one->get('job')]);
    $one->save();
} finally {
    if ($server !== null) {
        // What still runs is stopped first, or it would write into the folder while Wings deletes it.
        Import::query()->where('server_id', $server->id)->where('status', 'running')->update(['stop' => true]);
        for ($n = 0; $n < 60 && Import::query()->where('server_id', $server->id)->where('status', 'running')->where('step', '!=', 'unpack')->exists(); $n++) {
            sleep(1);
        }
        Import::query()->where('server_id', $server->id)->delete();
        app(DeletesServers::class)->withForce()->delete($server->fresh());
    }
    DB::table('egg_variables')->where('egg_id', $egg->id)->delete();
    $egg->delete();
    DB::table('impo_machines')->where('user_id', $admin->id)->where('machine', 'like', '%importer-%')->delete();
}
echo $wrong === 0 ? "All $asked fine.\n" : "$wrong of $asked wrong.\n";
exit($wrong === 0 ? 0 : 1);
