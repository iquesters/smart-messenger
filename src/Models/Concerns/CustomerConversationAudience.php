<?php

namespace Iquesters\SmartMessenger\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Customer messaging models may read only the legacy and customer audiences.
 * Requires the canonical, externally applied database revision 0007.
 */
trait CustomerConversationAudience
{
    protected static function bootCustomerConversationAudience(): void
    {
        static::addGlobalScope('customer_conversation_audience', function (Builder $builder): void {
            $builder->whereIn(
                $builder->getModel()->qualifyColumn('conversation_type'),
                ['LEGACY', 'CUSTOMER']
            );
        });
    }

    /**
     * Laravel's default queue model restoration bypasses global scopes.
     * Reapply this boundary when loading serialized customer jobs by ID.
     */
    public function newQueryForRestoration($ids)
    {
        return $this->newQueryWithoutScopes()
            ->whereIn($this->qualifyColumn('conversation_type'), ['LEGACY', 'CUSTOMER'])
            ->whereKey($ids);
    }
}
