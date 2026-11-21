<?php
/**
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Development $development
 * @var \App\Model\Entity\Unit $unit
 * @var bool $canManage
 * @var array<string, string> $types
 * @var array<string, string> $payers
 * @var bool $canChangePayer
 * @var bool $canManageOccupancies
 * @var list<\Cake\Datasource\EntityInterface> $history
 * @var \Cake\I18n\Date $today
 * @var bool $readsOccupancies
 * @var list<\App\Model\Entity\Occupancy> $occupancies
 * @var array<int, string> $people
 * @var \App\Model\Entity\Occupancy|null $responsible
 */
$this->assign('title', 'Unidad');
$base = '/developments/' . (int)$development->id . '/units';
$unitUrl = $base . '/' . (int)$unit->id;
?>
<p><a href="<?= h($this->Url->build($base)) ?>">&larr; Unidades</a></p>
<h1><?= h($development->number_label) ?> <?= h($unit->number) ?></h1>
<dl>
    <dt><?= h($development->section_label) ?></dt>
    <dd><?= h($unit->section?->name ?? 'Sin asignar') ?></dd>
    <dt><?= h($development->number_label) ?></dt>
    <dd><?= h($unit->number) ?></dd>
    <dt>Tipo</dt>
    <dd><?= h($types[$unit->type] ?? $unit->type) ?></dd>
    <dt>Superficie del lote (m²)</dt>
    <dd><?= h($unit->lot_area_m2 ?? 'Sin dato') ?></dd>
    <dt>Indiviso (%)</dt>
    <dd><?= h($unit->indiviso_pct ?? 'Sin dato') ?></dd>
    <dt>Estado</dt>
    <dd><?= $unit->is_active ? 'Activa' : 'Inactiva' ?></dd>
</dl>
<?php if ($canManage) : ?>
<p><a href="<?= h($this->Url->build($unitUrl . '/edit')) ?>">Editar</a></p>
<?php endif; ?>

<h2>Pagador</h2>
<p>Pagador: <?= h($payers[$unit->payer] ?? $unit->payer) ?></p>
<?php if ($readsOccupancies) : ?>
    <?php if ($responsible !== null) : ?>
<p data-responsible="<?= (int)$responsible->person_id ?>">
    Responsable: <?= h($people[$responsible->person_id] ?? 'Persona') ?>
</p>
    <?php elseif ($unit->is_active) : ?>
<p data-no-payer="1">Sin pagador</p>
    <?php endif; ?>
<?php endif; ?>
<?php if ($canChangePayer) : ?>
    <?= $this->Form->create(null, ['url' => $unitUrl . '/payer']) ?>
    <?= $this->Form->control('payer', [
        'label' => 'Pagador',
        'type' => 'select',
        'options' => $payers,
        'value' => $unit->payer,
    ]) ?>
    <?= $this->Form->button('Cambiar pagador') ?>
    <?= $this->Form->end() ?>
<?php endif; ?>

<h3>Historial del pagador</h3>
<table>
    <thead>
        <tr>
            <th>Fecha</th>
            <th>Pagador</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($history as $change) : ?>
        <tr data-payer-change="<?= h($change->payer) ?>">
            <td><?= h($change->changed_at?->format('Y-m-d H:i')) ?></td>
            <td><?= h($payers[$change->payer] ?? $change->payer) ?></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<?php if ($readsOccupancies) : ?>
<h2>Ocupantes</h2>
    <?php if ($canManageOccupancies) : ?>
<p><a href="<?= h($this->Url->build($unitUrl . '/occupancies/add')) ?>">Agregar ocupante</a></p>
    <?php endif; ?>
<table>
    <thead>
        <tr>
            <th>Persona</th>
            <th>Rol</th>
            <th>Principal</th>
            <th>Desde</th>
            <th>Hasta</th>
            <th></th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($occupancies as $occupancy) : ?>
        <tr data-occupancy="<?= (int)$occupancy->id ?>">
            <td><?= h($people[$occupancy->person_id] ?? 'Persona') ?></td>
            <td><?= h($payers[$occupancy->role] ?? $occupancy->role) ?></td>
            <td><?= $occupancy->is_primary ? 'Sí' : 'No' ?></td>
            <td><?= h($occupancy->starts_on->format('Y-m-d')) ?></td>
            <td><?= h($occupancy->ends_on?->format('Y-m-d') ?? 'Sin fecha de término') ?></td>
            <td>
                <?php if ($canManageOccupancies && $occupancy->ends_on === null) : ?>
                    <?php $endUrl = $unitUrl . '/occupancies/' . (int)$occupancy->id . '/end'; ?>
                    <?= $this->Form->create(null, ['url' => $endUrl, 'data-end-form' => (int)$occupancy->id]) ?>
                    <?= $this->Form->control('ends_on', [
                        'label' => 'Termina el',
                        'type' => 'date',
                        'value' => $today->format('Y-m-d'),
                    ]) ?>
                    <?= $this->Form->button('Terminar') ?>
                    <?= $this->Form->end() ?>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
