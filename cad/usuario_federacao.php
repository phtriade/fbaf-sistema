<?php
// =========================================================================
// /cad/usuario_federacao.php — Hub da Federação
//
// - Acessível a qualquer usuário logado (exigir_usuario)
// - Topo padrão com o submenu (ver /lay/topo_federacao.php)
// - Conteúdo default: documentações públicas da federação (a implementar)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';

inicia_sessao();
exigir_usuario();

$pageTitle = 'Federação — FBAF';
$activeNav = 'inicio';
require_once __DIR__ . '/../lay/cabecalho.php';
require_once __DIR__ . '/../lay/topo_federacao.php';
fed_topo('', '', '/cad/usuario_index.php');
?>

<section class="card">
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