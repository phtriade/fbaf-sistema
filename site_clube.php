<?php
// =========================================================================
// /site_clube.php
// Página que apresenta os Clubes filiados à FBAF
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';

inicia_sessao();

$pageTitle = 'Clubes — FBAF';
$activeNav = 'site_clube';
require_once __DIR__ . '/lay/cabecalho.php';
?>

<section class="card" style="max-width:900px; margin:0 auto;">
    <h1>Clubes</h1>
    <p class="muted">A implementar.</p>
</section>

<?php
require_once __DIR__ . '/lay/rodape.php';
