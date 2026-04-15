<?php

namespace STS\Sprocket\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Workflow extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'event_conditions' => 'array',
            'config' => 'array',
            'is_active' => 'boolean',
            'next_poll_at' => 'datetime',
        ];
    }

    public function steps(): HasMany
    {
        return $this->hasMany(WorkflowStep::class)->orderBy('order');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class);
    }

    // region Scopes

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForEvent(Builder $query, string $event): Builder
    {
        return $query->where('event', $event)->active();
    }

    public function scopeForTenant(Builder $query, int|Model|null $tenant = null): Builder
    {
        $tenantId = $tenant instanceof Model ? $tenant->getKey() : $tenant;

        return $query->where('tenant_id', $tenantId);
    }

    public function scopeDueForPolling(Builder $query): Builder
    {
        return $query->active()
            ->whereNotNull('poll_handler')
            ->where(function (Builder $q) {
                $q->whereNull('next_poll_at')
                    ->orWhere('next_poll_at', '<=', now());
            });
    }

    // endregion
}
