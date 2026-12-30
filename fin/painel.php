<?php
// =========================================================================
// /fin/painel.php — Painel financeiro (página inicial do módulo)
//
// - Botão "Voltar" no topo → /cad/usuario_index.php (visível a todos)
// - Acessível a QUALQUER usuário logado (gate do _init.php já exige login)
// - Seletor de ano via combo (?ano=YYYY)
// - Gráfico 1: evolução acumulada (entradas, despesas, saldo) — 3 categorias
// - Gráfico 2: Previsão vs Realizado por item — visível a TODOS os logados
//   (apenas o LINK "Editar previsão" é restrito a Presidência/Finança)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_movimento.php';
require_once __DIR__ . '/fn_previsao.php';

const FIN_CATEGORIAS_MOV_NORMAL = ['CONTA CORRENTE', 'CRÉDITOS RECEBIDOS', 'DÍVIDA ATIVA'];

$anoAtual = (int) date('Y');
$anoParam = $_GET['ano'] ?? '';
if (!ctype_digit((string) $anoParam)) {
    $anoSel = $anoAtual;
} else {
    $anoSel = (int) $anoParam;
    if ($anoSel < 2000 || $anoSel > 2100) $anoSel = $anoAtual;
}

// -------------------------------------------------------------------------
// Helpers locais
// -------------------------------------------------------------------------

function _painel_indicadores(int $ano, array $cats): array
{
    $res = ['ano' => $ano, 'arrecadacao' => 0.0, 'despesas' => 0.0, 'saldo' => 0.0, 'tem_dados' => false];
    try {
        $phs = []; $params = [':ano' => $ano];
        foreach ($cats as $i => $c) { $k = ':c' . $i; $phs[] = $k; $params[$k] = $c; }
        $in = implode(',', $phs);

        $sql = "SELECT c.sentido, SUM(m.valor) AS total
                  FROM fin_movimento m
                  JOIN fin_classificacao c ON c.ID = m.idClass
                 WHERE YEAR(m.dt) = :ano
                   AND UPPER(c.categoria) IN ($in)
                 GROUP BY c.sentido";
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        while ($row = $stmt->fetch()) {
            $res['tem_dados'] = true;
            if ($row['sentido'] === 'entrada') $res['arrecadacao'] = (float) $row['total'];
            elseif ($row['sentido'] === 'despesa') $res['despesas'] = (float) $row['total'];
        }
    } catch (PDOException $e) {
        app_log('[painel::_painel_indicadores] ' . $e->getMessage(), 'ERRO');
    }
    $res['saldo'] = $res['arrecadacao'] - $res['despesas'];
    return $res;
}

function _painel_grafico(int $ano, array $cats): array
{
    $labels  = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
    $mensalE = array_fill(0, 12, 0.0);
    $mensalD = array_fill(0, 12, 0.0);

    try {
        $phs = []; $params = [':ano' => $ano];
        foreach ($cats as $i => $c) { $k = ':c' . $i; $phs[] = $k; $params[$k] = $c; }
        $in = implode(',', $phs);

        $sql = "SELECT MONTH(m.dt) AS mes, c.sentido, SUM(m.valor) AS total
                  FROM fin_movimento m
                  JOIN fin_classificacao c ON c.ID = m.idClass
                 WHERE YEAR(m.dt) = :ano
                   AND UPPER(c.categoria) IN ($in)
                 GROUP BY mes, c.sentido";
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        while ($row = $stmt->fetch()) {
            $m = ((int) $row['mes']) - 1;
            if ($m < 0 || $m > 11) continue;
            if ($row['sentido'] === 'entrada') $mensalE[$m] = (float) $row['total'];
            elseif ($row['sentido'] === 'despesa') $mensalD[$m] = (float) $row['total'];
        }
    } catch (PDOException $e) {
        app_log('[painel::_painel_grafico] ' . $e->getMessage(), 'ERRO');
    }

    $acumE = []; $acumD = []; $acumS = [];
    $somaE = 0.0; $somaD = 0.0;
    for ($i = 0; $i < 12; $i++) {
        $somaE += $mensalE[$i];
        $somaD += $mensalD[$i];
        $acumE[$i] = round($somaE, 2);
        $acumD[$i] = round($somaD, 2);
        $acumS[$i] = round($somaE - $somaD, 2);
    }
    return ['labels' => $labels, 'entrada' => $acumE, 'despesa' => $acumD, 'saldo' => $acumS];
}

function _painel_prev_real_por_item(int $ano, array $cats): array
{
    $out = [
        'entrada' => ['labels' => [], 'previsto' => [], 'realizado' => [], 'diff_pct' => [], 'erro' => []],
        'despesa' => ['labels' => [], 'previsto' => [], 'realizado' => [], 'diff_pct' => [], 'erro' => []],
        'tem_previsao' => false,
    ];

    try {
        $phs = []; $params = [':ano' => $ano];
        foreach ($cats as $i => $c) { $k = ':c' . $i; $phs[] = $k; $params[$k] = $c; }
        $in = implode(',', $phs);

        $sqlPrev = "SELECT c.ID, c.item, c.sentido, COALESCE(p.valor, 0) AS previsto
                      FROM fin_classificacao c
                      LEFT JOIN fin_previsao p
                             ON p.idClass = c.ID AND p.ano = :ano
                     WHERE UPPER(c.categoria) IN ($in)";
        $stmt = db()->prepare($sqlPrev);
        $stmt->execute($params);

        $classInfo = [];
        while ($row = $stmt->fetch()) {
            $id = (int) $row['ID'];
            $classInfo[$id] = [
                'item'     => (string) $row['item'],
                'sentido'  => (string) $row['sentido'],
                'previsto' => (float) $row['previsto'],
            ];
        }

        $sqlReal = "SELECT idClass, SUM(valor) AS total
                      FROM fin_movimento
                     WHERE YEAR(dt) = :ano
                     GROUP BY idClass";
        $stmt2 = db()->prepare($sqlReal);
        $stmt2->execute([':ano' => $ano]);
        $realizado = [];
        while ($row = $stmt2->fetch()) {
            $realizado[(int) $row['idClass']] = (float) $row['total'];
        }

        foreach ($classInfo as $id => $info) {
            $sent = $info['sentido'];
            if ($sent !== 'entrada' && $sent !== 'despesa') continue;
            $prev = $info['previsto'];
            if ($prev <= 0) continue;

            $real    = $realizado[$id] ?? 0.0;
            $diff    = $real - $prev;
            $diffPct = ($prev > 0) ? round(($diff / $prev) * 100, 1) : 0.0;
            $erro    = abs($diffPct);

            $out[$sent]['labels'][]    = $info['item'];
            $out[$sent]['previsto'][]  = round($prev, 2);
            $out[$sent]['realizado'][] = round($real, 2);
            $out[$sent]['diff_pct'][]  = $diffPct;
            $out[$sent]['erro'][]      = $erro;
            $out['tem_previsao']       = true;
        }

        foreach (['entrada', 'despesa'] as $sent) {
            $d = &$out[$sent];
            $n = count($d['labels']);
            if ($n > 1) {
                $idx = range(0, $n - 1);
                usort($idx, static fn($a, $b) => $d['erro'][$b] <=> $d['erro'][$a]);
                foreach (['labels', 'previsto', 'realizado', 'diff_pct', 'erro'] as $k) {
                    $novo = [];
                    foreach ($idx as $i) $novo[] = $d[$k][$i];
                    $d[$k] = $novo;
                }
            }
            unset($d);
        }
    } catch (PDOException $e) {
        app_log('[painel::_painel_prev_real_por_item] ' . $e->getMessage(), 'ERRO');
    }

    return $out;
}

// -------------------------------------------------------------------------
// Dados para a view
// -------------------------------------------------------------------------
$anos     = anosMovimentoDisponiveis();
$ind      = _painel_indicadores($anoSel, FIN_CATEGORIAS_MOV_NORMAL);
$graf     = _painel_grafico($anoSel, FIN_CATEGORIAS_MOV_NORMAL);
$prevReal = _painel_prev_real_por_item($anoSel, FIN_CATEGORIAS_MOV_NORMAL);

$podeEditarPrevisao = fin_pode('previsao', 'editar');

$opcaoDir       = fin_opcao_dir_atual();
$opcaoDirRotulo = ($opcaoDir === 'Não') ? 'Sem diretoria' : $opcaoDir;

$pageTitle = 'Painel financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Painel Financeiro</h1>
            <p class="muted c-page-header__subtitle">
                Olá, <?= htmlspecialchars((string) usuario_nome(), ENT_QUOTES, 'UTF-8') ?>.
                Ano de referência: <strong><?= (int) $anoSel ?></strong>.
                Nível de diretoria: <strong><?= htmlspecialchars($opcaoDirRotulo, ENT_QUOTES, 'UTF-8') ?></strong>.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </div>
</section>

<section class="card">
    <?php fin_render_menu('/fin/painel.php'); ?>

    <?php if (!$ind['tem_dados']): ?>
        <div class="fin-aviso">
            Nenhuma movimentação registrada em <?= (int) $anoSel ?>
            nas categorias <strong>Conta Corrente</strong>, <strong>Créditos Recebidos</strong> e <strong>Dívida Ativa</strong>.
            Os indicadores abaixo estão zerados.
        </div>
    <?php endif; ?>

    <div class="u-flex u-flex-between u-flex-align-center u-gap-12 u-flex-wrap u-mb-8">
        <h2 class="u-m-0">Indicadores — <?= (int) $anoSel ?></h2>

        <form method="get" action="/fin/painel.php" class="u-flex u-gap-8 u-flex-align-center">
            <label for="f-ano" class="u-fs-md u-fw-600">Ano:</label>
            <select id="f-ano" name="ano" onchange="this.form.submit()" class="fin-ano-select">
                <?php foreach ($anos as $a): ?>
                    <option value="<?= (int) $a ?>" <?= ((int) $a === $anoSel) ? 'selected' : '' ?>>
                        <?= (int) $a ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="btn btn-sm">Ir</button></noscript>
        </form>
    </div>

    <p class="muted u-fs-sm2 u-mb-4">
        Considerando as categorias <strong>Conta Corrente</strong>, <strong>Créditos Recebidos</strong> e <strong>Dívida Ativa</strong>.
    </p>

    <div class="fin-indicadores">
        <div class="fin-ind-card">
            <div class="fin-ind-label">Saldo do ano</div>
            <div class="fin-ind-value <?= $ind['saldo'] > 0 ? 'fin-pos' : ($ind['saldo'] < 0 ? 'fin-neg' : '') ?>">
                R$ <?= number_format($ind['saldo'], 2, ',', '.') ?>
            </div>
            <div class="fin-ind-sub">Entradas − Despesas (<?= (int) $anoSel ?>)</div>
        </div>
        <div class="fin-ind-card">
            <div class="fin-ind-label">Entradas do ano</div>
            <div class="fin-ind-value fin-pos">
                R$ <?= number_format($ind['arrecadacao'], 2, ',', '.') ?>
            </div>
            <div class="fin-ind-sub">Total em <?= (int) $anoSel ?></div>
        </div>
        <div class="fin-ind-card">
            <div class="fin-ind-label">Despesas do ano</div>
            <div class="fin-ind-value fin-neg">
                R$ <?= number_format($ind['despesas'], 2, ',', '.') ?>
            </div>
            <div class="fin-ind-sub">Total em <?= (int) $anoSel ?></div>
        </div>
    </div>

    <div class="fin-grafico-wrap">
        <h2 class="u-mt-0">Evolução acumulada — <?= (int) $anoSel ?></h2>
        <p class="muted u-fs-sm2 u-mb-10">
            Valores acumulados mês a mês. O saldo é a diferença acumulada entre entradas e despesas até o mês.
            Passe o mouse sobre um ponto para ver os valores.
        </p>
        <div class="fin-grafico-canvas">
            <canvas id="fin-grafico-evolucao"></canvas>
        </div>
    </div>

    <div class="fin-orcamento">
        <h2>Previsão Orçamentária x Realizado — <?= (int) $anoSel ?></h2>

        <?php if (!$prevReal['tem_previsao']): ?>
            <p class="muted u-mb-10">
                Previsão orçamentária não cadastrada para <?= (int) $anoSel ?>
                (ou todos os itens têm previsão 0).
                <?php if ($podeEditarPrevisao): ?>
                    <a href="/fin/previsao.php?ano=<?= (int) $anoSel ?>">Definir previsão</a>
                <?php endif; ?>
            </p>
        <?php else: ?>
            <p class="prev-resumo">
                Itens com previsão maior que zero, ordenados do maior para o menor <strong>erro de previsão</strong>.
                Passe o mouse sobre uma barra para ver os valores e o % de diferença.
                <?php if ($podeEditarPrevisao): ?>
                    · <a href="/fin/previsao.php?ano=<?= (int) $anoSel ?>">Editar previsão</a>
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <div class="prev-graficos-wrap">
            <div class="prev-grafico-box prev-grafico-entrada">
                <div class="prev-grafico-titulo">Entradas</div>
                <?php if (empty($prevReal['entrada']['labels'])): ?>
                    <div class="prev-grafico-vazio">Sem itens de entrada com previsão cadastrada.</div>
                <?php else: ?>
                    <div class="prev-grafico-canvas">
                        <canvas id="fin-grafico-prev-entrada"></canvas>
                    </div>
                <?php endif; ?>
            </div>

            <div class="prev-grafico-box prev-grafico-despesa">
                <div class="prev-grafico-titulo">Despesas</div>
                <?php if (empty($prevReal['despesa']['labels'])): ?>
                    <div class="prev-grafico-vazio">Sem itens de despesa com previsão cadastrada.</div>
                <?php else: ?>
                    <div class="prev-grafico-canvas">
                        <canvas id="fin-grafico-prev-despesa"></canvas>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($prevReal['tem_previsao']): ?>
            <div class="prev-legenda-erro">
                <span><span class="swatch" style="background:#9ca3af;"></span>erro &lt; 10%</span>
                <span><span class="swatch" style="background:#f59e0b;"></span>erro 10–30%</span>
                <span><span class="swatch" style="background:#dc2626;"></span>erro &gt; 30%</span>
                <span class="muted" style="margin-left:auto;">Barras mais escuras = maior erro percentual</span>
            </div>
        <?php endif; ?>
    </div>
</section>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
window.FIN_GRAFICO   = <?= json_encode($graf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.FIN_PREV_REAL = <?= json_encode($prevReal, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<?php
require_once __DIR__ . '/../lay/rodape.php';