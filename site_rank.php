<?php
// =========================================================================
// /site_rank.php
// Área que exibe os Ranqueamento da FBAF
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';

inicia_sessao();

$pageTitle = 'Ranqueamento — FBAF';
$activeNav = 'site_rank';
require_once __DIR__ . '/lay/cabecalho_pub.php';
?>

<section class="card" style="max-width:900px; margin:0 auto;">
    <h1>Ranqueamento</h1>
    <p class="muted">A implementar.</p>
</section>

<?php
require_once __DIR__ . '/lay/rodape.php';
