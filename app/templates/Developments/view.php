<?php
/**
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Development $development
 * @var \App\Model\Entity\Development|null $bank Null when the viewer may not read bank data.
 * @var bool $seesUnits
 * @var bool $seesPeople
 * @var bool $managesRoles
 * @var bool $edits
 * @var array<string, string> $types
 */
$this->assign('title', 'Desarrollo');
$base = '/developments/' . (int)$development->id;
?>
<p><a href="<?= h($this->Url->build('/developments')) ?>">&larr; Desarrollos</a></p>
<h1><?= h($development->name) ?></h1>
<dl>
    <dt>Tipo</dt>
    <dd><?= h($types[$development->type] ?? $development->type) ?></dd>
    <dt>Nombre de la sección</dt>
    <dd><?= h($development->section_label) ?></dd>
    <dt>Nombre del número</dt>
    <dd><?= h($development->number_label) ?></dd>
    <dt>Dirección</dt>
    <dd><?= h($development->address ?? 'Sin dato') ?></dd>
    <dt>Teléfono</dt>
    <dd><?= h($development->phone ?? 'Sin dato') ?></dd>
    <dt>RFC</dt>
    <dd><?= h($development->rfc ?? 'Sin dato') ?></dd>
    <dt>Estado</dt>
    <dd><?= $development->archived_at !== null ? 'Archivado' : 'Activo' ?></dd>
</dl>
<?php if ($bank !== null) : ?>
<h2>Datos bancarios</h2>
<dl>
    <dt>Banco</dt>
    <dd><?= h($bank->bank_name ?? 'Sin dato') ?></dd>
    <dt>Cuenta bancaria</dt>
    <dd><?= h($bank->bank_account ?? 'Sin dato') ?></dd>
</dl>
<?php endif; ?>
<ul>
    <?php if ($seesUnits) : ?>
    <li><a href="<?= h($this->Url->build($base . '/units')) ?>">Unidades</a></li>
    <?php endif; ?>
    <?php if ($seesPeople) : ?>
    <li><a href="<?= h($this->Url->build($base . '/people')) ?>">Personas</a></li>
    <?php endif; ?>
    <?php if ($managesRoles) : ?>
    <li><a href="<?= h($this->Url->build($base . '/role-assignments')) ?>">Roles de usuarios</a></li>
    <?php endif; ?>
    <?php if ($edits) : ?>
    <li><a href="<?= h($this->Url->build($base . '/edit')) ?>">Editar</a></li>
    <?php endif; ?>
</ul>
