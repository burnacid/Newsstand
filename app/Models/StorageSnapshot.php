<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The database's size on one day (Administration → Health).
 *
 * @property int $id
 * @property Carbon $date
 * @property int|null $database_bytes
 * @property int $entries
 * @property int $entry_states
 */
#[Fillable(['date', 'database_bytes', 'entries', 'entry_states'])]
class StorageSnapshot extends Model
{
    use MassPrunable;

    protected function casts(): array
    {
        return ['date' => 'date', 'database_bytes' => 'integer', 'entries' => 'integer', 'entry_states' => 'integer'];
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('date', '<', now()->subDays(400)->toDateString());
    }
}
