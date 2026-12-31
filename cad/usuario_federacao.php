<?php
// =========================================================================
// /cad/usuario_federacao.php — Hub da Federação
//
// - Acessível a qualquer usuário logado (exigir_usuario)
// - Menu no topo: opções conforme o nível de diretoria +
//   botão "Avisos" para qualquer diretoria (acessDiretoria != Null/Não)
// - Conteúdo default: documentações públicas da federação (a implementar)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';

inicia_sessao();
exigir_usuario();

$menu = opcoes_federacao();

// Botão "Avisos" — visível apenas para diretoria (acessDiretoria != Null/Não)
if (tem_acesso_diretoria()) {
    $menu[] = [
        'rotulo' => 'Avisos',
        'pagina' => '/cad/usuario_avisos.php',
        'icone'  => '📢',
    ];
}

// Cargos da diretoria — Presidência ou Master
if (opcao_diretoria_atual() === 'Presidencia' || is_master()) {
    $menu[] = [
        'rotulo' => 'Cargos',
        'pagina' => '/cad/diretoria_cargos.php',
        'icone'  => '🎖️',
    ];
}

$pageTitle = 'Federação — FBAF';
$activeNav = 'inicio';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<style>
    .fba-menu {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        border-bottom: 1px solid #e2e5ea;
        padding-bottom: 12px;
        margin-bottom: 16px;
    }
    .fba-menu-item {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 8px 14px;
        border-radius: 6px;
        font-size: .9rem;
        font-weight: 500;
        color: #1e3a5f;
        text-decoration: none;
        transition: background .15s ease, color .15s ease;
    }
    .fba-menu-item:hover { background: #f1f5f9; text-decoration: none; }
    .fba-menu-icone { font-size: 1.1rem; line-height: 1; }
</style>

<section class="card">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
        <div>
            <h1 style="margin-bottom:4px;">Federação</h1>
            <p class="muted" style="margin:0;">
                Área institucional da Federação Baiana de Arco e Flecha.
            </p>
        </div>
        <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
    </div>
</section>

<section class="card">
    <?php if (!empty($menu)): ?>
        <nav class="fba-menu" aria-label="Menu da Federação">
            <?php foreach ($menu as $item): ?>
                <a href="<?= htmlspecialchars($item['pagina'], ENT_QUOTES, 'UTF-8') ?>" class="fba-menu-item">
                    <span class="fba-menu-icone" aria-hidden="true"><?= htmlspecialchars($item['icone'], ENT_QUOTES, 'UTF-8') ?></span>
                    <?= htmlspecialchars($item['rotulo'], ENT_QUOTES, 'UTF-8') ?>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <h2 style="margin-top:0;">Documentações da Federação</h2>
    <p class="muted">
        Estatuto, regulamentos, atas de reunião e demais documentos públicos
        publicados pela diretoria da federação.
    </p>

    <div class="alert alert-warning" role="alert">
        <strong>A implementar.</strong> Em breve esta área exibirá todas as documentações publicadas.
    </div>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';