<?php

// What parses and calculates, without a server. Runs in the panel: docker cp tests/units.php <panel>:/tmp/ && docker exec <panel> php /tmp/units.php
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;
use Importer\Closed;
use Importer\Hidden;
use Importer\Import;
use Importer\Leftovers;
use Importer\Listing;
use Importer\OtherPanel;
use Importer\Outside;
use Importer\Path;
use Importer\Refused;
use Importer\Source;

require '/app/vendor/autoload.php';
(require '/app/bootstrap/app.php')->make(Kernel::class)->bootstrap();
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$no = function (callable $do): string {
    try {
        $do();

        return 'fine';
    } catch (Refused $problem) {
        return $problem->word;
    } catch (ValidationException $problem) {
        return implode(',', array_keys($problem->errors()));
    }
};

// Paths.
foreach ([['', ''], ['/', ''], ['../../etc', 'etc'], ['a/./b//c/', 'a/b/c'], ['a\\b', 'a/b'], ['a/../../b', 'b']] as [$in, $out]) {
    $is("clean $in", $out, Path::clean($in));
}
foreach (['', '.', '..', 'a/b', "a\nb", str_repeat('x', 256)] as $name) {
    $is('name '.substr($name, 0, 9), false, Path::isName($name));
}
$is('name fine', true, Path::isName(' ملف 1.yml '));
$is('top', 'srv/old', Path::top(['/srv/old/world', '/srv/old', '/srv/old/plugins/x']));
$is('top of none', '', Path::top([]));
$is('all', [['folder' => '', 'names' => [], 'to' => 'x']], Path::parts(['' => []], '/x/'));
$is('parts keep their folders', [
    ['folder' => 'old/plugins', 'names' => ['a.jar'], 'to' => 'here/plugins'],
    ['folder' => 'old/world/region', 'names' => ['r.mca'], 'to' => 'here/world/region'],
], Path::parts(['old/world/region' => ['r.mca', 'r.mca'], 'old/plugins' => ['a.jar']], 'here'));
$is('one folder loses its way there', 'here', Path::parts(['/deep/down/server' => []], 'here')[0]['to']);
$is('numbers as names', '1', Path::parts(['1' => ['2']], '')[0]['folder']);

// The list of a folder, read in pieces: every entry once, whatever its name holds.
$entries = fn (int $many): string => json_encode(array_map(fn (int $n): array => ['name' => "a\"},{\"name\":\"$n] ملف", 'size' => $n, 'directory' => false, 'file' => true, 'symlink' => false, 'mime' => str_repeat('x', $n % 90)], $many > 0 ? range(1, $many) : []));
foreach ([0, 1, 2, 700, 3000] as $many) {
    $list = Listing::read($entries($many));
    $is("list of $many", [$many, $many * ($many + 1) / 2, $many], [count($list ?? []), array_sum(array_column($list ?? [], 'size')), count(array_unique(array_column($list ?? [], 'name')))]);
}
$is('list: only what is needed', [['name' => 'a', 'size' => 0, 'directory' => true, 'file' => false, 'symlink' => false]], Listing::read('[{"name":"a","size":"9","directory":true,"file":1,"mode":"x"}]'));
$is('list: nothing there yet', [], Listing::read('null'));
foreach (['', '[', '{"error":"x"}', '[{"name":"a"}', '[{"size":1}]', '[{"name":3}]', '["a"]', '[{"name":"a"} {"name":"b"}]', substr($entries(3000), 0, -90).']'] as $number => $text) {
    $is("no list $number", null, Listing::read($text));
}

// Folders of our extensions: the whole list, and none of those installed here is missing in it.
foreach (['.trash', '.backups-plus', '.network', '.rusttools', '.worlds', '.games', '.market', '.versions', '.saves', '.arktools', '.cfxtools', '.zomboidtools', '.appsx'] as $folder) {
    $is("closed $folder", [true, true], [Closed::isOurs($folder), Closed::isOurs(strtoupper($folder))]);
}
$is('not closed', [false, false, false], array_map(Closed::isOurs(...), ['appsx', '.appsx2', 'world']));
foreach ([...glob('/app/extensions/*/php/*.php') ?: [], ...glob('/app/extensions/*/php/*/*.php') ?: []] as $file) {
    if (preg_match("/const string (?:OURS|FOLDER|HOME) = '(\.[a-z-]+)';/", (string) file_get_contents($file), $found) === 1) {
        $is("closed as well: $found[1] of ".explode('/', $file)[3], true, Closed::isOurs($found[1]));
    }
}

// Addresses.
foreach (['127.0.0.1', '10.1.2.3', '192.168.1.1', '172.16.0.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fe80::1', 'fc00::1', '::ffff:10.0.0.1', '224.0.0.1', 'x'] as $address) {
    $is("inside $address", false, Outside::isPublic($address));
}
foreach (['1.1.1.1', '93.184.216.34', '2606:4700::1111'] as $address) {
    $is("outside $address", true, Outside::isPublic($address));
}
$is('origin', 'https://panel.example.com:8443', Outside::origin('https://Panel.example.com:8443/server/1?x'));
$is('origin of nothing', '', Outside::origin('ftp://x'));
foreach (['http://example.com/a.zip' => 'address_https', 'https://me:word@example.com/a.zip' => 'address_https', 'https://127.0.0.1/a.zip' => 'address_private', 'https://[::1]/a.zip' => 'address_private', 'https://localhost/a.zip' => 'address_private', 'file:///etc/passwd' => 'address_https'] as $url => $word) {
    $got = $no(fn () => Outside::to($url));
    $is("refused $url", true, $got === $word || ($url === 'https://localhost/a.zip' && $got === 'address_unknown'));
}

// Sources.
$sftp = ['kind' => 'sftp', 'host' => ' old.example.com ', 'port' => '22', 'user' => 'me', 'password' => ' a word '];
$source = Source::from($sftp);
$is('host is trimmed, password is not', ['old.example.com', 22, ' a word '], [$source->data['host'], $source->data['port'], $source->data['password']]);
$is('label', 'old.example.com', $source->label());
$is('shown has no password', ['kind' => 'sftp', 'host' => 'old.example.com', 'port' => 22, 'user' => 'me', 'has_secret' => true], $source->shown());
$is('bare', false, $source->bare()->isWhole());
$is('with again', 'new', $source->bare()->with(['password' => 'new', 'host' => 'evil.example.com'])->data['password']);
$is('with keeps the host', 'old.example.com', $source->bare()->with(['password' => 'new', 'host' => 'evil.example.com'])->data['host']);
$link = Source::from(['kind' => 'archive', 'address' => 'https://example.com/a%20b.zip?token=secret']);
$is('label without what follows', 'example.com/a b.zip', $link->label());
$is('shown without what follows', 'https://example.com/a%20b.zip', $link->shown()['address']);
$is('a link with a key is a secret', false, $link->bare()->isWhole());
$is('a plain link is not', true, Source::from(['kind' => 'archive', 'address' => 'https://example.com/a.zip'])->bare()->isWhole());
$is('open git', true, Source::from(['kind' => 'git', 'address' => 'https://example.com/a.git'])->bare()->isWhole());
$is('closed git', false, Source::from(['kind' => 'git', 'address' => 'https://example.com/a.git', 'user' => 'me', 'password' => 'x'])->bare()->isWhole());
foreach ([[['kind' => 'smb'], 'kind'], [['kind' => 'sftp'], 'host,port,user'], [[...$sftp, 'host' => 'a b'], 'host'], [[...$sftp, 'host' => '-oProxyCommand=x'], 'host'], [[...$sftp, 'port' => 70000], 'port'], [['kind' => 'archive', 'address' => 'http://example.com/a.zip'], 'address'], [['kind' => 'archive', 'address' => 'https://a:b@example.com/a.zip'], 'address_login'], [['kind' => 'ftp', 'host' => 'a.example', 'port' => 21, 'user' => 'x', 'tls' => 'maybe'], 'tls'], [[], 'kind']] as [$in, $word]) {
    $is('source '.json_encode($in), $word, $no(fn () => Source::from($in)));
}

// What the egg hides.
$hidden = new Hidden(['*.key', 'private/', '!open.key', '', 7]);
$is('hidden', [true, true, false, false], [$hidden->has('a/b.key'), $hidden->has('private/x'), $hidden->has('open.key'), $hidden->has('private')]);

// What may be a secret is covered.
foreach (['DB_PW', 'ADMIN_PWD', 'S3_CREDENTIAL', 'PRIVATE_SEED', 'STEAM_API', 'RCON_PASS', 'LICENSE', 'AUTHKEY', 'BOT_PIN', 'WEBHOOK'] as $name) {
    $is("secret name $name", true, OtherPanel::secret($name, 'x'));
}
foreach (['mysql://me:word@db.example.com/x', 'redis://:word@10.0.0.1', 'https://example.com/hook?t=1', 'https://chat.example.com/api/webhooks/1234/aB3dE5fG7hJ9kL1mN3pQ5r', "-----BEGIN KEY-----\nx"] as $value) {
    $is("secret value $value", true, OtherPanel::secret('THING', $value));
}
foreach ([['SERVER_JARFILE', 'paper-1.21.4-130.jar'], ['MAX_PLAYERS', '40'], ['WORLD', 'my_world'], ['MAP_URL', 'https://example.com/map'], ['MOTD', 'Survival with friends since 2019'], ['SPIN', 'no']] as [$name, $value]) {
    $is("no secret $name", false, OtherPanel::secret($name, $value));
}

// When is an import not complete?
$lacks = fn (string $replace, ?array $checked, int $failed = 0): int => new Import()->forceFill(['plan' => ['replace' => $replace], 'state' => ['sums' => ['failed' => $failed], 'checked' => $checked]])->lacks();
$seen = ['missing' => 0, 'different' => 3, 'newer_here' => 1, 'newer_there' => 2, 'other_size' => 2, 'differ' => [['a', 'size'], ['b', 'size'], ['c', 'time']]];
$is('all here', 0, $lacks('always', ['different' => 1, 'differ' => [['a', 'time']]] + ['missing' => 0, 'other_size' => 0, 'newer_here' => 0]));
$is('other size', 2, $lacks('always', $seen));
$is('a folder in its place', 1, $lacks('always', ['missing' => 0, 'different' => 1, 'other_size' => 0, 'newer_here' => 0, 'differ' => [['a', 'kind']]]));
$is('newer here stays', 2, $lacks('newer', $seen));
$is('kept ones may differ', 0, $lacks('never', $seen));
$is('missing and not brought are the same files', 2, $lacks('never', ['missing' => 2] + $seen, 2));
$is('without a comparison', 1, $lacks('always', null, 1));

// Settings that still name the old host.
$left = new Leftovers('play.example.test', 25501, [25501, 25502], ['203.0.113.7', 'old.example.com'], 25999, ['eggs.properties' => ['server-port']]);
$lines = fn (string $file, string $text): array => array_map(fn (array $one): array => [$one['line'], $one['want'], $one['why']], $left->in($file, $text));
$is('server.properties', [[2, 'server-ip=', 'bound'], [3, 'server-port=25501', 'port'], [4, 'query.port=25501', 'port']], $lines('server.properties', "#server-port=1\nserver-ip=203.0.113.7\r\nserver-port=25999\nquery.port=25999\nmotd=Hello\nmax-players=20"));
$is('fine already', [], $lines('server.properties', "server-ip=\nserver-port=25501\nquery.port=25502\n"));
$is('address with port', [[1, '  address: "play.example.test:25501"', 'address']], $lines('plugins/x/config.yml', '  address: "203.0.113.7:25999"'));
$is('name alone', [[1, 'url: http://play.example.test/map', 'address']], $lines('plugins/x/config.yml', 'url: http://old.example.com/map'));
$is('longer names are others', [], $lines('plugins/x/config.yml', "a: 1203.0.113.7\nb: 203.0.113.70\nc: gold.example.com\nd: old.example.community"));
$is('velocity', [[1, 'bind = "0.0.0.0:25501"', 'port']], $lines('velocity.toml', 'bind = "0.0.0.0:25577"'));
$is('listener', [[2, '- host: 0.0.0.0:25501', 'port'], [3, '  query_port: 25501', 'port']], $lines('config.yml', "listeners:\n- host: 0.0.0.0:25577\n  query_port: 25577"));
$is('remarks stay', [], $lines('plugins/x/config.yml', '# 203.0.113.7'));
$is('not text', [], $lines('x.yml', "\xff\xfe 203.0.113.7"));
$is('listens on', [[1, 'bind: 0.0.0.0', 'address'], [2, 'bind-address="0.0.0.0:25501"', 'address']], $lines('chat.yml', "bind: 203.0.113.7\nbind-address=\"203.0.113.7:25999\""));
$is('hosts', ['203.0.113.7', 'old.example.com'], Leftovers::hosts([' 203.0.113.7', '127.0.0.1', 'localhost', 'Old.example.com', '0.0.0.0', 'play.example.test', '', '203.0.113.7'], 'play.example.test'));
$is('told', ['host' => '203.0.113.7', 'port' => 25999], Leftovers::told("motd=x\r\nserver-ip=203.0.113.7\r\nserver-port=25999\r\n"));
$is('told nothing', ['host' => '', 'port' => null], Leftovers::told("server-ip=\nserver-port=\n"));
$byEgg = Leftovers::byEgg('{"server.properties":{"parser":"properties","find":{"server-port":"x","query.port":"y"}},"config.yml":{"parser":"yaml","find":{"listeners[0].query_port":"x","servers.*.address":{}}}}');
$is('keys of the egg', ['server.properties' => ['server-port', 'query.port'], 'config.yml' => ['query_port', 'address']], $byEgg);
$egg = new Leftovers('h.test', 1, [1], [], null, $byEgg);
$is('the egg writes it', [], $egg->in('server.properties', "server-port=5\nquery.port=5"));
$is('byEgg of nothing', [], Leftovers::byEgg(null));
$is('change', "a\r\nB\nc", Leftovers::change("a\r\nb\nc", [['line' => 2, 'now' => 'b', 'want' => 'B']]));
$is('change keeps line ends', "A\r\nb", Leftovers::change("a\r\nb", [['line' => 1, 'now' => 'a', 'want' => 'A']]));
// A plan stored by an earlier version, with an import that still runs while the extension is updated: every later key is there.
$stored = new Import()->setRawAttributes(['plan' => json_encode(['parts' => [['folder' => '', 'names' => [], 'to' => '']], 'replace' => 'newer', 'stop' => true])]);
foreach (['unwrap' => false, 'apart' => [], 'to' => '', 'empty' => false, 'copy' => false, 'trial' => false, 'replace' => 'newer', 'stop' => true] as $key => $want) {
    $is("old plan, $key", $want, array_key_exists($key, $stored->plan) ? $stored->plan[$key] : 'not there');
}
$is('a plan without a choice writes over', 'always', new Import()->setRawAttributes(['plan' => '{"parts":[]}'])->plan['replace'] ?? 'not there');
$is('changed meanwhile', null, Leftovers::change("a\nb", [['line' => 2, 'now' => 'x', 'want' => 'B']]));
$is('line is gone', null, Leftovers::change('a', [['line' => 9, 'now' => '', 'want' => 'B']]));

echo $wrong === 0 ? "All $asked fine.\n" : "$wrong of $asked wrong.\n";
exit($wrong === 0 ? 0 : 1);
