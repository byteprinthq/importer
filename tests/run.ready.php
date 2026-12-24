<?php

// For run.sh: why a part cannot be tried on this panel. One line each: <part>|<reason>. Changes nothing.
//   php run.ready.php <an address of the network of the panel> <private_networks of the program on the node, or "none">
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Symfony\Component\HttpFoundation\IpUtils;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[, $address, $networks] = $argv;
$enabled = app(ExtensionRepository::class)->enabled();
$say = function (string $part, string $why): void {
    echo "$part|$why\n";
};
$there = fn (string $id): bool => $enabled->has($id);
if (! $there('importer')) {
    $say('all', 'Importer is not installed and switched on here');
}

preg_match_all('/"([^"]+)"/', $networks, $allowed);
$why = match (true) {
    ! $there('node') => 'the extension Node is not on here',
    $networks === 'none' => 'no program of Node with a readable config.toml was found for this panel (NODE_BOX=<container> names it)',
    ! IpUtils::checkIp($address, $allowed[1] ?: ['255.255.255.255/32']) => 'the program on the node may not reach the far host: private_networks does not have the network of this panel',
    ! Egg::query()->where('name', 'Test game')->exists() => 'no egg "Test game" to copy',
    ! User::query()->where('username', 'admin')->exists() => 'no user "admin"',
    ! Allocation::query()->whereNull('server_id')->exists() => 'no free allocation',
    default => null,
};
if ($why) {
    $say('big', $why);
    $say('panel', $why);
}

if (! Server::query()->where('name', 'Survival')->exists()) {
    $say('zrzur stand', 'no server "Survival" to name in the message');
    $say('zrzur real', 'no server "Survival" to name in the message');
}
$tables = ['zrzurbot_links', 'zrzurbot_posts', 'zrzurbot_rules', 'zrzurbot_log', 'zrzurbot_seen', 'zrzurbot_people'];
$why = match (true) {
    ! $there('zrzurbot') => 'Zrzur Bot is not on here',
    count(array_filter($tables, Schema::hasTable(...))) < count($tables) || ! class_exists('ZrzurBot\Hand') => 'the Zrzur Bot installed here is an older one that takes no messages from other extensions',
    ZrzurBot\Bot::ready() => 'the bot of this panel is in use',
    // All but the last is emptied afterwards, so there has to be nothing before.
    array_filter(array_slice($tables, 0, -1), fn (string $table): bool => DB::table($table)->exists()) !== []
        || DB::table('extension_settings')->where('extension', 'zrzurbot')->where('key', '!=', 'private_network')->exists() => 'the bot of this panel has entries or settings of its own',
    default => null,
};
$why && $say('zrzur real', $why);
