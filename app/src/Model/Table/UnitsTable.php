<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Authorization\DevelopmentScope;
use App\Model\Entity\Unit;
use App\Model\Exception\DevelopmentScopeViolation;
use ArrayObject;
use Cake\Database\Expression\IdentifierExpression;
use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\I18n\Date;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Rule\ExistsIn;
use Cake\ORM\Rule\IsUnique;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use LogicException;
use PDOException;
use Throwable;

/**
 * Units of a development (apartments, houses, lots), under layer 1: reads and writes need the development scope, and
 * bulk statements are refused. The validation mirrors the database checks so a bad value is a field error, not a 500.
 *
 * Both rules run under the save scope (design AD4b, W-B): the number is unique within its section (units with no
 * section share one namespace per development, like `UNIQUE NULLS NOT DISTINCT`), and the section must belong to the
 * unit's own development (composite key `(development_id, section_id)`).
 */
class UnitsTable extends Table
{
    use ScopedBulkOperationsTrait;
    use RefusesArchivedDevelopmentTrait;
    use RefusesControlCharactersTrait;
    use ScopedOperationTrait;

    /**
     * Longest number: the database check (`char_length(number) <= 50`) and the validation below must agree.
     */
    public const NUMBER_MAX = 50;

    /**
     * The unit types, as in the database check.
     *
     * @var list<string>
     */
    public const TYPES = ['apartment', 'house', 'lot'];

    /**
     * The payer roles, as in the database check.
     *
     * @var list<string>
     */
    public const PAYERS = ['owner', 'tenant'];

    /**
     * Smallest and largest values the columns hold once rounded: `numeric(12, 2)` for the lot area (a value below
     * 0.005 rounds to 0, which the `> 0` check refuses) and `numeric(7, 4)` for the indiviso, capped at 100.
     */
    private const AREA_MIN = 0.005;
    private const AREA_MAX = 9999999999.99;
    private const INDIVISO_MIN = 0.00005;
    private const INDIVISO_MAX = 100;

    /**
     * @param array<string, mixed> $config Table configuration.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('units');
        $this->setDisplayField('number');
        $this->setPrimaryKey('id');

        $this->addBehavior('Timestamp');
        $this->addBehavior('DevelopmentScoped');
        // Composite key: a unit can only point at a section of its own development, so the scope propagates (AD2).
        $this->belongsTo('Sections', [
            'foreignKey' => ['development_id', 'section_id'],
            'bindingKey' => ['development_id', 'id'],
            'joinType' => 'LEFT',
            'propertyName' => 'section',
        ]);
    }

    /**
     * Trims the number and the measurements; an empty or blank measurement or section becomes NULL ("no value" has
     * one representation).
     *
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event Event.
     * @param \ArrayObject<string, mixed> $data Request data.
     * @param \ArrayObject<string, mixed> $options Marshaller options.
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        if (isset($data['number']) && is_string($data['number'])) {
            $data['number'] = trim($data['number']);
        }
        foreach (['lot_area_m2', 'indiviso_pct', 'section_id'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $trimmed = trim($data[$field]);
                $data[$field] = $trimmed === '' ? null : $trimmed;
            }
        }
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence('number', 'create')
            ->scalar('number')
            ->maxLength('number', self::NUMBER_MAX)
            ->notEmptyString('number')
            ->notBlank('number');
        $this->refuseControlCharacters($validator, ['number']);

        $validator
            ->requirePresence('type', 'create')
            ->scalar('type')
            ->inList('type', self::TYPES)
            ->notEmptyString('type');

        $validator
            ->allowEmptyString('section_id')
            ->integer('section_id')
            ->greaterThanOrEqual('section_id', 1);

        $this->measurement($validator, 'lot_area_m2', self::AREA_MIN, self::AREA_MAX);
        $this->measurement($validator, 'indiviso_pct', self::INDIVISO_MIN, self::INDIVISO_MAX);

        $validator->boolean('is_active')->notEmptyString('is_active');

        return $validator;
    }

    /**
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        // Cake's default lets several NULLs through; here a NULL section is a value of its own.
        // The error belongs to the number, not to the first column of the key (`isUnique()` would pick that one).
        $rules->add(
            new IsUnique(['development_id', 'section_id', 'number'], ['allowMultipleNulls' => false]),
            '_isUnique',
            ['errorField' => 'number', 'message' => 'This number is already in use in this section.'],
        );

        $exists = new ExistsIn(['development_id', 'section_id'], 'Sections');
        $rules->add(
            fn(EntityInterface $unit, array $options): bool => $unit->get('section_id') === null
                || $exists($unit, $options),
            '_existsIn',
            ['errorField' => 'section_id', 'message' => 'The section does not exist in this development.'],
        );

        return $rules;
    }

    /**
     * The active units that have no payer on a day: no current primary occupancy of their payer role (spec units,
     * "Units without a payer"). Without a day it is today in the business time zone.
     *
     * Only the units of developments inside `occupancyScope` can be returned: where the actor cannot read occupancies
     * every unit would look payer-less, so none is reported instead (never a false flag).
     *
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Query.
     * @param \App\Authorization\DevelopmentScope $occupancyScope Developments whose occupancies the actor reads.
     * @param \Cake\I18n\Date|null $on Day to ask about.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    public function findWithoutPayer(
        SelectQuery $query,
        DevelopmentScope $occupancyScope,
        ?Date $on = null,
    ): SelectQuery {
        if ($occupancyScope->isEmpty()) {
            return $query->where(['1 = 0']);
        }
        if (!$occupancyScope->isAll()) {
            $query->where(['Units.development_id IN' => $occupancyScope->ids()]);
        }
        $paying = $this->fetchTable('Occupancies')
            ->find('current', on: $on, developmentScope: $occupancyScope)
            ->select(['one' => 1])
            ->where([
                'Occupancies.is_primary' => true,
                'Occupancies.development_id' => new IdentifierExpression('Units.development_id'),
                'Occupancies.unit_id' => new IdentifierExpression('Units.id'),
                'Occupancies.role' => new IdentifierExpression('Units.payer'),
            ]);

        return $query
            ->where(['Units.is_active' => true])
            ->where(fn(QueryExpression $exp): QueryExpression => $exp->notExists($paying));
    }

    /**
     * Change the payer of a unit through the definer function, the only way the database lets it change (the history
     * row is appended by the database, with the acting user). The actor is decided by the function; this method adds
     * the layers above it: the scope must reach the unit's development and the development must take writes (an
     * archived one refuses everyone, the super-administrator included, which the function itself does not).
     *
     * @param \App\Model\Entity\Unit $unit Unit read under a scope.
     * @param string $payer `owner` or `tenant`.
     * @param \App\Authorization\DevelopmentScope $scope Developments the actor may change payers in.
     * @return bool False when the payer is not one of the two roles; true when the unit has it now.
     * @throws \App\Model\Exception\DevelopmentScopeViolation When the scope does not reach the unit, the development
     *  is archived, or the function refuses the actor (not allowed, missing or foreign unit: one answer for all).
     */
    public function setPayer(Unit $unit, string $payer, DevelopmentScope $scope): bool
    {
        if ($unit->isNew()) {
            throw new LogicException('A unit must be saved before its payer changes.');
        }
        $developmentId = (int)$unit->getOriginal('development_id');
        if (!in_array($payer, self::PAYERS, true)) {
            return false;
        }
        if (!$scope->allows($developmentId)) {
            throw new DevelopmentScopeViolation();
        }

        try {
            return $this->getConnection()->transactional(function () use ($unit, $payer, $developmentId): bool {
                if (!$this->developmentTakesWrites($developmentId)) {
                    throw new DevelopmentScopeViolation();
                }
                $this->getConnection()->execute(
                    'SELECT public.unit_set_payer(?, ?)',
                    [(int)$unit->id, $payer],
                    ['integer', 'string'],
                )->fetchAll();

                return true;
            });
        } catch (Throwable $e) {
            for ($previous = $e; $previous !== null; $previous = $previous->getPrevious()) {
                $state = $previous instanceof PDOException ? ($previous->errorInfo[0] ?? null) : null;
                if ($state === '42501') {
                    throw new DevelopmentScopeViolation();
                }
                if ($state === '22023') {
                    return false;
                }
            }

            throw $e;
        }
    }

    /**
     * An optional positive measurement that fits its column once rounded; `NaN` is not numeric, so it is refused.
     *
     * @param \Cake\Validation\Validator $validator Validator.
     * @param string $field Column.
     * @param float $min Smallest accepted value.
     * @param float $max Largest accepted value.
     * @return void
     */
    private function measurement(Validator $validator, string $field, float $min, float $max): void
    {
        $validator
            ->allowEmptyString($field)
            ->numeric($field)
            ->add($field, 'finite', [
                'rule' => fn(mixed $value): bool => !is_float($value) || is_finite($value),
                'message' => 'The value must be a finite number.',
            ])
            ->greaterThanOrEqual($field, $min)
            ->lessThanOrEqual($field, $max);
    }
}
