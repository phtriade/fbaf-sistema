<?php
// =========================================================================
// /adm/adm_diverso.php — Ferramentas "Diversos" do painel Master
//
// Acesso: exigir_master()
// Mostra botões para ferramentas administrativas diversas.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';

inicia_sessao();
exigir_master();

$pageTitle = 'Diversos — Sistema — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Diversos</h1>
            <p class="muted c-page-header__subtitle">Ferramentas administrativas do sistema (Master).</p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </div>

    <nav class="btn-grid" aria-label="Ferramentas diversas">
        <a href="/adm/adm_log.php" class="btn">
            <span class="btn-icon" aria-hidden="true">📜</span>
            LOG
        </a>
    </nav>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';