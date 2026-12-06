<?php

namespace Pterodactyl\Roles;

use Pterodactyl\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A staff role. Users get one through users.staff_role_id; root admins stay above every role.
 *
 * @property int $id
 * @property string $name
 * @property int $rank
 * @property string[] $permissions
 */
class Role extends Model
{
    protected $table = 'staff_roles';

    protected $fillable = ['name', 'rank', 'permissions'];

    protected $casts = ['rank' => 'integer', 'permissions' => 'array'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'staff_role_id');
    }
}
