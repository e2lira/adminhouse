<?php
declare(strict_types=1);

namespace App\Policy;

use App\Authorization\AccessControl;
use App\Model\Entity\Unit;
use Authorization\IdentityInterface;

/**
 * Entity-level rules for one unit: see it with `units.view`, create or change it with `units.manage` in a
 * development that is not archived. Deleting is refused to everyone: units are deactivated (`is_active`), never deleted by
 * the application.
 */
class UnitPolicy
{
    private UnitsAccess $units;
    private OccupanciesAccess $occupancies;

    /**
     * @param \App\Authorization\AccessControl $access Scope resolver.
     */
    public function __construct(AccessControl $access = new AccessControl())
    {
        $this->units = new UnitsAccess($access);
        $this->occupancies = new OccupanciesAccess($access);
    }

    /**
     * @param \Authorization\IdentityInterface $user Identity.
     * @param \App\Model\Entity\Unit $unit Unit.
     * @return bool
     */
    public function canView(IdentityInterface $user, Unit $unit): bool
    {
        return $this->units->canView($user, $this->units->developmentOf($unit));
    }

    /**
     * @param \Authorization\IdentityInterface $user Identity.
     * @param \App\Model\Entity\Unit $unit Unit, already carrying its development.
     * @return bool
     */
    public function canAdd(IdentityInterface $user, Unit $unit): bool
    {
        return $this->units->canWrite($user, $this->units->developmentOf($unit));
    }

    /**
     * @param \Authorization\IdentityInterface $user Identity.
     * @param \App\Model\Entity\Unit $unit Unit.
     * @return bool
     */
    public function canEdit(IdentityInterface $user, Unit $unit): bool
    {
        return $this->units->canWrite($user, $this->units->developmentOf($unit));
    }

    /**
     * May the user change the payer of this unit? That is a write of occupancies (`occupancies.manage`, which implies
     * both reads), refused in an archived development for everyone, the super-administrator included: the database
     * function does not narrow the super-administrator, so this is the check that does.
     *
     * @param \Authorization\IdentityInterface $user Identity.
     * @param \App\Model\Entity\Unit $unit Unit read from the database.
     * @return bool
     */
    public function canChangePayer(IdentityInterface $user, Unit $unit): bool
    {
        return $this->occupancies->canWrite($user, $this->units->developmentOf($unit));
    }

    /**
     * Nobody deletes through the application, the super-administrator included (the database allows only them, for
     * maintenance). Explicit, so that asking for `delete` is a clean refusal and not a missing-method error.
     *
     * @param \Authorization\IdentityInterface $user Identity.
     * @param \App\Model\Entity\Unit $unit Unit.
     * @return bool
     */
    public function canDelete(IdentityInterface $user, Unit $unit): bool
    {
        return false;
    }
}
