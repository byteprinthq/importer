<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/** Archives Wings has loaded for an import without the program. Unpacking can take longer than a job in the queue may. */
final class UnpackCommand extends Command
{
    protected $signature = 'importer:unpack';

    protected $description = 'Unpack the archives that were fetched through Wings for an import.';

    public function handle(Steps $steps): int
    {
        foreach (self::waiting() as $import) {
            // Only one command gets it, even when two begin at the same moment.
            // Counted and saved before the work: a process that dies in it cannot say so, and the next one would begin the same again.
            $import->put(['unpacker' => self::me(), 'unpack_tries' => (int) $import->get('unpack_tries', 0) + 1]);
            $mine = Import::query()->whereKey($import->id)->where('status', 'running')->where('step', 'unpack')->where('turn', $import->turn)
                ->update(['turn' => $import->turn + 1, 'busy_at' => now(), 'state' => $import->getAttributes()['state']]);
            if ($mine === 0) {
                continue;
            }
            $import->refresh();
            $steps->unpack($import);
            $import->fill(['busy_at' => null, 'wake_at' => null])->save();
        }

        return self::SUCCESS;
    }

    /** Asked by the scheduler every minute: one question on an index. While the tables are missing there is nothing to do. */
    public static function waits(): bool
    {
        try {
            return self::waiting() !== [];
        } catch (QueryException) {
            return false;
        }
    }

    /** @return list<Import> nobody has them, or whoever had them is gone */
    private static function waiting(): array
    {
        return Import::query()->where('status', 'running')->where('step', 'unpack')->get()
            ->filter(fn (Import $one): bool => $one->busy_at === null || $one->busy_at < now()->subHours(2) || self::isGone((string) $one->get('unpacker', '')))->values()->all();
    }

    private static function me(): string
    {
        return gethostname().' '.getmypid();
    }

    /** A restart of the panel ends the command in the middle, and Wings has no answer for it any more. Only this machine knows its own processes. */
    private static function isGone(string $who): bool
    {
        [$machine, $process] = explode(' ', $who.' ');

        return $machine === gethostname() && is_dir('/proc/self') && ! str_contains((string) @file_get_contents("/proc/$process/cmdline"), 'importer:unpack');
    }
}
