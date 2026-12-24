<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User;

function nestedScopeRemovals(Builder $query, HasMany $relation, bool $flag): void
{
    User::where(function ($inner) {
        $inner->withoutGlobalScope('active');
    });

    $query->orWhere(fn ($inner) => $inner->where('draft', true)->withTrashed());

    $query->whereNot(function ($inner) {
        $inner->withoutGlobalScopes();
    });

    $query->orWhereNot(function ($inner) use ($flag) {
        if ($flag) {
            $inner->onlyTrashed();
        }
    });

    $relation->where(function ($inner) use ($flag) {
        $inner->when($flag, fn ($when) => $when->withoutGlobalScopesExcept([]));
    });

    $query->firstWhere(function ($inner) {
        $inner->withoutTrashed();
    });

    $query->where(function ($outer) {
        $outer->where(function ($inner) {
            $inner->withTrashed();
        });
    });
}
