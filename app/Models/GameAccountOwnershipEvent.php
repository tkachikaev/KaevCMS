<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_game_account_id
 * @property int $revision
 * @property string $action
 * @property int|null $previous_user_id
 * @property string|null $previous_user_name
 * @property int|null $new_user_id
 * @property string|null $new_user_name
 * @property string $actor_type
 * @property int|null $actor_id
 * @property string|null $actor_name
 * @property string|null $reason
 * @property Carbon $created_at
 */
final class GameAccountOwnershipEvent extends Model
{
    public const ACTION_BASELINE = 'baseline';

    public const ACTION_CREATED = 'created';

    public const ACTION_LINKED = 'linked';

    public const ACTION_UNLINKED = 'unlinked';

    public const ACTION_TRANSFERRED = 'transferred';

    public $timestamps = false;

    protected $fillable = [
        'user_game_account_id',
        'revision',
        'action',
        'previous_user_id',
        'previous_user_name',
        'new_user_id',
        'new_user_name',
        'actor_type',
        'actor_id',
        'actor_name',
        'reason',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'user_game_account_id' => 'integer',
            'revision' => 'integer',
            'previous_user_id' => 'integer',
            'new_user_id' => 'integer',
            'actor_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
