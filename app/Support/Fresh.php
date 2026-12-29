<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A change to one thing, decided on what is saved now and not on what the page showed when it was opened: somebody else may have decided, closed or
 * removed it since. The thing's row is held until the change is saved, so the next person waits and then sees it. (SQLite holds the whole database for
 * a moment instead: its transactions take the one write lock when they start.)
 */
final class Fresh
{
    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function of(Model $thing, Closure $change): mixed
    {
        return DB::transaction(function () use ($thing, $change) {
            $now = $thing->newQueryWithoutScopes()->whereKey($thing->getKey())->lockForUpdate()->firstOrFail();
            $thing->setRawAttributes($now->getAttributes(), true);

            return $change();
        });
    }
}
