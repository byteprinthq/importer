<?php

// With Plans: sources, the size of an import, imports a day.
// Run by run.sh.
declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Importer\Allowed;
use Importer\Import;
use Importer\ImportsController;
use Importer\LookController;
use Importer\Rules;
use Importer\Source;
use Importer\Steps;
use Pterodactyl\Models\Allocation;

require __DIR__.'/stand.php';
$tables();
$begin();
Bus::fake();
// A server that is only in this transaction: nothing here looks at or holds up a server of somebody.
$server = $server->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'uuidShort' => Str::lower(Str::random(8)), 'name' => 'Importer plans test', 'external_id' => null, 'allocation_id' => Allocation::query()->whereNull('server_id')->value('id')]);
$server->saveQuietly();
$all = Rules::KINDS;
$panel = Rules::kinds();
$server->setAttribute('status', null);

$is('without: open', true, Allowed::open($server));
$is('without: sources are those of the panel', $panel, Rules::kinds($server));
$is('without: no size', 0, Rules::planBytes($server));
$is('without: no number a day', 0, Rules::daily($server));

$plans();
$is('defaults change nothing', $panel, Rules::kinds($server));
$sftp = new Source(['kind' => 'sftp', 'host' => 'example.com', 'port' => 22, 'user' => 'somebody', 'password' => 'x']);
$git = new Source(['kind' => 'git', 'address' => 'https://example.com/a.git']);
$limit([], false);
$is('closed: no sources', [], Rules::kinds($server));
$is('closed: refused', true, str_contains($no(fn () => LookController::allowed($git, $server)), 'switched off'));
$limit(['sources' => ['git']]);
$is('only git', ['git'], Rules::kinds($server));
$is('only git: git passes', '', $no(fn () => LookController::allowed($git, $server)));
$is('only git: SFTP refused', true, $no(fn () => LookController::allowed($sftp, $server)) !== '');
$limit(['sources' => ['panel']]);
$is('only panel: a typed user name is refused', true, $no(fn () => LookController::allowed($sftp, $server)) !== '');
$is('only panel: the user name of a panel passes', '', $no(fn () => LookController::allowed(new Source(['user' => 'maria.1a2b3c4d'] + $sftp->data), $server)));

// Size: what was allowed when the run began counts.
$limit(['size' => 1]);
$is('size in bytes', 1024 ** 3, Rules::planBytes($server));
$steps = new Steps;
$big = new ReflectionMethod(Steps::class, 'notTooMuch');
$set = fn (string $name, mixed $value) => (new ReflectionProperty(Steps::class, $name))->setValue($steps, $value);
$set('server', (clone $server)->setAttribute('disk', 100_000));
$set('import', (new Import)->fill(['state' => ['most' => Rules::planBytes($server)]]));
$is('size: under it', '', $no(fn () => $big->invoke($steps, 1024 ** 3)));
$is('size: over it, with the number', true, str_contains($no(fn () => $big->invoke($steps, 2 * 1024 ** 3)), '1'));

// Imports a day.
$begins = new ReflectionMethod(ImportsController::class, 'begin');
$request = Request::create('/', 'POST');
$request->setUserResolver(fn () => $owner);
$values = fn (): array => ['source' => $git->data, 'place_id' => null, 'kind' => 'git', 'label' => 'test', 'old' => null, 'trial' => false, 'plan' => ['to' => '', 'parts' => []], 'state' => []];
Import::query()->where('server_id', $server->id)->update(['status' => 'done']);
$before = count(ImportsController::today($server));
$run = function (?Import $again = null, array $given = null) use ($begins, $request, $server, $values, $no): string {
    $said = $no(fn () => $begins->invoke(new ImportsController, $request, $server, $given ?? $values(), $again));
    Import::query()->where('server_id', $server->id)->update(['status' => 'failed']);

    return $said;
};
$limit(['daily' => $before + 2, 'size' => 3]);
$is('first', '', $run());
$first = Import::query()->where('server_id', $server->id)->orderByDesc('id')->first();
$is('the size is kept with the run', 3 * 1024 ** 3, $first->get('most'));
$is('second', '', $run());
$said = $run();
$is('third is refused with the number', true, str_contains($said, (string) ($before + 2)));
$is('counted', $before + 2, count(ImportsController::today($server)));
$is('going on with a counted one is free', '', $run($first, ['plan' => $first->plan, 'state' => []]));
$limit(['daily' => 1]);
$is('lowered below what there is: a new one refused', true, $run() !== '');
$is('lowered: the entries stay', true, Import::query()->where('server_id', $server->id)->count() >= 2);
Import::query()->where('server_id', $server->id)->delete();
$is('taken off the list, it still counts', true, $run() !== '');
$limit(['daily' => 1]);
$is('comparing only is not counted', '', $run(null, ['trial' => true] + $values()));
$limit(['daily' => 0]);
$is('0: no limit', '', $run());
$held = Cache::lock("importer:$server->id", 10);
$held->get();
$is('two at once: the second waits, then is told', true, $run() !== '');
$held->release();
$end();
