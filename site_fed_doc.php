<?php
// =========================================================================
// /site_fed_doc.php — Federação: Documentos
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';

inicia_sessao();

$pageTitle   = 'Documentos — Federação — FBAF';
$activeNav   = 'site_federacao';
$fedAtivo    = 'doc';
$layCssExtra = ['layout_site_federacao'];
require_once __DIR__ . '/lay/cabecalho_pub.php';
require_once __DIR__ . '/lay/menu_federacao.php';
?>

<section class="card fed-bloco">
    <h2>Documentos</h2>
    <p class="muted">A Implementar</p>
</section>

<?php
require_once __DIR__ . '/lay/rodape.php';
