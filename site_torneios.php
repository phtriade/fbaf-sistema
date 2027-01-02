<?php
// =========================================================================
// /site_torneios.php
// Área que exibe os títulos e conqusitas da FBAF
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';

inicia_sessao();

$pageTitle = 'Torneios — FBAF';
$activeNav = 'site_torneios';
require_once __DIR__ . '/lay/cabecalho_pub.php';
?>

<section class="card" style="max-width:900px; margin:0 auto;">
    <h1>Torneios</h1>
    <p class="muted">A implementar.</p>
</section>

<?php
require_once __DIR__ . '/lay/rodape.php';
