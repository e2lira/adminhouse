<?php
declare(strict_types=1);

namespace App\Policy;

use App\Authorization\AccessControl;
use Authorization\IdentityInterface;
use Cake\ORM\Query\SelectQuery;

/**
 * Who may list occupancies, and in which developments: whoever holds `units.view` and `people.view` in one (a resident
 * holds neither), narrowed to the developments where both are held. Adding is offered to whoever holds
 * `occupancies.manage` somewhere; the entity policy then decides for the development the row belongs to.
 */
class OccupanciesTablePolicy
{
    private OccupanciesAccess $occupancies;

    /**
     * @param \App\Authorization\AccessControl $access Scope resolver.
     */
    public function __construct(AccessControl $access = new AccessControl())
    {
        $this->occupancies = new OccupanciesAccess($access);
    }

    /**
     * @param \Authorization\IdentityInterface $user Identity.
     * @param mixed $resource Table or query being listed.
     * @return bool
     */
    public function canIndex(IdentityInterface $user, mixed $resource): bool
    {
        return !$this->occupancies->viewScope($user)->isEmpty();
    }

    /**
     * Only a gate for the interface: the table cannot know the development. It is NOT an authorization to save. A
     * controller MUST authorize the entity itself before saving, with its development set from the route, and save
     * under the `occupancies.manage` scope, never the view scope.
     *
     * @param \Authorization\IdentityInterface $user Identity.
     * @param mixed $resource Table the row would be added to.
     * @return bool
     */
    public function canAdd(IdentityInterface $user, mixed $resource): bool
    {
        return !$this->occupancies->manageScope($user)->isEmpty();
    }

    /**
     * Hands the user's read scope (both views) to the query as the `developmentScope` option.
     *
     * @param \Authorization\IdentityInterface $user Identity.
     * @param \Cake\ORM\Query\SelectQuery<mixed> $query Query to narrow.
     * @return \Cake\ORM\Query\SelectQuery<mixed>
     */
    public function scopeIndex(IdentityInterface $user, SelectQuery $query): SelectQuery
    {
        return $query->applyOptions(['developmentScope' => $this->occupancies->viewScope($user)]);
    }
}
