<?php
// =========================================================================
// /site_recorde.php
// Área que exibe os Recordes da FBAF
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';

inicia_sessao();

$pageTitle = 'Recordes — FBAF';
$activeNav = 'site_recorde';
require_once __DIR__ . '/lay/cabecalho_pub.php';
?>

<section class="card" style="max-width:900px; margin:0 auto;">
    <h1>Recordes</h1>
    <p class="muted">A implementar.</p>
</section>

<?php
require_once __DIR__ . '/lay/rodape.php';
