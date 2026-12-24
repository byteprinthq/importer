<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Database\Eloquent\Model;

/**
 * A place a person wanted to keep, with its password, encrypted. Only for that person, on every server the person may import to.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property array<string, mixed> $source
 */
final class Place extends Model
{
    public const int MOST = 30;

    protected $table = 'impo_places';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['source' => 'encrypted:array'];
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'source' => (new Source($this->source))->shown()];
    }
}
