<?php
// =========================================================================
// /index.php — Página Inicial Pública
// Federação Baiana de Arco e Flecha - FBAF
// Colaboradores:
// - Paulo Henrique Merlino
// Criado em: 01/01/2027
// Versão: 1.0.0
// github: https://github.com/phtriade/fbaf-sistema
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';

inicia_sessao();

$pageTitle = 'FBAF — Federação Baiana de Arco e Flecha';
$activeNav = 'inicio';
require_once __DIR__ . '/lay/cabecalho.php';
?>

<section class="card" style="max-width:600px; margin:0 auto;">
    <h1>Bem-vindo à FBAF</h1>
    <p class="muted">
        Em breve, informações públicas da Federação Baiana de Arco e Flecha.
    </p>
</section>

<?php
require_once __DIR__ . '/lay/rodape.php';
