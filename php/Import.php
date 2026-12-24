<?php

declare(strict_types=1);

namespace Importer;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Node\Trouble;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * One import, from the first question to the last check. Its steps are in Steps.
 *
 * @property int $id
 * @property string $uuid
 * @property int $server_id
 * @property int|null $user_id
 * @property string $user_name
 * @property int|null $place_id
 * @property string $kind
 * @property string $label
 * @property string $status running, done, partial (something is missing), failed, stopped
 * @property string $step
 * @property bool $trial only compare, change nothing
 * @property array<string, mixed> $source
 * @property array<string, mixed>|null $old
 * @property array<string, mixed> $plan
 * @property array<string, mixed> $state
 * @property array<string, mixed>|null $problem
 * @property bool $stop
 * @property int $turn
 * @property CarbonImmutable|null $busy_at
 * @property CarbonImmutable|null $wake_at
 * @property CarbonImmutable|null $forget_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $ended_at
 */
final class Import extends Model
{
    protected $table = 'impo_imports';

    /**
     * The choices of a plan and what each means when it is not there. A stored plan is of the version that began the import, and an
     * import can run while the extension is updated: a key added later is listed here, or reading it breaks that import.
     */
    private const array PLAN = ['replace' => 'always', 'empty' => false, 'copy' => false, 'stop' => false, 'trial' => false, 'to' => '', 'unwrap' => false, 'apart' => []];

    protected $guarded = [];

    protected $attributes = ['status' => 'running', 'step' => 'slot', 'state' => '[]', 'stop' => false, 'turn' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['source' => 'encrypted:array', 'old' => 'encrypted:array', 'state' => 'array', 'problem' => 'array', 'trial' => 'boolean', 'stop' => 'boolean',
            'busy_at' => 'immutable_datetime', 'wake_at' => 'immutable_datetime', 'forget_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return Attribute<array<string, mixed>, array<string, mixed>> */
    protected function plan(): Attribute
    {
        return Attribute::make(get: fn (?string $stored): array => (json_decode($stored ?? '[]', true) ?: []) + self::PLAN, set: fn (array $plan): string => (string) json_encode($plan));
    }

    public function server(): ?Server
    {
        return Server::query()->find($this->server_id);
    }

    public function user(): ?User
    {
        return User::query()->find($this->user_id);
    }

    /** @param array<string, mixed> $values */
    public function put(array $values): void
    {
        $this->state = [...$this->state, ...$values];
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->state[$key] ?? $default;
    }

    public function source(): Source
    {
        return new Source($this->source);
    }

    /** Passwords of one person are not used by another. */
    public function hasSecretFor(User $user): bool
    {
        return $this->user_id === $user->id && ($this->source()->isWhole() || ($this->place_id !== null && Place::query()->whereKey($this->place_id)->where('user_id', $user->id)->exists()));
    }

    /**
     * How many files should be here and are not, or not whole. Files that were to be kept may differ; so may those that are newer here.
     * An archive or git is not compared, then only what the program could not bring counts.
     */
    public function lacks(): int
    {
        $failed = (int) ($this->get('sums', [])['failed'] ?? 0);
        $seen = $this->get('checked');
        if ($seen === null) {
            return $failed;
        }
        $other = match ($this->plan['replace'] ?? 'always') {
            'never' => 0,
            'newer' => ($seen['different'] ?? 0) - ($seen['newer_here'] ?? 0),
            // "kind": a folder or a link is where the file should be.
            default => ($seen['other_size'] ?? 0) + count(array_filter($seen['differ'] ?? [], fn (array $one): bool => $one[1] === 'kind')),
        };

        return max($failed, ($seen['missing'] ?? 0) + max(0, $other));
    }

    /** @return array<string, mixed> */
    public function shown(User $user): array
    {
        $state = array_intersect_key($this->state, array_flip(['part', 'parts', 'files', 'done', 'total', 'total_files', 'now', 'rate', 'looked', 'sums', 'checked', 'copied', 'emptied', 'kept_back', 'by_wings', 'waits', 'stayed', 'unchecked', 'settled'])) + ['lacks' => $this->lacks()];

        return [
            'id' => $this->uuid,
            'kind' => $this->kind,
            'label' => $this->label,
            'status' => $this->status,
            'step' => $this->step,
            'stopping' => $this->stop && $this->status === 'running',
            'trial' => $this->trial,
            'plan' => $this->plan,
            'state' => $state,
            'problem' => $this->problem === null ? null : ['code' => $this->problem['code'], 'text' => $this->said()],
            'by' => $this->user_name,
            'mine' => $this->user_id === $user->id,
            'ready' => $this->hasSecretFor($user),
            'source' => $this->source()->shown(),
            'from_panel' => $this->old !== null && $user->can('startup.read', $this->server()),
            'at' => $this->created_at->toIso8601String(),
            'ended' => $this->ended_at?->toIso8601String(),
        ];
    }

    private function said(): string
    {
        $problem = $this->problem ?? [];

        return ($problem['node'] ?? false) ? $this->source()->said($problem['code'], (string) ($this->plan['parts'][0]['folder'] ?? ''))?->getMessage() ?? Trouble::from(['code' => $problem['code'], 'text' => $problem['detail'] ?? ''])->getMessage() : Rules::say($problem['code'], $problem['values'] ?? []);
    }
}
