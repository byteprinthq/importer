<?php

// What goes out through Zrzur Bot when an import has ended.
//   php zrzur.php stand   with a stand-in for the bot: which kind, which words, and what happens to the mail
//   php zrzur.php real    with the bot of this panel against its own pretended Zrzur (zrzur.php and check.php of ext/zrzurbot/tests in the folder api beside this file, served on 127.0.0.1:9177)

namespace {
    use Illuminate\Contracts\Console\Kernel;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Notification;
    use Illuminate\Support\Str;
    use Importer\Import;
    use Importer\Letter;
    use Importer\Rules;
    use Pterodactyl\Models\Server;
    use Pterodactyl\Models\User;
    use Pterodactyl\Services\Extensions\ExtensionRepository;

    $real = ($argv[1] ?? 'stand') === 'real';
    require '/app/vendor/autoload.php';
    $real ? require __DIR__.'/api/zrzur.php' : require __DIR__.'/hand.stand.php';
    $app = require '/app/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    config(['queue.default' => 'null']);
    Notification::fake();

    [$asked, $wrong] = [0, 0];
    $is = function (string $name, mixed $want, mixed $got) use (&$asked, &$wrong): void {
        $asked++;
        if ($want !== $got) {
            $wrong++;
            echo "WRONG $name: wanted ".json_encode($want, JSON_UNESCAPED_UNICODE).', got '.json_encode($got, JSON_UNESCAPED_UNICODE)."\n";
        }
    };
    if ($real && ZrzurBot\Bot::ready()) {
        echo "This panel has a bot of its own. Nothing was tried.\n";
        exit(2);
    }
    // All of it is emptied afterwards, so there has to be nothing before.
    if ($real && (array_filter(['links', 'posts', 'rules', 'log', 'seen'], fn (string $table): bool => DB::table("zrzurbot_$table")->exists())
        || DB::table('extension_settings')->where('extension', 'zrzurbot')->where('key', '!=', 'private_network')->exists())) {
        echo "The bot of this panel has entries or settings of its own. Nothing was tried.\n";
        exit(2);
    }
    $server = Server::query()->where('name', 'Survival')->firstOrFail();
    $name = 'importer-'.Str::lower(Str::random(6));
    $person = User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => $name, 'email' => "$name@example.test", 'name_first' => 'Importer', 'name_last' => 'Test', 'password' => Str::random(60), 'language' => 'de', 'root_admin' => false]);
    $mail = Pterodactyl\Facades\Extensions::settings('importer')->get('mail');
    // Never saved: only what the letter looks at. All of these are secrets of the old place.
    $end = function (string $status, array $more = []) use ($person, $server): void {
        $import = new Import();
        $import->forceFill(['uuid' => (string) Str::uuid(), 'server_id' => $server->id, 'user_id' => $person->id, 'user_name' => $person->username, 'kind' => 'sftp', 'label' => 'old.secret-host.example', 'trial' => false, 'status' => $status,
            'source' => ['kind' => 'sftp', 'host' => 'old.secret-host.example', 'port' => 2022, 'user' => 'secret-user', 'password' => 'secret-word'], 'plan' => ['to' => ''], 'state' => [],
            'problem' => $status === 'failed' ? ['code' => 'look_sign_in', 'values' => ['host' => 'old.secret-host.example']] : null, 'created_at' => now()->subMinutes(5), ...$more]);
        Letter::about($import, $server);
    };
    $mails = function () use ($person): int {
        $count = Notification::sent($person, Letter::class)->count();
        Notification::fake();

        return $count;
    };
    $secret = fn (mixed $what): bool => preg_match('/secret/i', (string) json_encode($what)) === 1;

    try {
        if ($real) {
            $token = 'pretended_'.bin2hex(random_bytes(24));
            store(function (array &$all) use ($token): void {
                $all = ['token' => $token, 'me' => ['_id' => '01ZB0T000000000000000000AA'], 'server' => ['_id' => '01SERVER0000000000000000AA', 'channels' => []], 'messages' => [], 'interactions' => [], 'log' => []];
            });
            $private = ZrzurBot\Bot::settings()->get('private_network') ?? 'unset';
            foreach (['api' => 'http://127.0.0.1:9177', 'bot_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA', 'private_network' => true] as $key => $value) {
                ZrzurBot\Bot::settings()->set($key, $value);
            }
            ZrzurBot\Bot::settings()->setSecret('token', $token);
            $mine = fn () => ZrzurBot\Entry::query()->where('kind', 'person')->where('user_id', $person->id);
            $is('the bot knows the kinds', ['importer.move_done', 'importer.move_failed', 'importer.move_waits'], array_values(array_filter(array_keys(ZrzurBot\Kinds::all()), fn (string $id): bool => str_starts_with($id, 'importer.'))));
            $end('done');
            $is('not connected: the mail', [1, 0], [$mails(), $mine()->count()]);
            ZrzurBot\Link::query()->create(['user_id' => $person->id, 'zrzur_id' => '01ZB0T00000000000000001MP0', 'name' => $name]);
            $end('done');
            $is('connected, nothing chosen: the mail', [1, 0], [$mails(), $mine()->count()]);
            $choose = fn (array $choices): mixed => ZrzurBot\Prefs::query()->updateOrCreate(['user_id' => $person->id], ['chosen_at' => now(), 'choices' => $choices]);
            $choose(['importer.move_done' => ['zrzur' => true, 'mail' => true]]);
            $end('done');
            $is('both', [1, 1], [$mails(), $mine()->count()]);
            $mine()->delete();
            $choose(['importer.move_done' => ['zrzur' => false, 'mail' => false]]);
            $end('done');
            $is('neither', [0, 0], [$mails(), $mine()->count()]);
            $choose(array_fill_keys(['importer.move_done', 'importer.move_failed', 'importer.move_waits'], ['zrzur' => true, 'mail' => false]));
            foreach (['done' => ['move_done', 'ist fertig'], 'failed' => ['move_failed', 'nicht geklappt'], 'partial' => ['move_waits', 'wartet auf dich']] as $status => [$kind, $part]) {
                $end($status);
                $is("$status: only Zrzur", [0, ["importer.$kind"]], [$mails(), $mine()->pluck('event')->all()]);
                ZrzurBot\Send::run();
                $sent = store(fn (array &$all): mixed => $all['messages']);
                $last = end($sent);
                $is("$status: arrives, in the language of the person", [true, true, true], [$mine()->value('state') === 'sent', str_contains((string) json_encode($last, JSON_UNESCAPED_UNICODE), $part), str_contains((string) json_encode($last, JSON_UNESCAPED_SLASHES), "/server/$server->uuidShort/importer")]);
                $is("$status: nothing of the old place", false, $secret([$sent, $mine()->get()]));
                $mine()->delete();
            }
        } else {
            $calls = function (): array {
                [$all, ZrzurBot\Hand::$calls] = [ZrzurBot\Hand::$calls, []];

                return $all;
            };
            $kinds = fn (array $all): array => array_map(fn (array $one): string => $one[0].' '.$one[1].' '.$one[2], $all);
            foreach (['done' => 'move_done', 'failed' => 'move_failed', 'partial' => 'move_waits'] as $status => $kind) {
                ZrzurBot\Hand::$says = true;
                $end($status);
                $all = $calls();
                $is("$status: once each", ["event importer $kind", "person importer $kind"], $kinds($all));
                $is("$status: only the name of the server", [['server' => 'Survival'], ['server' => 'Survival']], array_column($all, 3));
                $is("$status: nothing of the old place", false, $secret($all));
                $is("$status: no mail", 0, $mails());
            }
            $end('done', ['trial' => true]);
            $is('compared, waits to be brought', ['person importer move_waits'], $kinds($calls()));
            $end('stopped');
            $is('whoever stopped it knows', [], $kinds($calls()));
            $end('done', ['created_at' => now()]);
            $is('a short one only for the channel', ['event importer move_done'], $kinds($calls()));
            $mails();
            ZrzurBot\Hand::$says = false;
            $end('done');
            $is('the bot leaves it to us', 1, $mails());
            Rules::readAgain();
            Pterodactyl\Facades\Extensions::settings('importer')->setMany(['mail' => false]);
            Rules::readAgain();
            $end('done');
            $is('mail switched off by the owner', 0, $mails());
            Pterodactyl\Facades\Extensions::settings('importer')->setMany(['mail' => true]);
            Rules::readAgain();
            ZrzurBot\Hand::$says = null;
            $end('done');
            $is('the bot fails: the mail as before', 1, $mails());
            $calls();
            ZrzurBot\Hand::$says = true;
            app()->instance(ExtensionRepository::class, new class { public function enabled(): Illuminate\Support\Collection { return collect(); } });
            $end('done');
            $is('without the bot: the mail as before', [1, []], [$mails(), $calls()]);
            app()->forgetInstance(ExtensionRepository::class);
        }
    } finally {
        $mail === null ? Pterodactyl\Facades\Extensions::settings('importer')->forget('mail') : Pterodactyl\Facades\Extensions::settings('importer')->setMany(['mail' => $mail]);
        if ($real && isset($private)) {
            ZrzurBot\Entry::query()->where('user_id', $person->id)->delete();
            ZrzurBot\Link::query()->where('user_id', $person->id)->delete();
            ZrzurBot\Prefs::query()->whereKey($person->id)->delete();
            ZrzurBot\AdminController::clear();
            $private === 'unset' ? ZrzurBot\Bot::forget('private_network') : ZrzurBot\Bot::settings()->set('private_network', $private);
        }
        $person->delete();
    }
    echo $wrong === 0 ? "All $asked fine.\n" : "$wrong of $asked wrong.\n";
    exit($wrong === 0 ? 0 : 1);
}
