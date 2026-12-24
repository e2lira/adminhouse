<?php
/**
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Development $development
 * @var \App\Model\Entity\Unit $unit
 * @var \App\Model\Entity\Occupancy $occupancy
 * @var array<int, string> $people
 * @var array<string, string> $roles
 * @var string $title
 * @var string $url
 */
$this->assign('title', $title);
$unitUrl = '/developments/' . (int)$development->id . '/units/' . (int)$unit->id;
?>
<p>
    <a href="<?= h($this->Url->build($unitUrl)) ?>">
        &larr; <?= h($development->number_label) ?> <?= h($unit->number) ?>
    </a>
</p>
<h1><?= h($title) ?></h1>
<p><?= h($development->number_label) ?> <?= h($unit->number) ?></p>

<?= $this->Form->create($occupancy, ['url' => $url]) ?>
<?= $this->Form->control('person_id', [
    'label' => 'Persona',
    'type' => 'select',
    'options' => $people,
    'empty' => 'Elige una persona',
    'required' => false,
]) ?>
<?= $this->Form->control('role', [
    'label' => 'Rol',
    'type' => 'select',
    'options' => $roles,
    'empty' => 'Elige un rol',
    'required' => false,
]) ?>
<?= $this->Form->control('is_primary', [
    'label' => 'Es la persona principal (propietario o inquilino titular)',
    'type' => 'checkbox',
]) ?>
<?= $this->Form->control('starts_on', [
    'label' => 'Desde',
    'type' => 'date',
    'required' => false,
]) ?>
<?= $this->Form->control('ends_on', [
    'label' => 'Hasta, sin incluir ese día (opcional)',
    'type' => 'date',
    'required' => false,
]) ?>

<?= $this->Form->button('Guardar') ?>
<?= $this->Form->end() ?>
