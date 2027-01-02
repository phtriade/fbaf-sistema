<?php
// ============================================================
// /lay/cabecalho.php — Cabeçalho do ambiente do SISTEMA
// (cad, evt, fin, adm): logo + Configurar + Sair.
// Sem login, volta para a página inicial.
// ============================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';

inicia_sessao();

if (!usuario_logado()) {
    header('Location: /index.php', true, 303);
    exit;
}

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

$layConfigurar = usuario_tipo() === 'clube' ? '/cad/clube_perfil.php' : '/cad/usuario_perfil.php';

// CSS do módulo (cad, evt, fin, adm) carregado pela pasta da página em execução
$layModulo   = basename(dirname($_SERVER['SCRIPT_NAME'] ?? ''));
$layCssExtra = $layCssExtra ?? [];
if (in_array($layModulo, ['cad', 'evt', 'fin', 'adm'], true)
    && is_file(__DIR__ . '/layout_' . $layModulo . '.css')) {
    $layCssExtra = array_unique(array_merge(['layout_' . $layModulo], $layCssExtra));
}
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
            <a class="site-brand" href="/index.php">
                <span class="site-brand-mark" aria-hidden="true">
                    <img src="/img/logo-fbaf-pqno.png" alt="FBAF">
                </span>
                <span class="site-brand-text">
                    <strong>FBAF</strong>
                    <small>Federação Baiana de Arco e Flecha</small>
                </span>
            </a>

            <nav class="site-nav-publico" aria-label="Navegação do sistema">
                <a href="<?= $layConfigurar ?>" class="sair-btn">⚙️ Configurar</a>
                <a href="/cad/logout.php" class="sair-btn">Sair</a>
            </nav>
        </div>
    </header>

    <main class="site-main">