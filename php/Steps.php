<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Contracts\Files\ReadsFileContents;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Service\Backup\TooManyBackupsException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Activity\ActivityLogTargetableService;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * An import, one small piece at a time, so that the queue of the panel is never held up:
 *
 *   slot    wait until the node has room for another import
 *   look    compare both sides: is the other one there, does it fit
 *   off     the server is stopped
 *   copy    a backup of what is here
 *   empty   delete what is here
 *   fetch   bring the files, one job of the program for each folder
 *   own     only for a server that has never run: Wings gives its folder to the servers' user at a start, not before
 *   unpack  only without the program: Wings unpacks the archive (from the schedule, because it takes long)
 *   check   compare again
 *
 * Nothing here is touched before "look" is through.
 */
final class Steps
{
    private const int BREAKS = 3;

    private Import $import;

    private Server $server;

    /** @return int seconds until the next piece */
    public function go(Import $import): int
    {
        $this->import = $import;
        Rules::readAgain();
        $server = $import->server();
        $user = $import->user();
        if ($server === null) {
            return $this->end('failed', 'gone');
        }
        $this->server = $server;
        if ($user === null || ! Rules::may($user, $server)) {
            return $this->giveUp('not_allowed');
        }
        // What is done here is done by this person, and the activity log says so.
        app(ActivityLogTargetableService::class)->setActor($user);
        if (! $server->isInstalled() || $server->isSuspended() || $server->transfer !== null) {
            app(ActivityLogTargetableService::class)->reset();

            return $this->giveUp('not_ready');
        }
        try {
            if ($import->stop) {
                $this->stopJob();
                if ($import->step === 'own' && $import->get('own_since') !== null) {
                    app(SendsServerPower::class)->send($server, 'kill');
                }

                return $this->end('stopped');
            }
            $wait = $this->step();
            $import->put(['silent_since' => null, 'broken' => null]);

            return $wait;
        } catch (Refused $problem) {
            return $this->end('failed', $problem->word, $problem->values);
        } catch (Trouble $trouble) {
            // A node with its hands full, or one that is just being updated, is asked again as well.
            return in_array($trouble->reason, ['silent', 'busy', 'updating'], true) ? $this->silent() : $this->endNode($trouble->reason, $trouble->detail);
        } catch (ConnectionException|DaemonConnectionException $problem) {
            return $this->silent($problem);
        } catch (Throwable $problem) {
            report($problem);

            return $this->end('failed', 'inside');
        } finally {
            app(ActivityLogTargetableService::class)->reset();
        }
    }

    /** Ends, but not before the node has let go of its job. */
    private function giveUp(string $word): int
    {
        try {
            $this->stopJob();
        } catch (Trouble|ConnectionException|DaemonConnectionException) {
            return $this->silent();
        }

        return $this->end('failed', $word);
    }

    /** Called when a piece broke off, not by an error but with the whole process: how often in the same place is counted, or it would go on for ever. */
    public function brokeOff(Import $import): bool
    {
        $this->import = $import;
        $times = (int) $import->get('broken', 0) + 1;
        $import->put(['broken' => $times]);
        if ($times < self::BREAKS) {
            return true;
        }
        $server = $import->server();
        if ($server !== null) {
            $this->server = $server;
            try {
                $this->stopJob();
            } catch (Throwable) {
                // The node does not answer either. This one ends all the same.
            }
        }
        $this->end('failed', 'broke_down');

        return false;
    }

    private function step(): int
    {
        return match ($this->import->step) {
            'slot' => $this->slot(),
            'look' => $this->look(),
            'off' => $this->off(),
            'copy' => $this->copy(),
            'empty' => $this->empty(),
            'fetch' => $this->fetch(),
            'own' => $this->own(),
            'unpack' => 20,
            'check' => $this->check(),
            default => $this->end('failed', 'inside'),
        };
    }

    private function to(string $step): int
    {
        $this->import->step = $step;
        $this->import->put(['part' => 0, 'job' => null, 'done' => 0, 'files' => 0, 'now' => '', 'rate' => null, 'before' => 0, 'files_before' => 0, 'waits' => null]);

        return 0;
    }

    private function slot(): int
    {
        // The oldest ones of this node have the places.
        $first = Import::query()->where('status', 'running')->whereIn('server_id', Server::query()->where('node_id', $this->server->node_id)->select('id'))
            ->orderByRaw("CASE WHEN step = 'slot' THEN 1 ELSE 0 END")->orderBy('id')->limit((int) Rules::get('per_node'))->pluck('id');
        if (! $first->contains($this->import->id)) {
            $this->import->put(['waits' => 'node']);

            return 10;
        }

        return $this->to($this->import->source()->hasFolders() ? 'look' : $this->afterLook());
    }

    private function look(): int
    {
        return $this->parts(['compare' => true], function (array $sums): int {
            $all = ['files' => 0, 'bytes' => 0, 'same' => 0, 'missing' => 0, 'missing_bytes' => 0, 'different' => 0, 'newer_here' => 0, 'newer_there' => 0, 'left_out' => 0, 'differ' => []];
            $sums = [...$all, ...$sums];
            $this->import->put(['looked' => $sums, 'total' => $sums['bytes'], 'total_files' => $sums['files']]);
            if ($this->import->trial) {
                return $this->end('done');
            }
            if ($sums['files'] === 0) {
                return $this->end('failed', 'nothing');
            }
            $this->notTooMuch($sums['bytes']);
            $limit = $this->server->disk * 1024 * 1024;
            if ($limit > 0) {
                $empties = $this->empties();
                [$used, $stays] = $this->used();
                $left = max(0, $limit - ($empties ? $stays : $used));
                $needs = $empties ? $sums['bytes'] : $sums['missing_bytes'];
                if ($needs > $left) {
                    return $this->end('failed', 'no_room', ['needs' => self::size($needs), 'left' => self::size($left)]);
                }
            }

            return $this->to($this->afterLook());
        });
    }

    private function afterLook(): string
    {
        return $this->import->plan['stop'] && ! $this->import->trial ? 'off' : $this->afterOff();
    }

    private function afterOff(): string
    {
        return match (true) {
            $this->import->plan['copy'] && ! $this->import->get('copied') => 'copy',
            $this->empties() => 'empty',
            default => 'fetch',
        };
    }

    private function empties(): bool
    {
        return $this->import->plan['empty'] && ! $this->import->get('emptied');
    }

    /**
     * What the server takes on the disk, and how much of it stays when it is emptied: a trash, for example.
     * Wings counts every few minutes only and does not see at once what the program has written, so the program is asked first.
     *
     * @return array{int, int}
     */
    private function used(): array
    {
        [$program] = Rules::program($this->server);
        $sizes = [];
        try {
            $sizes = $program?->sizes('', 1, 20) ?? [];
        } catch (Trouble) {
            // Then what Wings says has to do.
        }
        $goes = $this->import->get('goes', []);
        $stays = array_sum(array_column(array_filter($sizes['entries'] ?? [], fn (array $one): bool => ! in_array(ltrim((string) $one['name'], '/'), $goes, true)), 'size'));

        return [max((int) ($sizes['size'] ?? 0), ($sizes['early'] ?? true) ? $this->details()['utilization']['disk_bytes'] : 0), (int) $stays];
    }

    /**
     * The plan of the server sets how large an import may be. And a server without a limit of its own must not fill the disk
     * of the node by mistake.
     */
    private function notTooMuch(int $bytes): void
    {
        $plan = (int) $this->import->get('most', 0);
        if ($plan > 0 && $bytes > $plan) {
            throw new Refused('too_much_plan', ['needs' => self::size($bytes), 'most' => self::size($plan)]);
        }
        $most = (int) Rules::get('most_gb') * 1024 ** 3;
        if ($this->server->disk <= 0 && $most > 0 && $bytes > $most) {
            throw new Refused('too_much', ['needs' => self::size($bytes), 'most' => self::size($most)]);
        }
    }

    /** The rights of a person can change while the import runs, so each dangerous step asks for its own right once more. */
    private function still(string $right, string $word): void
    {
        if (! $this->import->user()?->can($right, $this->server)) {
            throw new Refused($word);
        }
    }

    private function off(): int
    {
        $state = $this->details()['state'];
        if ($state === 'offline') {
            return $this->to($this->afterOff());
        }
        $asked = $this->import->get('stop_asked');
        if ($asked === null) {
            $this->still('control.stop', 'no_stop');
            app(SendsServerPower::class)->send($this->server, 'stop');
            $this->import->put(['stop_asked' => time(), 'stop_sent' => time()]);
        } elseif ($state !== 'stopping' && time() - $this->import->get('stop_sent', $asked) > 20) {
            // While a start is still at work, Wings drops the wish to stop, and tells nobody.
            $this->still('control.stop', 'no_stop');
            app(SendsServerPower::class)->send($this->server, 'stop');
            $this->import->put(['stop_sent' => time()]);
        }
        if ($asked !== null && time() - $asked > 180) {
            $this->import->put(['stop_asked' => null]);

            return $this->end('failed', 'not_stopped');
        }

        return 3;
    }

    /** The server must not run while its files change: it would write its own over them. */
    private function mustBeOff(): void
    {
        if ($this->details()['state'] !== 'offline') {
            throw new Refused('runs');
        }
    }

    private function copy(): int
    {
        $uuid = $this->import->get('backup');
        if ($uuid === null) {
            $this->still('backup.create', 'no_copy');
            try {
                // At the limit this refuses. It never makes room by deleting an older one.
                $backup = app(InitiatesBackups::class)->initiate($this->server, Rules::say('backup_name', ['date' => now()->format('Y-m-d H:i')]));
            } catch (TooManyBackupsException) {
                return $this->end('failed', 'copy_full');
            } catch (TooManyRequestsHttpException) {
                $this->import->put(['waits' => 'backup']);
                $tries = $this->import->get('backup_tries', 0) + 1;
                $this->import->put(['backup_tries' => $tries]);

                return $tries > 40 ? $this->end('failed', 'copy_failed') : 30;
            }
            $this->import->put(['backup' => $backup->uuid, 'waits' => null]);
            // At once: a second backup would be made if this were lost.
            $this->import->save();

            return 3;
        }
        $backup = Backup::query()->where('uuid', $uuid)->first();
        if ($backup === null || ($backup->completed_at !== null && ! $backup->is_successful)) {
            $this->import->put(['backup' => null]);

            return $this->end('failed', 'copy_failed');
        }
        if ($backup->completed_at === null) {
            return 4;
        }
        $this->import->put(['copied' => true]);

        return $this->to($this->afterOff());
    }

    private function empty(): int
    {
        $this->mustBeOff();
        $this->still('file.delete', 'no_empty');
        // Only what the person has seen in the list and said yes to. What turned up later stays.
        $goes = $this->import->get('goes') ?? throw new Refused('empty_unseen');
        $there = Closed::open($this->server);
        $left = array_values(array_intersect($there, $goes));
        $tries = $this->import->get('empty_tries', 0);
        if ($left === []) {
            $this->import->put(['emptied' => true, 'stayed' => array_slice(array_values(array_diff($there, $goes)), 0, 50)]);
            Activity::event('server:importer.empty')->subject($this->server)->property('copy', (bool) $this->import->get('copied'))->log();

            return $this->to('fetch');
        }
        if ($tries >= 30) {
            return $this->end('failed', 'not_empty', ['name' => $left[0]]);
        }
        if ($tries === 0) {
            // A trash is a good thing without a backup, but it keeps taking the space. Only when both fit.
            $limit = $this->server->disk * 1024 * 1024;
            $both = $this->used()[0] + (int) $this->import->get('total', 0);
            $this->import->put(['empty_soft' => ! $this->import->get('copied') && ($limit <= 0 || $both <= $limit)]);
        }
        $this->import->put(['empty_tries' => $tries + 1, 'now' => $left[0], 'files' => count($left), 'touched' => true]);
        $names = array_slice($left, 0, 50);
        try {
            if ($this->import->get('empty_soft')) {
                app(DeletesFiles::class)->delete($this->server, '/', $names);
            } else {
                Daemon::server($this->server)->files()->deleteFiles('/', $names);
            }
        } catch (ConnectionException|DaemonConnectionException $problem) {
            // Deleting a big world takes longer than the panel waits. Wings goes on, and the next look shows how far it is.
            if ($problem instanceof DaemonConnectionException && $problem->getStatusCode() < 500) {
                throw $problem;
            }

            return 5;
        }

        return 1;
    }

    private function fetch(): int
    {
        // Before every folder and at every look in between: somebody may have started it meanwhile.
        try {
            $this->mustBeOff();
        } catch (Refused $problem) {
            $this->stopJob();
            throw $problem;
        }
        $this->import->put(['touched' => true]);
        [$program] = Rules::program($this->server);
        if ($program === null && $this->import->source()->kind() === 'archive') {
            return $this->byWings();
        }
        $plan = $this->import->plan;

        return $this->parts(['replace' => $plan['replace'], 'unwrap' => $plan['unwrap']], function (array $sums): int {
            $this->import->put(['sums' => $sums]);
            if (($sums['failed'] ?? 0) > 0 && ($sums['files'] ?? 0) + ($sums['same'] ?? 0) + ($sums['kept'] ?? 0) === 0) {
                return $this->end('failed', 'none_came');
            }

            return $this->import->source()->hasFolders() ? $this->to('check') : $this->end($this->import->lacks() > 0 ? 'partial' : 'done');
        });
    }

    /** Started for a moment and stopped again, before the game has done anything. Wings hands the folder over before it starts the process. */
    private function own(): int
    {
        $since = $this->import->get('own_since');
        if ($since === null) {
            if (! $this->import->user()?->can('control.start', $this->server)) {
                throw new Refused('not_ours');
            }
            $had = Closed::open($this->server);
            // Kept with the import, so not a list without end. Then nothing is swept away.
            $this->import->put(['own_had' => count($had) <= Path::NAMES ? $had : null]);
            app(SendsServerPower::class)->send($this->server, 'start');
            $this->import->put(['own_since' => time()]);

            return 1;
        }
        $now = $this->details();
        if ($now['state'] !== 'offline') {
            // "Starting" is said before there is anything to end. Ended then, it would start all the same, seconds later.
            if ($now['utilization']['uptime'] === 0 && $this->import->get('own_ran') === null && time() - $since < 300) {
                return 1;
            }
            app(SendsServerPower::class)->send($this->server, 'kill');
            $this->import->put(['own_ran' => time()]);

            return 1;
        }
        if ($this->import->get('own_ran') !== null) {
            // Wings may take this for a crash and start the server once more. So it has to be off for a while.
            if (time() - $this->import->get('own_ran') < 10) {
                return 2;
            }
            $this->sweep();
            $this->import->put(['owned' => true]);

            return $this->to('fetch');
        }
        // Loading the image of the game can take minutes. A start that fails is over in seconds, and nobody tells.
        return time() - $since > 600 ? throw new Refused('not_ours') : 1;
    }

    /**
     * A quick game has written its first files in that moment. With "keep them" or "the newer one wins" they would stand in the way of
     * the real ones. Through the panel's contract, so that they land in a trash if there is one.
     */
    private function sweep(): void
    {
        $had = $this->import->get('own_had');
        if ($had === null) {
            return;
        }
        $new = array_values(array_diff(Closed::open($this->server), $had));
        if ($new === [] || $this->import->plan['replace'] === 'always' || ! $this->import->user()?->can('file.delete', $this->server)) {
            return;
        }
        app(DeletesFiles::class)->delete($this->server, '/', $new);
        Activity::event('server:file.delete')->subject($this->server)->property('directory', '/')->property('files', $new)->log();
    }

    private function check(): int
    {
        if ($this->details()['state'] !== 'offline') {
            // Everything has arrived, but a server that runs changes its files, so they cannot be compared any more.
            $this->stopJob();
            $this->import->put(['unchecked' => true]);

            return $this->end($this->import->lacks() > 0 ? 'partial' : 'done');
        }

        return $this->parts(['compare' => true], function (array $sums): int {
            $this->import->put(['checked' => $sums]);

            return $this->end($this->import->lacks() > 0 ? 'partial' : 'done');
        });
    }

    /**
     * One job of the program after the other, one for each folder of the plan.
     *
     * @param  array<string, mixed>  $options
     * @param  callable(array<string, mixed>): int  $then  gets the sum of the results
     */
    private function parts(array $options, callable $then): int
    {
        [$program] = Rules::program($this->server);
        if ($program === null) {
            // The node may be restarting. It is asked again for a while.
            throw new Trouble('silent');
        }
        $import = $this->import;
        $parts = $import->plan['parts'];
        $number = (int) $import->get('part', 0);
        if ($number >= count($parts)) {
            $sums = $import->get('part_sums', []);
            $import->put(['part_sums' => []]);

            return $then($sums);
        }
        $job = $import->get('job');
        if ($job === null) {
            try {
                $job = $program->fetch($this->whole()->data, $options + $parts[$number]);
            } catch (Trouble $trouble) {
                if (! in_array($trouble->reason, ['busy', 'updating'], true)) {
                    throw $trouble;
                }
                $import->put(['waits' => 'program']);

                return 10;
            }
            $import->put(['job' => $job, 'job_at' => time(), 'waits' => null, 'parts' => count($parts)]);
            $import->save();

            return 1;
        }

        $state = $program->job($job);
        $this->show($state);
        if ($state['ended'] === null) {
            if ($import->step === 'fetch') {
                try {
                    $this->notTooMuch((int) $import->get('done', 0));
                } catch (Refused $problem) {
                    $this->stopJob();
                    throw $problem;
                }
            }

            return time() - (int) $import->get('job_at', 0) < 60 ? 2 : 4;
        }
        if ($state['status'] === 'interrupted' && $import->get('restarts', 0) < 5) {
            // The program was restarted. The same job again goes on where the last one stopped.
            $import->put(['job' => null, 'restarts' => $import->get('restarts', 0) + 1]);

            return 5;
        }
        if ($state['status'] !== 'done') {
            $trouble = isset($state['problem']) ? Trouble::from($state['problem']) : new Trouble($state['status']);

            if ($trouble->reason === 'not_ours' && $import->step === 'fetch' && ! $import->get('owned')) {
                return $this->to('own');
            }

            return $state['status'] === 'stopped' ? $this->end('stopped') : $this->endNode($trouble->reason, $trouble->detail);
        }
        if ($import->step === 'fetch') {
            // A short job can end before it was looked at once. What arrived stays, and the person is told.
            $this->notTooMuch((int) $import->get('done', 0));
        }
        $sums = $import->get('part_sums', []);
        foreach ((array) $state['result'] as $key => $value) {
            $sums[$key] = is_array($value) ? array_slice([...($sums[$key] ?? []), ...$value], 0, 100) : (is_int($value) ? ($sums[$key] ?? 0) + $value : $value);
        }
        $import->put(['part' => $number + 1, 'job' => null, 'part_sums' => $sums, 'before' => $import->get('done', 0), 'files_before' => $import->get('files', 0)]);

        return 0;
    }

    /** @param array<string, mixed> $state */
    private function show(array $state): void
    {
        $import = $this->import;
        $done = (int) $import->get('before', 0) + (int) $state['done'];
        $values = ['done' => $done, 'files' => (int) $import->get('files_before', 0) + (int) $state['files'], 'now' => mb_substr(mb_scrub((string) $state['now']), 0, 300), 'waits' => $state['status'] === 'waiting' ? 'node' : null];
        if ($state['step'] === 'files' || $state['step'] === 'download') {
            // How fast it is, evened out a little so that the number can be read.
            $now = microtime(true);
            $since = $now - (float) $import->get('seen_at', $now);
            $new = $since > 0.5 && $done >= $import->get('done', 0) ? ($done - $import->get('done', 0)) / $since : null;
            $old = $import->get('rate');
            $values += ['seen_at' => $now, 'rate' => $new === null ? $old : ($old === null ? $new : 0.6 * $old + 0.4 * $new)];
        }
        if (! $import->source()->hasFolders() && isset($state['total'])) {
            $values['total'] = (int) $state['total'];
        }
        $import->put($values);
    }

    /** The source with its password: from the import, or from the place the person keeps. */
    private function whole(): Source
    {
        $source = $this->import->source();
        if (! $source->isWhole() && $this->import->place_id !== null) {
            $place = Place::query()->whereKey($this->import->place_id)->where('user_id', $this->import->user_id)->first();
            $source = new Source($source->data + ($place->source ?? []));
        }
        if (! $source->isWhole()) {
            throw new Refused('secret_gone');
        }

        return $source;
    }

    /** Without the program: Wings loads the archive like any file from an address. */
    private function byWings(): int
    {
        $import = $this->import;
        $this->import->put(['by_wings' => true]);
        $connection = DaemonConnection::forNode($this->server->node);
        $folder = '/'.$import->plan['parts'][0]['to'];
        $pull = $import->get('job');
        if ($pull === null) {
            $file = Outside::file($this->whole()->data['address']);
            $left = $this->server->disk * 1024 * 1024 - $this->details()['utilization']['disk_bytes'];
            if ($this->server->disk > 0 && $file['size'] > $left) {
                throw new Refused('no_room', ['needs' => self::size($file['size']), 'left' => self::size(max(0, $left))]);
            }
            $this->notTooMuch($file['size']);
            // A folder too full to be read is refused before anything is loaded. One that is not there yet is made by Wings.
            try {
                Listing::of($this->server, $folder);
            } catch (DaemonConnectionException $problem) {
                $problem->getStatusCode() === 504 && throw $problem;
            }
            // A name of its own: nothing of the server is written over, and it is deleted at the end.
            $name = Str::lower(Str::random(6)).'-'.$file['name'];
            $id = Daemon::server($this->server)->files()->pull($file['url'], $folder, ['filename' => $name])->json('identifier');
            $import->put(['job' => (string) $id, 'job_at' => time(), 'archive' => $name, 'total' => $file['size'], 'seen_at' => microtime(true)]);
            $import->save();

            return 2;
        }
        $running = $connection->request('GET', "/api/servers/{$this->server->uuid}/files/pull")->json('downloads');
        $one = array_find(is_array($running) ? $running : [], fn (mixed $one): bool => is_array($one) && ($one['Identifier'] ?? '') === $pull);
        // While it is loading, every ten seconds is enough.
        $there = null;
        if ($one === null || time() - (int) $import->get('sized_at', 0) >= 10) {
            $there = array_find(Listing::of($this->server, $folder), fn (array $file): bool => $file['name'] === $import->get('archive'));
            $import->put(['sized_at' => time()]);
        }
        if ($one !== null) {
            if ((int) ($there['size'] ?? 0) > $import->get('total')) {
                // Wings asked the host itself and was told another size than the panel.
                $this->stopJob();

                return $this->end('failed', 'broke_off');
            }
            $this->show(['done' => (int) (min(1, (float) ($one['Progress'] ?? 0)) * $import->get('total', 0)), 'files' => 0, 'now' => '', 'status' => 'running', 'step' => 'download']);

            return 2;
        }
        // Wings only stops naming it. A whole file has the size the host named.
        if ($there === null || (int) $there['size'] !== $import->get('total')) {
            $this->dropArchive();

            return $this->end('failed', 'broke_off');
        }
        $import->put(['job' => null, 'done' => 0]);
        $import->step = 'unpack';

        return 20;
    }

    /** Called from the schedule, where nobody waits for the end. */
    public function unpack(Import $import): void
    {
        $this->import = $import;
        $server = $import->server();
        if ($server === null) {
            $this->end('failed', 'gone');

            return;
        }
        $this->server = $server;
        try {
            if ($import->user() === null || ! Rules::may($import->user(), $server)) {
                throw new Refused('not_allowed');
            }
            if ($import->get('unpack_tries', 0) > self::BREAKS) {
                throw new Refused('broke_down');
            }
            $this->mustBeOff();
            Daemon::server($server)->files()->decompressFile('/'.$import->plan['parts'][0]['to'], $import->get('archive'));
            $this->dropArchive();
            $this->end('done');
        } catch (Refused $problem) {
            $this->dropArchive();
            $this->end('failed', $problem->word, $problem->values);
        } catch (Throwable $problem) {
            report($problem);
            $this->dropArchive();
            $this->end('failed', 'not_unpacked');
        }
    }

    private function dropArchive(): void
    {
        $name = $this->import->get('archive');
        if ($name === null) {
            return;
        }
        try {
            Daemon::server($this->server)->files()->deleteFiles('/'.$this->import->plan['parts'][0]['to'], [$name]);
            $this->import->put(['archive' => null]);
        } catch (Throwable $problem) {
            report($problem);
        }
    }

    private function stopJob(): void
    {
        $job = $this->import->get('job');
        if ($job === null) {
            return;
        }
        try {
            if ($this->import->get('by_wings')) {
                DaemonConnection::forNode($this->server->node)->request('DELETE', "/api/servers/{$this->server->uuid}/files/pull/$job");
                $this->dropArchive();
            } else {
                Program::of($this->server)->stop($job);
            }
        } catch (Trouble $trouble) {
            // Ended by itself meanwhile is fine. Without an answer it may still be writing files.
            if (in_array($trouble->reason, ['silent', 'busy', 'updating'], true)) {
                throw $trouble;
            }
        } catch (DaemonConnectionException $problem) {
            if ($problem->getStatusCode() >= 500) {
                throw $problem;
            }
        } catch (ConnectionException $problem) {
            throw $problem;
        } catch (Throwable $problem) {
            // Node was removed meanwhile, for example: there is nobody left to ask.
            report($problem);
        }
        $this->import->put(['job' => null]);
    }

    /** @return array{state: string, utilization: array<string, int>} */
    private function details(): array
    {
        $details = Daemon::server($this->server)->details();

        return ['state' => (string) ($details['state'] ?? 'offline'), 'utilization' => ['disk_bytes' => (int) ($details['utilization']['disk_bytes'] ?? 0), 'uptime' => (int) ($details['utilization']['uptime'] ?? 0)]];
    }

    /** The node does not answer: a restart takes a moment, so it is asked for ten minutes before this ends. */
    private function silent(?Throwable $problem = null): int
    {
        $since = $this->import->get('silent_since') ?? time();
        if ($problem instanceof DaemonConnectionException && $problem->getStatusCode() >= 400 && $problem->getStatusCode() < 500) {
            report($problem);

            return $this->end('failed', 'wings_refused');
        }
        if (time() - $since > 600) {
            return $this->end('failed', 'node_silent');
        }
        $this->import->put(['silent_since' => $since, 'waits' => 'silent']);

        return 15;
    }

    private function endNode(string $code, string $detail = ''): int
    {
        $this->finish('failed', ['node' => true, 'code' => $code, 'detail' => mb_substr($detail, 0, 200)]);

        return 0;
    }

    /** @param array<string, string|int> $values */
    private function end(string $status, ?string $word = null, array $values = []): int
    {
        $this->finish($status, $word === null ? null : ['code' => $word, 'values' => $values]);

        return 0;
    }

    /** @param array<string, mixed>|null $problem */
    private function finish(string $status, ?array $problem): void
    {
        $import = $this->import;
        $import->put(['job' => null, 'part_sums' => [], 'rate' => null, 'waits' => null]);
        $import->fill(['status' => $status, 'problem' => $problem, 'ended_at' => now(), 'stop' => false]);
        // A password is needed again only to go on, to bring what is missing, or to bring what was compared. After that time, or when all is done, it is forgotten.
        $hours = $status === 'done' && ! $import->trial ? 0 : (int) Rules::get('keep_hours');
        $hours === 0 ? self::forget($import) : $import->forget_at = now()->addHours($hours);
        if (isset($this->server) && ! $import->trial) {
            in_array($status, ['done', 'partial'], true) && $this->told();
            $log = Activity::event('server:importer.'.$status)->subject($this->server)->property(['from' => $import->label, 'files' => (int) ($import->get('sums', [])['files'] ?? 0)]);
            ($user = $import->user()) !== null && $log->actor($user);
            $log->log();
            Letter::about($import, $this->server);
        }
    }

    /** The settings that came along often name the address the server had. Other files name it, too; see AfterController. */
    private function told(): void
    {
        try {
            $folder = (string) ($this->import->plan['to'] ?? '');
            if (in_array('server.properties', array_column(Listing::of($this->server, '/'.$folder), 'name'), true)) {
                $this->import->put(['told' => Leftovers::told(app(ReadsFileContents::class)->read($this->server, '/'.Path::join($folder, 'server.properties'), 65536))]);
            }
        } catch (Throwable) {
            // Only a hint.
        }
    }

    public static function forget(Import $import): void
    {
        $import->source = $import->source()->bare()->data;
        $import->forget_at = null;
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? round($bytes / 1024 ** 3, 1).' GiB' : ceil($bytes / 1024 ** 2).' MiB';
    }
}
