<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

function nestedScopeSafe(
    Builder $query,
    Builder $other,
    QueryBuilder $base,
    Collection $items,
): void {
    $query->withoutGlobalScope('active')->where(function ($inner) {
        $inner->where('draft', true)->orWhere('featured', true);
    });

    $query->where(function ($inner) {
        $inner->whereHas('comments', function ($comments) {
            $comments->withTrashed();
        });
    });

    $query->where(function ($inner) {
        $inner->whereHas('comments', fn ($inner) => $inner->withTrashed());
    });

    $query->where(function ($inner) use ($other) {
        $other->withoutGlobalScope('active');
        $inner->getModel()->newQuery()->withTrashed();
    });

    $query->where(fn ($inner) => $inner->where('a', 1), 'and');

    $query->when(true, function ($inner) {
        $inner->withTrashed();
    });

    $base->where(function ($inner) {
        $inner->withTrashed();
    });

    $items->where(function ($item) {
        $item->withTrashed();
    });
}
