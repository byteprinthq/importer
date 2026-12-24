<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/** One piece of an import in the queue. It calls the next one itself. */
final class Work implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    public int $tries = 2;

    /** The worker of the panel stops everything after 60 seconds. */
    public int $timeout = 55;

    public string $queue = 'standard';

    public mixed $delay = null;

    public function __construct(private readonly int $import, private readonly int $turn) {}

    public function handle(Steps $steps): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        // Whoever turns the number has the piece. Everybody else finds another number.
        $mine = Import::query()->whereKey($this->import)->where('turn', $this->turn)->where('status', 'running')->whereNull('busy_at')->update(['turn' => $this->turn + 1, 'busy_at' => now()]);
        if ($mine === 0) {
            return;
        }
        $import = Import::query()->findOrFail($this->import);
        $wait = $steps->go($import);
        $runs = $import->status === 'running';
        $import->fill(['busy_at' => null, 'wake_at' => $runs ? now()->addSeconds($wait) : null]);
        if ($runs) {
            // Somebody may have pressed Stop meanwhile. That is not ours to write.
            $import->syncOriginalAttribute('stop');
        }
        $import->save();
        if ($runs && $import->step !== 'unpack') {
            self::next($import, $wait);
        }
    }

    public static function next(Import $import, int $seconds = 0): void
    {
        $job = new self($import->id, $import->turn);
        $job->delay = $seconds > 0 ? $seconds : null;
        dispatch($job);
    }

    /** Every minute, inside the scheduler: what the queue lost goes on, and passwords whose time is over are forgotten. */
    public static function tend(): void
    {
        foreach (Import::query()->where('status', 'running')->where('step', '!=', 'unpack')->where('busy_at', '<', now()->subMinutes(3))->get() as $import) {
            // Every piece can be done twice: it looks first how far things are. But not again and again, if it takes the worker with it each time.
            $on = app(Steps::class)->brokeOff($import);
            Log::warning("Importer: import $import->uuid broke off in \"$import->step\" and ".($on ? 'goes on.' : 'is given up.'));
            $import->fill(['busy_at' => null, 'wake_at' => $on ? $import->wake_at : null])->save();
            $on && self::next($import);
        }
        foreach (Import::query()->where('status', 'running')->where('step', '!=', 'unpack')->whereNull('busy_at')->where('wake_at', '<', now()->subSeconds(60))->get() as $import) {
            // The same number again: if the first one comes after all, only one of them counts.
            self::next($import);
        }
        foreach (Import::query()->where('forget_at', '<', now())->get() as $import) {
            Steps::forget($import);
            $import->save();
        }
    }

    /** Every hour: what nobody needs any more. */
    public static function tidy(): void
    {
        // Startup settings of the other panel can hold more than their names tell. A day is enough to take them over.
        Import::query()->whereNotNull('old')->where('status', '!=', 'running')->where('ended_at', '<', now()->subDay())->update(['old' => null]);
        Import::query()->where('status', '!=', 'running')->where('ended_at', '<', now()->subDays((int) Rules::get('days')))->delete();
    }
}
