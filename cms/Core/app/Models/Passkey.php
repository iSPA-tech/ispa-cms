<?php

declare(strict_types=1);

namespace Cms\Core\Models;

use Illuminate\Database\Eloquent\Builder;
use Laravel\Passkeys\Passkey as BasePasskey;

/**
 * Passkey of an account in `users`, the default owner of the shared `passkeys` table.
 *
 * `user_id` alone does not name an owner: `owner_type` says which account table it points at. Every query of this model
 * sees only its own owner type and every new row gets it, so an account can never read, use or delete the passkey of
 * another kind of account with the same id. Another kind of account adds a subclass with its own OWNER_TYPE and `user()`.
 */
class Passkey extends BasePasskey
{
    /** Value of `owner_type` this model reads and writes. */
    public const OWNER_TYPE = 'user';

    protected $table = 'passkeys';

    /** Limit every query to this owner type and stamp it on every write. */
    protected static function booted(): void
    {
        static::addGlobalScope('owner_type', static fn (Builder $query) => $query->where($query->qualifyColumn('owner_type'), static::OWNER_TYPE));
        static::saving(static function (self $passkey): void {
            $passkey->setAttribute('owner_type', static::OWNER_TYPE);
        });
    }
}
