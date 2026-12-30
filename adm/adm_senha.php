<?php
// =========================================================================
// /adm/adm_senha.php — Gerenciamento de senhas (Master) — placeholder
//
// Acesso: exigir_master()
// Placeholder enquanto a ferramenta não é implementada.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';

inicia_sessao();
exigir_master();

$pageTitle = 'Senhas — Sistema — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card c-container c-container--sm u-text-center">
    <h1>Senhas</h1>
    <p class="muted">A implementar.</p>
    <p class="u-mt-20">
        <a href="/cad/usuario_index.php" class="btn btn-secondary">Sair</a>
    </p>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';