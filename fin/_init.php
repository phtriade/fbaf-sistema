<?php
// =========================================================================
// /fin/_init.php — Bootstrap do módulo financeiro
//
// Incluir no topo de TODAS as páginas de /fin:
//   require_once __DIR__ . '/_init.php';
//
// Gate do módulo:
//   - Exige login como USUÁRIO (clube → 403)
//   - NÃO exige acessFiliado != Visitante (página painel.php e download
//     de balanços ficam abertos a qualquer filiado logado)
//   - O bloqueio por "Visitante" fica em cada página que precisar
//     (ex.: movimentacao.php, previsao.php), não no gate do módulo
//
// Menu financeiro (fin_menu_opcoes()):
//   - Painel                (todos)
//   - Balanço Anual         (todos)
//   - Movimentação          (Conselho, Financa)
//   - Patrimônio            (Conselho, Financa)
//   - Contestações          (Conselho, Financa)
//   - Regime de Custas      (Financa)
//   - Previsão Orçamentária (Presidencia, Financa)
//
// CSS do módulo: /lay/layout_fin.css (auto-loaded por /lay/rodape.php)
// JS  do módulo: /lay/layout_fin.js  (auto-loaded por /lay/rodape.php)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';

inicia_sessao();

// -------------------------------------------------------------------------
// Gate de acesso ao módulo financeiro (login obrigatório, clube bloqueado)
// -------------------------------------------------------------------------
if (!usuario_logado()) {
    header('Location: /cad/login.php', true, 303);
    exit;
}
if (usuario_tipo() !== 'usuario') {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    exit('Acesso negado. O módulo financeiro é restrito a filiados.');
}

// -------------------------------------------------------------------------
// Helpers de diretoria / menu / permissão
// -------------------------------------------------------------------------

function fin_opcao_dir_atual(): string
{
    return opcao_diretoria_atual() ?? 'Não';
}

/**
 * Itens do menu financeiro conforme a opção de diretoria do usuário logado.
 *
 * "Painel" e "Balanço Anual" aparecem para todos (qualquer diretoria / filiado).
 * "Regime de Custas" aparece só para Financa, antes de "Previsão Orçamentária".
 *
 * @return array<int,array{rotulo:string,pagina:string,icone:string}>
 */
function fin_menu_opcoes(): array
{
    $opcaoDir = fin_opcao_dir_atual();

    $opcoes = [
        ['rotulo' => 'Painel', 'pagina' => '/fin/painel.php', 'icone' => '🏠'],
    ];

    $opcoes[] = ['rotulo' => 'Balanço Anual', 'pagina' => '/fin/balanco.php', 'icone' => '📊'];

    // Conselho / Financa
    if (in_array($opcaoDir, ['Conselho', 'Financa'], true)) {
        $opcoes[] = ['rotulo' => 'Movimentação', 'pagina' => '/fin/movimentacao.php', 'icone' => '💸'];
        $opcoes[] = ['rotulo' => 'Patrimônio',   'pagina' => '/fin/patrimonio.php',   'icone' => '🏛️'];
        $opcoes[] = ['rotulo' => 'Contestações', 'pagina' => '/fin/contestacao.php',  'icone' => '⚖️'];
    }

    // Presidencia / Financa
    if (in_array($opcaoDir, ['Presidencia', 'Financa'], true)) {
        // Regime de Custas — só para Financa (antes de Previsão)
        if ($opcaoDir === 'Financa') {
            $opcoes[] = ['rotulo' => 'Regime de Custas', 'pagina' => '/fin/custas.php', 'icone' => '💵'];
        }
        $opcoes[] = ['rotulo' => 'Previsão Orçamentária', 'pagina' => '/fin/previsao.php', 'icone' => '📈'];
    }

    return $opcoes;
}

/**
 * Mapa de permissões: chave da página → quem pode ver / editar.
 *
 * Chaves especiais:
 *   - "balanco"        → ver relatório (leitura) + baixar (todos) / editar = gerar PDF
 *   - "balanco_gerar"  → gerar relatório/PDF (Presidencia ou Financa)
 *   - "balanco_fechar" → fechar/reabrir ano (Financa)
 *   - "previsao"       → acessar a tela previsao.php (Presidencia ou Financa)
 *   - "custas"         → acessar a tela custas.php (Financa)
 *   - "categoria"      → gestão de classificações (Financa)
 *
 * O painel não tem chave — é sempre acessível para qualquer filiado logado.
 */
function fin_permissoes(): array
{
    return [
        'balanco' => [
            'ver'    => ['Não', 'Tecnica', 'Admin', 'Conselho', 'Presidencia', 'Financa'],
            'editar' => ['Presidencia', 'Financa'],   // gerar relatório / PDF
        ],
        'balanco_gerar' => [
            'ver'    => ['Presidencia', 'Financa'],
            'editar' => ['Presidencia', 'Financa'],
        ],
        'balanco_fechar' => [
            'ver'    => ['Financa'],
            'editar' => ['Financa'],
        ],
        'movimentacao' => [
            'ver'    => ['Conselho', 'Financa'],
            'editar' => ['Financa'],
        ],
        'patrimonio' => [
            'ver'    => ['Conselho', 'Financa'],
            'editar' => ['Financa'],
        ],
        'contestacao' => [
            'ver'    => ['Conselho', 'Financa'],
            'editar' => ['Conselho', 'Financa'],
        ],
        'previsao' => [
            'ver'    => ['Presidencia', 'Financa'],
            'editar' => ['Presidencia', 'Financa'],
        ],
        'custas' => [
            'ver'    => ['Financa'],
            'editar' => ['Financa'],
        ],
        'categoria' => [
            'ver'    => ['Financa'],
            'editar' => ['Financa'],
        ],
    ];
}

function fin_pode(string $chave, string $acao = 'ver'): bool
{
    $perm = fin_permissoes();
    if (!isset($perm[$chave][$acao])) {
        return false;
    }
    return in_array(fin_opcao_dir_atual(), $perm[$chave][$acao], true);
}

function fin_exigir(string $chave, string $acao = 'ver'): void
{
    if (!fin_pode($chave, $acao)) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        exit('Acesso negado.');
    }
}

/**
 * Exige que o usuário logado seja de uma das diretorias informadas.
 * @param string[] $opcoes
 */
function fin_exigir_diretoria(array $opcoes): void
{
    if (!in_array(fin_opcao_dir_atual(), $opcoes, true)) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        exit('Acesso negado.');
    }
}

/**
 * Renderiza o menu horizontal do módulo (usar dentro do card principal).
 *
 * @param string $atual URL da página atual para destacar o item
 */
function fin_render_menu(string $atual = ''): void
{
    $menu = fin_menu_opcoes();
    ?>
    <nav class="fin-menu" aria-label="Menu financeiro">
        <?php foreach ($menu as $item):
            $active = ($item['pagina'] === $atual) ? ' active' : '';
        ?>
            <a href="<?= htmlspecialchars($item['pagina'], ENT_QUOTES, 'UTF-8') ?>"
               class="fin-menu-item<?= $active ?>">
                <span class="fin-menu-icone" aria-hidden="true"><?= htmlspecialchars($item['icone'], ENT_QUOTES, 'UTF-8') ?></span>
                <?= htmlspecialchars($item['rotulo'], ENT_QUOTES, 'UTF-8') ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php
}

// -------------------------------------------------------------------------
// Indicadores financeiros (ano atual) — mantidos para compatibilidade
// -------------------------------------------------------------------------

function fin_calcular_indicadores(int $ano): array
{
    $res = [
        'ano'         => $ano,
        'arrecadacao' => 0.0,
        'despesas'    => 0.0,
        'saldo'       => 0.0,
        'tem_dados'   => false,
    ];
    try {
        $stmt = db()->prepare(
            'SELECT c.sentido, SUM(m.valor) AS total
               FROM fin_movimento m
               JOIN fin_classificacao c ON c.ID = m.idClass
              WHERE YEAR(m.dt) = :ano
              GROUP BY c.sentido'
        );
        $stmt->execute([':ano' => $ano]);
        while ($row = $stmt->fetch()) {
            $res['tem_dados'] = true;
            if ($row['sentido'] === 'entrada') {
                $res['arrecadacao'] = (float) $row['total'];
            } elseif ($row['sentido'] === 'despesa') {
                $res['despesas'] = (float) $row['total'];
            }
        }
    } catch (PDOException $e) {
        app_log('[fin::fin_calcular_indicadores] ' . $e->getMessage(), 'ERRO');
    }
    $res['saldo'] = $res['arrecadacao'] - $res['despesas'];
    return $res;
}

function fin_dados_grafico(int $ano): array
{
    $labels  = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
    $entrada = array_fill(0, 12, 0.0);
    $despesa = array_fill(0, 12, 0.0);

    try {
        $stmt = db()->prepare(
            'SELECT MONTH(m.dt) AS mes, c.sentido, SUM(m.valor) AS total
               FROM fin_movimento m
               JOIN fin_classificacao c ON c.ID = m.idClass
              WHERE YEAR(m.dt) = :ano
              GROUP BY mes, c.sentido'
        );
        $stmt->execute([':ano' => $ano]);
        while ($row = $stmt->fetch()) {
            $m = ((int) $row['mes']) - 1;
            if ($m < 0 || $m > 11) continue;
            if ($row['sentido'] === 'entrada') {
                $entrada[$m] = (float) $row['total'];
            } elseif ($row['sentido'] === 'despesa') {
                $despesa[$m] = (float) $row['total'];
            }
        }
    } catch (PDOException $e) {
        app_log('[fin::fin_dados_grafico] ' . $e->getMessage(), 'ERRO');
    }

    $saldo = [];
    for ($i = 0; $i < 12; $i++) {
        $saldo[$i] = $entrada[$i] - $despesa[$i];
    }

    return ['labels' => $labels, 'entrada' => $entrada, 'despesa' => $despesa, 'saldo' => $saldo];
}