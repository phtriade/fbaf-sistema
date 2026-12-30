<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

fin_exigir('contestacao', 'ver');

$pageTitle = 'Contestações — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card">
    <?php fin_render_menu('/fin/contestacao.php'); ?>

    <h1>Contestações</h1>
    <p class="muted">A implementar.</p>
    <p class="muted u-fs-md">
        Permissão de edição: <strong><?= fin_pode('contestacao', 'editar') ? 'Sim' : 'Não' ?></strong>.
    </p>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';