<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use LogicException;

/**
 * The payer change history of the units (spec occupancies: "Payer change history", design AD11, A6). It is read only
 * by construction: the database appends rows through a trigger of its own and refuses every other write, so this table
 * has no way to save or delete, and reads follow the development scope like every other scoped table.
 */
class UnitPayerChangesTable extends Table
{
    use ScopedBulkOperationsTrait;

    /**
     * @param array<string, mixed> $config Table configuration.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('unit_payer_changes');
        $this->setPrimaryKey('id');
        $this->addBehavior('DevelopmentScoped');
    }

    /**
     * The changes of one unit, newest first.
     *
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Query.
     * @param int $unitId Unit id.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    public function findForUnit(SelectQuery $query, int $unitId): SelectQuery
    {
        return $query->where(['UnitPayerChanges.unit_id' => $unitId])->orderBy(['UnitPayerChanges.id' => 'DESC']);
    }

    /**
     * @param \Cake\Datasource\EntityInterface $entity Row.
     * @param array<string, mixed> $options Save options.
     * @return \Cake\Datasource\EntityInterface|false
     * @throws \LogicException Always: only the database writes the history.
     */
    public function save(EntityInterface $entity, array $options = []): EntityInterface|false
    {
        throw new LogicException('The payer history is written by the database only.');
    }

    /**
     * @param \Cake\Datasource\EntityInterface $entity Row.
     * @param array<string, mixed> $options Delete options.
     * @return bool
     * @throws \LogicException Always: the history is append-only.
     */
    public function delete(EntityInterface $entity, array $options = []): bool
    {
        throw new LogicException('The payer history is append-only.');
    }
}
