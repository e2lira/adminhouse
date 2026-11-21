<?php
declare(strict_types=1);

namespace App\Policy;

use App\Authorization\AccessControl;
use App\Model\Entity\Occupancy;
use Authorization\IdentityInterface;

/**
 * Entity-level rules for one occupancy: see it with `units.view` and `people.view`, create or end it with
 * `occupancies.manage` in a development that is not archived. Ending is the only change an existing occupancy has.
 * Nobody deletes through the application: a wrongly captured row is deleted by the super-administrator in SQL.
 */
class OccupancyPolicy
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
     * @param \App\Model\Entity\Occupancy $occupancy Occupancy.
     * @return bool
     */
    public function canView(IdentityInterface $user, Occupancy $occupancy): bool
    {
        return $this->occupancies->canView($user, $this->occupancies->developmentOf($occupancy));
    }

    /**
     * @param \Authorization\IdentityInterface $user Identity.
     * @param \App\Model\Entity\Occupancy $occupancy Occupancy, already carrying its development.
     * @return bool
     */
    public function canAdd(IdentityInterface $user, Occupancy $occupancy): bool
    {
        return $this->occupancies->canWrite($user, $this->occupancies->developmentOf($occupancy));
    }

    /**
     * @param \Authorization\IdentityInterface $user Identity.
     * @param \App\Model\Entity\Occupancy $occupancy Occupancy read from the database.
     * @return bool
     */
    public function canEnd(IdentityInterface $user, Occupancy $occupancy): bool
    {
        return $this->occupancies->canWrite($user, $this->occupancies->developmentOf($occupancy));
    }

    /**
     * Explicit, so that asking for `delete` is a clean refusal and not a missing-method error.
     *
     * @param \Authorization\IdentityInterface $user Identity.
     * @param \App\Model\Entity\Occupancy $occupancy Occupancy.
     * @return bool
     */
    public function canDelete(IdentityInterface $user, Occupancy $occupancy): bool
    {
        return false;
    }
}
