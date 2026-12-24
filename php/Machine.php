<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\User;

/** The key of another machine, as one person confirmed it. What one confirms does not count for others. */
final class Machine extends Model
{
    protected $table = 'impo_machines';

    protected $guarded = [];

    public static function known(User $user, Source $source): ?string
    {
        return self::query()->where(self::place($user, $source))->value('key');
    }

    public static function remember(User $user, Source $source, string $key): void
    {
        self::query()->updateOrCreate(self::place($user, $source), ['key' => mb_substr($key, 0, 191)]);
    }

    /** @return array<string, string|int> */
    private static function place(User $user, Source $source): array
    {
        return ['user_id' => $user->id, 'machine' => mb_substr($source->kind().' '.strtolower($source->data['host']).' '.$source->data['port'], 0, 191)];
    }
}
