<?php
// ============================================================
// /lay/cabecalho.php — Cabeçalho padrão do site
//
// CSS base + componentes: /lay/layout.css
// CSS específico de módulo: via $layCssExtra (antes do require)
// JS do menu: /lay/layout_cabecalho.js (carregado no rodape.php)
// JS global:  /lay/layout.js            (carregado no rodape.php)
// ============================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';

inicia_sessao();

if (!function_exists('lay_asset_url')) {
    function lay_asset_url(string $arquivo): string
    {
        $path = __DIR__ . '/' . $arquivo;
        $v = @filemtime($path);
        if ($v === false) {
            if (function_exists('app_log')) {
                app_log("[lay_asset_url] Arquivo não encontrado: $arquivo", 'ERRO');
            }
            $v = 1;
        }
        return '/lay/' . $arquivo . '?v=' . $v;
    }
}

$pageTitle = $pageTitle ?? 'Federação Baiana de Arco e Flecha';
$activeNav = $activeNav ?? 'inicio';

$logado = usuario_logado();

$menuPublico = [
    ['rotulo' => 'Federação',    'pagina' => '/site_federacao.php'],
    ['rotulo' => 'Clubes',       'pagina' => '/site_clube.php'],
    ['rotulo' => 'Torneios',     'pagina' => '/site_torneios.php'],
    ['rotulo' => 'Ranqueamento', 'pagina' => '/site_rank.php'],
    ['rotulo' => 'Recordes',     'pagina' => '/site_recorde.php'],
];

// CSS do módulo (cad, evt, fin, adm) carregado pela pasta da página em execução
$layModulo   = basename(dirname($_SERVER['SCRIPT_NAME'] ?? ''));
$layCssExtra = $layCssExtra ?? [];
if (in_array($layModulo, ['cad', 'evt', 'fin', 'adm'], true)
    && is_file(__DIR__ . '/layout_' . $layModulo . '.css')) {
    $layCssExtra = array_unique(array_merge(['layout_' . $layModulo], $layCssExtra));
}
$uriAtual = $_SERVER['REQUEST_URI'] ?? '';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>

    <!-- Base + componentes genéricos -->
    <link rel="stylesheet" href="<?= htmlspecialchars(lay_asset_url('layout.css'), ENT_QUOTES, 'UTF-8') ?>">

    <!-- CSS específico de módulo (opcional, via $layCssExtra) -->
    <?php foreach ($layCssExtra as $css): ?>
        <link rel="stylesheet" href="<?= htmlspecialchars(lay_asset_url($css . '.css'), ENT_QUOTES, 'UTF-8') ?>">
    <?php endforeach; ?>
</head>
<body>
<div class="site-wrap">

    <header class="site-header">
        <div class="site-header-inner">
            <a class="site-brand" href="/">
                <span class="site-brand-mark" aria-hidden="true">
                    <img src="/img/logo-fbaf-pqno.png" alt="FBAF">
                </span>
                <span class="site-brand-text">
                    <strong>FBAF</strong>
                    <small>Federação Baiana de Arco e Flecha</small>
                </span>
            </a>

            <nav class="site-nav-publico" aria-label="Navegação principal">
                <?php if ($logado): ?>
                    <?php if (usuario_tipo() === 'usuario'): ?>
                        <a href="/cad/usuario_perfil.php" class="sair-btn">⚙️ Configurar</a>
                    <?php endif; ?>
                    <a href="/cad/logout.php" class="sair-btn">Sair</a>
                <?php else: ?>
                    <button type="button"
                            class="menu-btn"
                            onclick="toggleMenuPublico(event)"
                            aria-haspopup="true"
                            aria-expanded="false"
                            aria-controls="menu-dropdown-publico"
                            id="btn-menu-publico">
                        <span class="hamb" aria-hidden="true"></span>
                        MENU
                    </button>
                    <a href="/cad/login.php" class="entrar-btn">Entrar</a>
                <?php endif; ?>
            </nav>
        </div>

        <?php if (!$logado): ?>
            <div class="menu-dropdown" id="menu-dropdown-publico" role="menu">
                <div class="menu-dropdown-inner">
                    <?php foreach ($menuPublico as $item):
                        $isAtiva = (strpos($uriAtual, $item['pagina']) !== false);
                    ?>
                        <a href="<?= htmlspecialchars($item['pagina'], ENT_QUOTES, 'UTF-8') ?>"
                           role="menuitem"
                           class="<?= $isAtiva ? 'active' : '' ?>">
                            <?= htmlspecialchars($item['rotulo'], ENT_QUOTES, 'UTF-8') ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </header>

    <main class="site-main">