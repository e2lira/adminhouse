<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\Development;
use App\Model\Entity\Occupancy;
use App\Model\Entity\Unit;
use App\Model\Exception\DevelopmentScopeViolation;
use App\Policy\DevelopmentPolicy;
use App\Policy\UnitsAccess;
use Cake\Http\Response;
use Cake\I18n\Date;
use DateTimeImmutable;

/**
 * Occupancies of a unit: create one and end one. There is no list (the unit page shows them), no edit and no delete:
 * an occupancy changes in one way only, its end date, and a mistaken row is corrected by the super-administrator in SQL
 * (history is kept). Creating or ending an occupancy never creates a user, a person or a role assignment (D7).
 *
 * Every action first resolves the development named in the URL under the scope the action needs (`occupancies.manage`),
 * so a development outside it answers the same bare 404 as one that does not exist (AC-MD-1). The unit and the
 * occupancy are always looked up by their ids AND the development (and unit) of the URL. A write authorizes the entity
 * itself, carrying the development of the URL, before anything is saved (the table policy only gates the interface:
 * an archived development refuses everyone, the super-administrator included), and saves under the manage scope, never
 * the view scope. The unit and the development of a new occupancy come from the URL, never from the form.
 *
 * Whether the person belongs to this development is decided by the database alone (design AD9): a person that does not
 * exist and one of another development get the same message, and nothing here reads people to tell them apart. The
 * list of people on the form is the one the actor is allowed to read in this development.
 *
 * @property \App\Model\Table\OccupanciesTable $Occupancies
 * @property \App\Controller\Component\DevelopmentScopeComponent $DevelopmentScope
 */
class OccupanciesController extends AppController
{
    use ResolvesDevelopmentTrait;

    private const FIELDS = ['person_id', 'role', 'is_primary', 'starts_on', 'ends_on'];
    private const ROLES = ['owner' => 'Propietario', 'tenant' => 'Inquilino'];
    private const NOT_SAVED = 'No se pudo guardar la ocupación.';
    private const NOT_ALLOWED = 'El desarrollo no admite cambios en este momento.';
    private const NOT_VALID_PERSON = 'La persona elegida no es válida para este desarrollo.';
    private const PERIOD = 'La fecha de término debe ser posterior a la de inicio.';
    private const ENDED = 'La ocupación ya terminó.';
    private const NO_END = 'Escribe una fecha de término válida.';

    /**
     * Spanish copy for the field errors, by field and rule (the model keeps its messages in English). Every foreign
     * key violation on the person is one message, whether the person is missing or belongs to another development.
     */
    private const ERRORS = [
        'person_id' => ['_existsIn' => self::NOT_VALID_PERSON, '*' => 'Elige una persona.'],
        'role' => ['*' => 'Elige si es propietario o inquilino.'],
        'is_primary' => [
            '_exclusion' => 'La unidad ya tiene un titular principal con ese rol en ese periodo.',
            '*' => 'Indica si es la persona principal.',
        ],
        'starts_on' => [
            '_exclusion' => 'Esa persona ya tiene una ocupación con ese rol que se traslapa con el periodo.',
            '*' => 'Escribe la fecha de inicio.',
        ],
        'ends_on' => ['_period' => self::PERIOD, '_ended' => self::ENDED, '*' => self::NO_END],
    ];

    /**
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();

        $this->loadComponent('DevelopmentScope');
    }

    /**
     * @param string|int $developmentId Development id from the URL.
     * @param string|int $unitId Unit id from the URL.
     * @return \Cake\Http\Response|null
     */
    public function add(int|string $developmentId, int|string $unitId): ?Response
    {
        $development = $this->writableDevelopment($developmentId);
        $unit = $this->unitOf($development, $unitId);
        $occupancy = $this->Occupancies->newEmptyEntity();
        $occupancy->development_id = (int)$development->id;
        $occupancy->unit_id = (int)$unit->id;
        $this->Authorization->authorize($occupancy, 'add');

        if ($this->request->is('post')) {
            $this->Occupancies->patchEntity($occupancy, $this->occupancyData());
            if ($this->persist($occupancy, $development)) {
                $this->Flash->success('Ocupación registrada.');

                return $this->redirect($this->unitUrl($development, $unit));
            }
            $this->fail($occupancy);
        }

        return $this->showForm($development, $unit, $occupancy);
    }

    /**
     * End an occupancy: the one change an existing occupancy takes. Only `ends_on` is read from the request.
     *
     * @param string|int $developmentId Development id from the URL.
     * @param string|int $unitId Unit id from the URL.
     * @param string|int $id Occupancy id from the URL.
     * @return \Cake\Http\Response
     */
    public function end(int|string $developmentId, int|string $unitId, int|string $id): Response
    {
        $this->request->allowMethod(['post']);
        $development = $this->writableDevelopment($developmentId);
        $unit = $this->unitOf($development, $unitId);
        /** @var \App\Model\Entity\Occupancy $occupancy */
        $occupancy = $this->Occupancies
            ->find('all', developmentScope: $this->occupancyScope($development))
            ->where([
                'Occupancies.id' => $this->DevelopmentScope->recordId($id),
                'Occupancies.unit_id' => $unit->id,
                'Occupancies.development_id' => $development->id,
            ])
            ->firstOrFail();
        $this->Authorization->authorize($occupancy, 'end');

        $day = $this->day($this->request->getData('ends_on'));
        if ($occupancy->ends_on !== null) {
            $this->Flash->warning(self::ENDED);
        } elseif ($day === null) {
            $this->Flash->error(self::NO_END);
        } else {
            // Set explicitly: it is the one change this action makes, whatever the request carries.
            $occupancy->ends_on = $day;
            if ($this->persist($occupancy, $development)) {
                $this->Flash->success('Ocupación terminada.');
            } else {
                $this->Flash->error(match (true) {
                    isset($occupancy->getError('ends_on')['_period']) => self::PERIOD,
                    isset($occupancy->getError('ends_on')['_ended']) => self::ENDED,
                    $occupancy->getError('development_id') !== [] => self::NOT_ALLOWED,
                    default => self::NOT_SAVED,
                });
            }
        }

        return $this->redirect($this->unitUrl($development, $unit));
    }

    /**
     * To write: the user must hold `occupancies.manage` somewhere (otherwise 403), and in this development (otherwise
     * 404). The entity policy still has to allow the row (archived developments refuse).
     *
     * @param string|int $developmentId Development id from the URL.
     * @return \App\Model\Entity\Development
     */
    private function writableDevelopment(int|string $developmentId): Development
    {
        $this->Authorization->authorize($this->Occupancies, 'add');

        return $this->developmentUnder($developmentId, DevelopmentPolicy::OCCUPANCIES_MANAGE);
    }

    /**
     * A unit of the development of the URL, read under the `units.view` scope.
     *
     * @param \App\Model\Entity\Development $development Development of the URL.
     * @param string|int $id Unit id from the URL.
     * @return \App\Model\Entity\Unit
     */
    private function unitOf(Development $development, int|string $id): Unit
    {
        /** @var \App\Model\Entity\Unit */
        return $this->fetchTable('Units')
            ->find('all', developmentScope: $this->DevelopmentScope->for(UnitsAccess::VIEW))
            ->where([
                'Units.id' => $this->DevelopmentScope->recordId($id),
                'Units.development_id' => $development->id,
            ])
            ->firstOrFail();
    }

    /**
     * Save under the manage scope, for the development of the URL, and report whether the row was written. A refusal
     * of the database (the development was archived a moment ago, or the actor lost the right) is one answer.
     *
     * @param \App\Model\Entity\Occupancy $occupancy Occupancy, already authorized.
     * @param \App\Model\Entity\Development $development Development of the URL.
     * @return bool
     */
    private function persist(Occupancy $occupancy, Development $development): bool
    {
        try {
            return $this->Occupancies->save($occupancy, [
                'developmentScope' => $this->DevelopmentScope->for(DevelopmentPolicy::OCCUPANCIES_MANAGE),
                'developmentId' => (int)$development->id,
            ]) !== false;
        } catch (DevelopmentScopeViolation) {
            $occupancy->setError('development_id', ['_scope' => 'The development does not take this write.']);

            return false;
        }
    }

    /**
     * The fields a form may send; the key, the development and the unit are never taken from the request.
     *
     * @return array<string, mixed>
     */
    private function occupancyData(): array
    {
        return array_intersect_key((array)$this->request->getData(), array_flip(self::FIELDS));
    }

    /**
     * @param mixed $value Date as typed, `YYYY-MM-DD`.
     * @return \Cake\I18n\Date|null Null for anything that is not a real calendar date in that format.
     */
    private function day(mixed $value): ?Date
    {
        // The shape comes first: the parser throws on a NUL byte instead of returning false.
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value ? new Date($value) : null;
    }

    /**
     * Show why an occupancy was not saved, in Spanish: a development that takes no writes is a message of its own, the unit (not
     * a form field) is one generic message, anything else is shown on the fields.
     *
     * @param \App\Model\Entity\Occupancy $occupancy Occupancy with errors.
     * @return void
     */
    private function fail(Occupancy $occupancy): void
    {
        if ($occupancy->getError('development_id') !== []) {
            $this->Flash->error(self::NOT_ALLOWED);

            return;
        }
        foreach ($occupancy->getErrors() as $field => $rules) {
            $copy = self::ERRORS[$field] ?? [];
            $translated = [];
            foreach (array_keys((array)$rules) as $rule) {
                $translated[$rule] = $copy[$rule] ?? $copy['*'] ?? 'El valor no es válido.';
            }
            $occupancy->setError($field, $translated, true);
        }
        $this->Flash->error(self::NOT_SAVED);
    }

    /**
     * @param \App\Model\Entity\Development $development Development of the URL.
     * @param \App\Model\Entity\Unit $unit Unit of the URL.
     * @return string
     */
    private function unitUrl(Development $development, Unit $unit): string
    {
        return '/developments/' . (int)$development->id . '/units/' . (int)$unit->id;
    }

    /**
     * @param \App\Model\Entity\Development $development Development of the URL.
     * @param \App\Model\Entity\Unit $unit Unit of the URL.
     * @param \App\Model\Entity\Occupancy $occupancy Occupancy to show.
     * @return \Cake\Http\Response
     */
    private function showForm(Development $development, Unit $unit, Occupancy $occupancy): Response
    {
        $people = $this->fetchTable('People')
            ->find('all', developmentScope: $this->occupancyScope($development))
            ->select(['People.id', 'People.name'])
            ->orderBy(['People.name' => 'ASC', 'People.id' => 'ASC'])
            ->all()
            ->combine('id', 'name')
            ->toArray();
        $title = 'Nuevo ocupante';
        $url = $this->unitUrl($development, $unit) . '/occupancies/add';
        $roles = self::ROLES;
        $this->set(compact('development', 'unit', 'occupancy', 'people', 'roles', 'title', 'url'));

        return $this->render('form');
    }
}
