<?php

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class LocalScopePost extends Model
{
    public function scopeArchived(Builder $query): void
    {
        $query->withoutGlobalScope('active')->whereNotNull('archived_at');
    }

    #[Scope]
    protected function everything(Builder $query): void
    {
        $query->withTrashed();
    }

    public function scopePublished(Builder $query): void
    {
        $query->whereNotNull('published_at');
    }

    public function loadArchive(Builder $query): void
    {
        $query->withTrashed();
    }

    public function scopeWithArchivedComments(Builder $query): void
    {
        $query->whereHas('comments', fn ($comments) => $comments->withTrashed());
    }
}

class LocalScopeNotAModel
{
    public function scopeArchived(Builder $query): void
    {
        $query->withTrashed();
    }
}
