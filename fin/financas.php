<?php
// =========================================================================
// /fin/financas.php — Entrada da seção Finanças
// Acesso: Conselho ou Financa
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

fin_exigir_diretoria(['Conselho', 'Financa']);

$pageTitle = 'Finanças — FBAF';
$activeNav = 'inicio';
require_once __DIR__ . '/../lay/cabecalho.php';
require_once __DIR__ . '/../lay/topo_federacao.php';
fed_topo('financas', '', '/cad/usuario_federacao.php');
?>

<section class="card">
    <h2 class="u-mt-0">Finanças</h2>
    <p class="muted">Escolha uma opção acima.</p>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';
