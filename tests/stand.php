<?php

// For tests/plans.php: the real panel, the code that lies beside this file (not the installed one), and a stand-in for \Plans\Plans
// that can be brought in half way, so that "without Plans" is tried first. Everything written to the database is rolled back.
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';

$root = dirname(__DIR__);
$manifest = json_decode((string) file_get_contents("$root/extension.json"), true);
$namespace = array_key_first($manifest['autoload']);
$here = function () use ($root, $namespace): void {
    spl_autoload_register(function (string $class) use ($root, $namespace): void {
        $file = "$root/php/".str_replace('\\', '/', substr($class, strlen($namespace))).'.php';
        if (str_starts_with($class, $namespace) && is_file($file)) {
            require $file;
        }
    }, true, true);
};
/** The stand-in. Declared at once where the real Plans is installed, so that the real class is never loaded. */
$standIn = function (): void {
    if (! class_exists('Plans\\Plans', false)) {
        eval('namespace Plans; final class Plans {
            public static bool $open = true; public static array $limits = []; public static array $defaults = [];
            public static function open(string $extension, $server): bool { return self::$open; }
            public static function limit(string $extension, $server, string $key): mixed { return self::$limits[$key] ?? self::$defaults[$key]; }
        }');
    }
};
if (is_dir('/app/extensions/plans')) {
    $standIn();
}
$here();
$app->make(Kernel::class)->bootstrap();
$here();
app('translator')->getLoader()->addNamespace('ext-'.$manifest['id'], "$root/resources/lang");
// An installed copy may have read its words already.
app('translator')->setLoaded([]);
app()->setLocale('en');
// "Without Plans": not among the enabled ones, whether it is installed here or not.
$enabled = new ReflectionProperty(ExtensionRepository::class, 'enabled');
$enabled->setValue(app(ExtensionRepository::class), app(ExtensionRepository::class)->enabled()->forget('plans'));

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', substr((string) json_encode($got), 0, 500), "\n";
    }
};
/** The message of what was thrown, or '' */
$no = function (callable $do): string {
    try {
        $do();

        return '';
    } catch (Throwable $problem) {
        return $problem->getMessage() !== '' ? $problem->getMessage() : $problem::class;
    }
};

/** Tables of the extension, made for this test when it is not installed here. Call before $begin. */
$made = [];
$tables = function () use (&$made, $root): void {
    foreach (glob("$root/database/migrations/*.php") ?: [] as $file) {
        $source = (string) file_get_contents($file);
        preg_match("/Schema::(create|table)\('(\w+)'/", $source, $found);
        $there = Schema::hasTable($found[2]);
        preg_match_all("/->(?:timestamp|unsignedBigInteger)\('(\w+)'/", $source, $columns);
        if ($found[1] === 'create' ? ! $there : ! Schema::hasColumn($found[2], $columns[1][0])) {
            $migration = require $file;
            $migration->up();
            array_unshift($made, $migration);
        }
    }
};
$begin = function () {
    DB::beginTransaction();
};
$end = function () use (&$made, &$wrong, &$asked): never {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    foreach ($made as $migration) {
        $migration->down();
    }
    echo "$asked asked, $wrong wrong\n";
    exit($wrong === 0 ? 0 : 1);
};
set_exception_handler(function (Throwable $problem) use (&$wrong, $end): void {
    $wrong++;
    echo 'BROKE: ', $problem::class, ': ', substr($problem->getMessage(), 0, 500), "\n  at ", $problem->getFile(), ':', $problem->getLine(), "\n";
    $end();
});

/** From here on Plans is there: everything open and at the defaults of plans.json, until $plans is told otherwise. */
$plans = function () use ($root, $standIn, $enabled): void {
    $standIn();
    foreach (json_decode((string) file_get_contents("$root/plans.json"), true)['limits'] as $key => $limit) {
        \Plans\Plans::$defaults[$key] = $limit['default'];
    }
    $repository = app(ExtensionRepository::class);
    $enabled->setValue($repository, $repository->enabled()->put('plans', true));
    \Plans\Plans::$open = true;
    \Plans\Plans::$limits = [];
};
$limit = function (array $limits, bool $open = true): void {
    \Plans\Plans::$limits = $limits;
    \Plans\Plans::$open = $open;
};

$server = Server::query()->orderBy('id')->firstOrFail();
$owner = User::query()->findOrFail($server->owner_id);

/** Two processes at the same moment. Each answers true or false; what they wrote has to be taken away by the test. */
$twice = function (callable $do): array {
    $start = microtime(true) + 0.5;
    $children = [];
    for ($n = 0; $n < 2; $n++) {
        $child = pcntl_fork();
        if ($child === 0) {
            DB::purge();
            app('redis')->purge('default');
            app('redis')->purge('cache');
            app()->forgetInstance('cache');
            app()->forgetInstance('cache.store');
            Illuminate\Support\Facades\Cache::clearResolvedInstances();
            while (microtime(true) < $start) {
                usleep(1000);
            }
            try {
                $do($n);
                $code = 0;
            } catch (Throwable) {
                $code = 1;
            }
            // Without the end of PHP, which would close what the parent still uses.
            posix_kill(posix_getpid(), $code === 0 ? SIGUSR1 : SIGUSR2);
        }
        $children[] = $child;
    }
    $answers = [];
    foreach ($children as $child) {
        pcntl_waitpid($child, $status);
        $answers[] = pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGUSR1;
    }
    DB::purge();
    sort($answers);

    return $answers;
};
