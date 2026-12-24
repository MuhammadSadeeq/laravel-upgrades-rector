<?php

function nestedScopeRemovalOnUnresolvedReceiver($query): void
{
    $query->where(function ($inner) {
        $inner->withTrashed();
    });
}
