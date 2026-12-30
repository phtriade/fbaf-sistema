<?php
// =========================================================================
// /cad/usuario_doc.php — Documentos do filiado (placeholder)
//
// Acesso: filiado, competidor ou diretoria (Visitante é redirecionado).
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';

inicia_sessao();
exigir_usuario();

if (eh_visitante()) {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'A área de Documentos é restrita a filiados.'];
    header('Location: /cad/usuario_index.php', true, 303);
    exit;
}

$pageTitle = 'Documentos — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card" style="max-width:560px; margin:0 auto; text-align:center;">
    <h1>Documentos</h1>
    <p class="muted">A implementar.</p>
    <p style="margin-top:20px;">
        <a href="/cad/usuario_index.php" class="btn btn-secondary">Sair</a>
    </p>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';