<?php
// =========================================================================
// /lay/menu_federacao.php — Título e submenu das páginas site_fed_*
// Espera $fedAtivo: 'dirigentes' | 'filiados' | 'doc' | 'conv'
// =========================================================================
declare(strict_types=1);

$fedOpcoes = [
    'dirigentes' => 'Dirigentes',
    'filiados'   => 'Filiados',
    'doc'        => 'Documentos',
    'conv'       => 'Convênios',
];
?>
<section class="card fed-bloco fed-topo">
    <h1>Federação</h1>
</section>

<nav class="fed-bloco fed-menu" aria-label="Federação">
    <?php foreach ($fedOpcoes as $chave => $rotulo): ?>
        <a href="/site_fed_<?= $chave ?>.php"<?= ($fedAtivo ?? '') === $chave ? ' class="ativo" aria-current="page"' : '' ?>><?= $rotulo ?></a>
    <?php endforeach; ?>
</nav>
