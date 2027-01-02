<?php
// =========================================================================
// /cad/logout.php — Encerra sessão e volta para o index
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_log.php';

inicia_sessao();

// Captura dados ANTES de destruir a sessão (para log e mensagem)
$nomeLogado = usuario_nome();
$tipo       = usuario_tipo();
$idLogado   = usuario_id();

// Log de saída (só se havia alguém logado; falha silenciosa não impede o logout)
if ($idLogado !== null) {
    $idUsuario = ($tipo === 'usuario') ? $idLogado : null;
    $idClube   = ($tipo === 'clube')   ? $idLogado : null;
    @gravaLog($idUsuario, $idClube, 'LOGOUT', 'Logout');
}

// Encerra a sessão (limpa $_SESSION, expira cookie, session_destroy)
sessao_encerrar();

// Redireciona após 1s
header('Refresh: 1; url=/');

$pageTitle = 'Saindo — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho_pub.php';
?>

<section class="card c-container c-container--xs c-container--center">
    <h1>Saindo...</h1>
    <p>Retornando à página inicial.</p>
    <?php if ($nomeLogado !== null && $nomeLogado !== ''): ?>
        <p class="muted">Até logo, <?= htmlspecialchars($nomeLogado, ENT_QUOTES, 'UTF-8') ?>.</p>
    <?php endif; ?>
    <p class="u-mt-20">
        <a href="/" class="btn">Ir agora</a>
    </p>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';