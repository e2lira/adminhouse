<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * A person living in a unit as its owner or tenant for the half-open period `[starts_on, ends_on)`; an open-ended
 * period has no `ends_on`. Entity-level policies (App\Policy\OccupancyPolicy) hang from this class.
 *
 * @property int $id
 * @property int $development_id
 * @property int $unit_id
 * @property int $person_id
 * @property string $role `owner` or `tenant`.
 * @property bool $is_primary Co-owners and roommates are not primary.
 * @property \Cake\I18n\Date $starts_on
 * @property \Cake\I18n\Date|null $ends_on
 * @property \Cake\I18n\DateTime $created
 * @property \Cake\I18n\DateTime $modified
 */
class Occupancy extends Entity
{
    /**
     * Only what a form of a new occupancy sends is assignable. The key, the development (set from the save scope) and
     * the unit (set from the route) are not; ending an occupancy sets `ends_on` directly and never through the request.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => false,
        'person_id' => true,
        'role' => true,
        'is_primary' => true,
        'starts_on' => true,
        'ends_on' => true,
    ];
}
