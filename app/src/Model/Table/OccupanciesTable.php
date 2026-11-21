<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Clock\BusinessClock;
use App\Database\ConstraintViolation;
use App\Model\Entity\Occupancy;
use App\Model\Exception\DevelopmentScopeViolation;
use Cake\Database\Expression\ComparisonExpression;
use Cake\Database\Expression\FunctionExpression;
use Cake\Datasource\EntityInterface;
use Cake\I18n\Date;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use LogicException;
use PDOException;
use Throwable;

/**
 * Owner and tenant periods of people on units, under layer 1 (reads and writes need the development scope, bulk
 * statements are refused) and the archived-development guard. A period is the half-open range `[starts_on, ends_on)`:
 * the end day itself is free.
 *
 * History is kept: an occupancy is never deleted, and an existing one changes in one way only, its end date (the
 * database trigger says the same for every login). A mistaken row is deleted by the super-administrator in SQL.
 *
 * The person is checked by the database alone (the composite key to `person_developments`, design AD9): a person that
 * does not exist and one linked only to another development fail the same constraint, and no application rule reads
 * people, so nothing here can tell them apart.
 */
class OccupanciesTable extends Table
{
    use ScopedBulkOperationsTrait;
    use RefusesArchivedDevelopmentTrait;
    use ScopedOperationTrait {
        save as private saveUnderScope;
    }

    /**
     * @var list<string>
     */
    public const ROLES = ['owner', 'tenant'];

    /**
     * @param array<string, mixed> $config Table configuration.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('occupancies');
        $this->setPrimaryKey('id');
        $this->setEntityClass(Occupancy::class);

        $this->addBehavior('Timestamp');
        $this->addBehavior('DevelopmentScoped');
    }

    /**
     * The occupancies whose period contains a day: `daterange(starts_on, ends_on, '[)') @> day`, so the start day is
     * in and the end day is out. Without a day it is today in the business time zone (not the database's or PHP's).
     *
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Query.
     * @param \Cake\I18n\Date|null $on Day to ask about.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    public function findCurrent(SelectQuery $query, ?Date $on = null): SelectQuery
    {
        $period = new FunctionExpression('daterange', [
            $this->aliasField('starts_on') => 'identifier',
            $this->aliasField('ends_on') => 'identifier',
            "'[)'" => 'literal',
        ]);

        // Cast explicitly: an untyped parameter would be read as a range, not as the day.
        $day = (new FunctionExpression(
            'CAST',
            ['day' => ($on ?? (new BusinessClock())->today())->format('Y-m-d')],
            ['day' => 'date'],
        ))
            ->setConjunction(' AS')
            ->add(['date' => 'literal']);

        return $query->where(new ComparisonExpression($period, $day, null, '@>'));
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence('person_id', 'create')
            ->integer('person_id')
            ->greaterThanOrEqual('person_id', 1)
            ->notEmptyString('person_id');
        $validator
            ->requirePresence('role', 'create')
            ->scalar('role')
            ->inList('role', self::ROLES)
            ->notEmptyString('role');
        $validator->boolean('is_primary')->notEmptyString('is_primary');
        $validator->requirePresence('starts_on', 'create')->date('starts_on')->notEmptyDate('starts_on');
        $validator->allowEmptyDate('ends_on')->date('ends_on');

        return $validator;
    }

    /**
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        // The database check says the same; this one gives the field error for a new row and for ending a tenancy.
        $rules->add(
            fn(EntityInterface $row): bool => $row->get('ends_on') === null
                || $row->get('ends_on') > $row->get('starts_on'),
            '_period',
            ['errorField' => 'ends_on', 'message' => 'The end must be after the start.'],
        );

        return $rules;
    }

    /**
     * Nobody deletes an occupancy through the application (the database grants it to the super-administrator only).
     *
     * @param \Cake\Datasource\EntityInterface $entity Occupancy.
     * @param array<string, mixed> $options Delete options.
     * @return bool
     * @throws \LogicException Always.
     */
    public function delete(EntityInterface $entity, array $options = []): bool
    {
        throw new LogicException('Occupancies are never deleted through the application.');
    }

    /**
     * Create an occupancy, or end one by setting its `ends_on`; nothing else of an existing row is ever written.
     *
     * @param \Cake\Datasource\EntityInterface $entity Occupancy to save.
     * @param array<string, mixed> $options Save options; `developmentScope` is required.
     * @return \Cake\Datasource\EntityInterface|false
     * @throws \LogicException When an existing occupancy has any other field changed.
     * @throws \App\Model\Exception\DevelopmentScopeViolation When the database refuses the actor (not allowed or archived).
     */
    public function save(EntityInterface $entity, array $options = []): EntityInterface|false
    {
        if (!$entity->isNew() && array_diff($entity->getDirty(), ['ends_on', 'modified']) !== []) {
            throw new LogicException('An occupancy can only be ended: nothing but its end date changes.');
        }

        try {
            return $this->saveUnderScope($entity, $options);
        } catch (Throwable $e) {
            for ($previous = $e; $previous !== null; $previous = $previous->getPrevious()) {
                $state = $previous instanceof PDOException ? ($previous->errorInfo[0] ?? null) : null;
                if ($state === '42501') {
                    throw new DevelopmentScopeViolation();
                }
                if ($state === '23514') {
                    // Told apart by the identity of what the database raised: the period check (by its constraint name)
                    // or the trigger that lets the end be set once (somebody ended it a moment ago). Anything else is
                    // not ours to explain and is rethrown.
                    $message = (string)($previous->errorInfo[2] ?? '');
                    $rule = match (true) {
                        str_contains($message, 'occupancies_period_check') => '_period',
                        str_contains($message, 'The end of an occupancy is set once') => '_ended',
                        default => null,
                    };
                    if ($rule !== null) {
                        $entity->setError('ends_on', [$rule => 'The end of this occupancy cannot be set.']);

                        return false;
                    }
                }
            }

            throw $e;
        }
    }

    /**
     * The exclusion and foreign key constraints are shown on the field they are about, by name: the exclusions run
     * over expressions and name no column, and a person that is missing and one of another development give the same
     * constraint (AD9).
     *
     * @param \App\Database\ConstraintViolation $violation Violation.
     * @return string|null
     */
    protected function violationField(ConstraintViolation $violation): ?string
    {
        return match ($violation->constraint) {
            'occupancies_no_overlap_per_person' => 'starts_on',
            'occupancies_one_primary_per_role' => 'is_primary',
            'occupancies_person_development_fkey' => 'person_id',
            'occupancies_unit_fkey' => 'unit_id',
            default => $violation->field(),
        };
    }
}
