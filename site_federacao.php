<?php
// =========================================================================
// /site_federacao.php
// Área que exibe as informações da FBAF
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';

inicia_sessao();

$pageTitle = 'Federação — FBAF';
$activeNav = 'site_federacao';
require_once __DIR__ . '/lay/cabecalho.php';
?>

<section class="card" style="max-width:900px; margin:0 auto;">
    <h1>Federação</h1>
    <p class="muted">A implementar.</p>
</section>

<?php
require_once __DIR__ . '/lay/rodape.php';
