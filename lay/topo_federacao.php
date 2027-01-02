<?php
// =========================================================================
// /lay/topo_federacao.php — Topo padrão da área "Federação" (usuário logado)
//
// Bloco 1: título + voltar      Bloco 2: submenu (e botões da seção)
// Para criar botões novos, altere somente fed_menu().
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/fn_acesso.php';

/** grupo => botão principal, quem vê e os botões da seção. */
function fed_menu(): array
{
    $dir      = opcao_diretoria_atual() ?? 'Não';
    $fiscal   = in_array($dir, ['Conselho', 'Financa'], true);
    $previsao = in_array($dir, ['Presidencia', 'Financa'], true);
    $financa  = $dir === 'Financa';

    // cada item: [rótulo, ícone, página, visível?]
    return [
        'painel' => ['botao' => ['Painel', '🏠', '/fin/painel.php', true], 'itens' => [
            ['Painel', '🏠', '/fin/painel.php', true],
            ['Balanço Anual', '📊', '/fin/balanco.php', true],
            ['Previsão Orçamentária', '📈', '/fin/previsao.php', $previsao],
        ]],
        'prestacao' => ['botao' => ['Prestação de Contas', '📸', '/fin/prestacao.php', true], 'itens' => []],
        'financas' => ['botao' => ['Finanças', '💰', '/fin/financas.php', $fiscal], 'itens' => [
            ['Movimentação', '💸', '/fin/movimentacao.php', $fiscal],
            ['Patrimônio', '🏛️', '/fin/patrimonio.php', $fiscal],
            ['Contestações', '⚖️', '/fin/contestacao.php', $fiscal],
            ['Regime de Custas', '💵', '/fin/custas.php', $financa],
        ]],
        'dividas' => ['botao' => ['Dívidas e Multas', '🧾', '/fin/divida.php', $financa], 'itens' => [
            ['Registrar Dívida', '🧾', '/fin/divida.php', $financa],
            ['Aplicar Multa', '⚠️', '/fin/multa.php', $financa],
        ]],
        'eventos' => ['botao' => ['Eventos', '📅', '/evt/evento.php', in_array($dir, ['Presidencia', 'Tecnica'], true)], 'itens' => []],
        'avisos'  => ['botao' => ['Avisos', '📢', '/cad/usuario_avisos.php', tem_acesso_diretoria()], 'itens' => []],
        'cargos'  => ['botao' => ['Cargos', '🎖️', '/cad/diretoria_cargos.php', $dir === 'Presidencia' || is_master()], 'itens' => []],
    ];
}

/**
 * Imprime os dois blocos do topo.
 *
 * @param string $grupo  chave de fed_menu() a destacar ('' = nenhuma)
 * @param string $atual  botão da seção a destacar
 * @param string $voltar página anterior
 */
function fed_topo(string $grupo, string $atual, string $voltar): void
{
    $h    = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $menu = fed_menu();

    $links = static function (array $itens, string $ativo) use ($h): void {
        foreach ($itens as [$rotulo, $icone, $pagina, $visivel]) {
            if (!$visivel) continue;
            echo '<a href="' . $h($pagina) . '" class="fed-botao' . ($pagina === $ativo ? ' ativo' : '') . '">'
               . '<span aria-hidden="true">' . $h($icone) . '</span> ' . $h($rotulo) . '</a>';
        }
    };

    $css = __DIR__ . '/layout_federacao.css';
    ?>
    <link rel="stylesheet" href="/lay/layout_federacao.css?v=<?= (int) @filemtime($css) ?>">

    <section class="card fed-titulo">
        <div>
            <h1>Federação</h1>
            <p class="muted">Área institucional da Federação Baiana de Arco e Flecha.</p>
        </div>
        <a href="<?= $h($voltar) ?>" class="btn btn-secondary btn-sm">← Voltar</a>
    </section>

    <section class="card fed-submenu">
        <nav class="fed-linha" aria-label="Menu da Federação">
            <?php $links(array_column($menu, 'botao'), $menu[$grupo]['botao'][2] ?? ''); ?>
        </nav>
        <?php if (!empty($menu[$grupo]['itens'])): ?>
            <nav class="fed-linha fed-secao" aria-label="<?= $h($menu[$grupo]['botao'][0]) ?>">
                <?php $links($menu[$grupo]['itens'], $atual); ?>
            </nav>
        <?php endif; ?>
    </section>
    <?php
}
