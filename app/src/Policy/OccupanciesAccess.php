<?php
declare(strict_types=1);

namespace App\Policy;

use App\Authorization\DevelopmentScope;
use App\Model\Entity\Development;
use Authorization\IdentityInterface;

/**
 * The rules shared by the occupancy policies. Reading needs BOTH `units.view` (the screens sit under units) and
 * `people.view` (the database reads occupancies on it only, since an occupancy says who lives where: design A5), so the
 * read scope is the developments where the user holds both. Writing follows `occupancies.manage` and the archive state
 * of the development (`DevelopmentPolicy::canManageOccupancies`, W-E), and implies the read: whoever could create a
 * row that they cannot read back is refused.
 */
class OccupanciesAccess extends DomainAccess
{
    /**
     * The permissions that must both be held, in a development, to read its occupancies.
     *
     * @var list<string>
     */
    public const READ_CODES = [PeopleAccess::VIEW, UnitsAccess::VIEW];

    /**
     * @inheritDoc
     */
    protected function viewCode(): string
    {
        return PeopleAccess::VIEW;
    }

    /**
     * @inheritDoc
     */
    protected function manageCode(): string
    {
        return DevelopmentPolicy::OCCUPANCIES_MANAGE;
    }

    /**
     * @inheritDoc
     */
    protected function mayWriteIn(IdentityInterface $user, Development $development): bool
    {
        return $this->developments->canManageOccupancies($user, $development);
    }

    /**
     * @inheritDoc
     */
    public function viewScope(IdentityInterface $user): DevelopmentScope
    {
        $scopes = array_map(
            fn(string $code): DevelopmentScope => $this->access->allowedFor((int)$user->getIdentifier(), $code),
            self::READ_CODES,
        );

        return array_reduce(
            array_slice($scopes, 1),
            fn(DevelopmentScope $both, DevelopmentScope $next): DevelopmentScope => $both->intersect($next),
            $scopes[0],
        );
    }

    /**
     * @inheritDoc
     */
    public function canWrite(IdentityInterface $user, mixed $developmentId): bool
    {
        return $this->canView($user, $developmentId) && parent::canWrite($user, $developmentId);
    }
}
