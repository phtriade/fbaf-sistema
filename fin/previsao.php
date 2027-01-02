<?php
// =========================================================================
// /fin/previsao.php — Previsão Orçamentária
//
// Acesso: Presidencia ou Financa (fin_exigir('previsao','ver'))
//
// Funcionalidade:
//   - Seleciona ano (primeira opção do form)
//   - Lista classificações das categorias:
//       CONTA CORRENTE, CRÉDITOS RECEBIDOS, DÍVIDA ATIVA
//   - Colunas: item | realizado (ano) | previsão (editável)
//   - Itens separados por sentido (cor verde/vermelha)
//   - Botões no topo: Salvar (grava o que foi digitado) e Limpar (restaura)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_movimento.php';
require_once __DIR__ . '/fn_categoria.php';
require_once __DIR__ . '/fn_previsao.php';
require_once __DIR__ . '/../sys/fn_log.php';

fin_exigir('previsao', 'ver');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$podeEditar = fin_pode('previsao', 'editar');

// -------------------------------------------------------------------------
// Ano selecionado (default: atual)
// -------------------------------------------------------------------------
$anoAtual = (int) date('Y');
$anoParam = $_GET['ano'] ?? ($_POST['ano'] ?? '');
if (!ctype_digit((string) $anoParam)) {
    $anoSel = $anoAtual;
} else {
    $anoSel = (int) $anoParam;
    if ($anoSel < 2000 || $anoSel > 2100) $anoSel = $anoAtual;
}

// -------------------------------------------------------------------------
// Lista de classificações a exibir
// -------------------------------------------------------------------------
$catsPermitidas = ['CONTA CORRENTE', 'CRÉDITOS RECEBIDOS', 'DÍVIDA ATIVA'];
$classifs       = listaClassificacoesMovNormal();

// Agrupa por sentido para renderizar
$grupos = ['entrada' => [], 'despesa' => []];
foreach ($classifs as $c) {
    $s = $c['sentido'] ?? '';
    if ($s === 'entrada' || $s === 'despesa') {
        $grupos[$s][] = $c;
    }
}

// -------------------------------------------------------------------------
// Realizado (somatório das movimentações do ano) por classificação
// -------------------------------------------------------------------------

/**
 * Retorna [idClass => soma no ano].
 * @return array<int,float>
 */
function _prev_realizado_por_class(int $ano): array
{
    $out = [];
    try {
        $stmt = db()->prepare(
            'SELECT idClass, SUM(valor) AS total
               FROM fin_movimento
              WHERE YEAR(dt) = :a
              GROUP BY idClass'
        );
        $stmt->execute([':a' => $ano]);
        while ($row = $stmt->fetch()) {
            $out[(int) $row['idClass']] = (float) $row['total'];
        }
    } catch (PDOException $e) {
        app_log('[previsao::_prev_realizado_por_class] ' . $e->getMessage(), 'ERRO');
    }
    return $out;
}

// -------------------------------------------------------------------------
// POST handlers
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/previsao.php?ano=' . $anoSel, true, 303);
        exit;
    }

    if (!$podeEditar) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sem permissão para alterar a previsão.'];
        header('Location: /fin/previsao.php?ano=' . $anoSel, true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    // -------- Salvar previsões do ano --------
    if ($action === 'salvar') {
        $valores = $_POST['prev'] ?? [];   // prev[ID] = '123,45'
        if (!is_array($valores) || empty($valores)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Nada para salvar.'];
            header('Location: /fin/previsao.php?ano=' . $anoSel, true, 303);
            exit;
        }

        // Carrega IDs válidos (só classificações das 3 categorias — defesa extra)
        $idsPermitidos = [];
        foreach ($classifs as $c) $idsPermitidos[(int) $c['ID']] = true;

        $okCount  = 0;
        $errCount = 0;
        $detalhes = [];

        try {
            $pdo = db();
            $pdo->beginTransaction();

            foreach ($valores as $idClassStr => $valorStr) {
                $idClass = (int) $idClassStr;
                if (!isset($idsPermitidos[$idClass])) {
                    $errCount++;
                    continue;
                }
                $valorStr = trim((string) $valorStr);
                if ($valorStr === '') {
                    // Vazio = apagar a previsão
                    apagaPrevisao($anoSel, $idClass);
                    continue;
                }
                // Normaliza número (aceita 1000,00 / 1000.00 / 1.000,00)
                $v = preg_replace('/[^\d,.\-]/', '', $valorStr);
                if (strpos($v, ',') !== false && strpos($v, '.') !== false) {
                    $v = str_replace('.', '', $v);
                    $v = str_replace(',', '.', $v);
                } elseif (strpos($v, ',') !== false) {
                    $v = str_replace(',', '.', $v);
                }
                if (!is_numeric($v) || (float) $v < 0) {
                    $errCount++;
                    $detalhes[] = 'ID ' . $idClass . ': valor inválido';
                    continue;
                }
                $valor = (float) $v;
                if ($valor > 9999999999.99) {
                    $errCount++;
                    $detalhes[] = 'ID ' . $idClass . ': valor acima do limite';
                    continue;
                }

                if (gravaPrevisao($anoSel, $idClass, $valor)) {
                    $okCount++;
                } else {
                    $errCount++;
                    $detalhes[] = 'ID ' . $idClass . ': falha ao gravar';
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            app_log('[previsao::salvar] ' . $e->getMessage(), 'ERRO');
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Erro ao salvar a previsão.'];
            header('Location: /fin/previsao.php?ano=' . $anoSel, true, 303);
            exit;
        }

        $msg = "$okCount previsão(ões) salva(s).";
        if ($errCount > 0) {
            $msg .= " $errCount inválida(s)";
            if (!empty($detalhes)) {
                $msg .= ': ' . implode('; ', array_slice($detalhes, 0, 3))
                        . (count($detalhes) > 3 ? '…' : '');
            }
        }
        $_SESSION['flash'] = ['tipo' => $errCount > 0 ? 'warning' : 'success', 'texto' => $msg];
        @gravaLog(usuario_id(), null, 'PREV_SET', "Salvou $okCount previsão(ões) para $anoSel");
        header('Location: /fin/previsao.php?ano=' . $anoSel, true, 303);
        exit;
    }

    // -------- Limpar todas as previsões do ano --------
    if ($action === 'limpar') {
        if (apagaPrevisoesAno($anoSel)) {
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Previsões de $anoSel foram limpas."];
            @gravaLog(usuario_id(), null, 'PREV_CLR', "Limpou previsões de $anoSel");
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível limpar as previsões.'];
        }
        header('Location: /fin/previsao.php?ano=' . $anoSel, true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/previsao.php?ano=' . $anoSel, true, 303);
    exit;
}

// -------------------------------------------------------------------------
// Dados para a view
// -------------------------------------------------------------------------
$anos          = anosMovimentoDisponiveis();
$prevMap       = mapaPrevisoesAno($anoSel);          // [idClass => valor previsto]
$realizadoMap  = _prev_realizado_por_class($anoSel); // [idClass => soma realizado]

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Totais de conferência (por sentido)
$totalPrev = ['entrada' => 0.0, 'despesa' => 0.0];
$totalReal = ['entrada' => 0.0, 'despesa' => 0.0];
foreach ($grupos as $sent => $itens) {
    foreach ($itens as $c) {
        $id = (int) $c['ID'];
        $totalPrev[$sent] += $prevMap[$id]     ?? 0.0;
        $totalReal[$sent] += $realizadoMap[$id] ?? 0.0;
    }
}
$saldoPrev = $totalPrev['entrada'] - $totalPrev['despesa'];
$saldoReal = $totalReal['entrada'] - $totalReal['despesa'];

// =========================================================================
// Render
// =========================================================================
$pageTitle = 'Previsão Orçamentária — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
require_once __DIR__ . '/../lay/topo_federacao.php';
fed_topo('painel', '/fin/previsao.php', '/fin/painel.php');
?>

<style>
    .fin-dialog { border:none; border-radius:8px; padding:20px; max-width:560px; width:calc(100% - 32px); box-shadow:0 10px 30px rgba(0,0,0,.2); }
    .fin-dialog::backdrop { background:rgba(0,0,0,.5); }

    .prev-toolbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        padding-bottom: 14px;
        margin-bottom: 16px;
        border-bottom: 1px solid #e2e5ea;
    }
    .prev-toolbar-left,
    .prev-toolbar-right {
        display: flex;
        gap: 10px;
        align-items: center;
        flex-wrap: wrap;
    }
    .prev-toolbar label { font-size: .85rem; font-weight: 600; color: #1f2933; }
    .prev-toolbar select {
        padding: 6px 10px;
        border: 1px solid #e2e5ea;
        border-radius: 6px;
        background: #fff;
        font-size: .92rem;
    }

    .prev-grupo { margin-top: 24px; }
    .prev-grupo:first-of-type { margin-top: 0; }
    .prev-grupo-title {
        font-size: 1rem;
        font-weight: 700;
        margin: 0 0 10px;
        padding: 6px 10px;
        border-radius: 6px;
        display: inline-block;
    }
    .prev-grupo-entrada .prev-grupo-title { background: #dcfce7; color: #166534; }
    .prev-grupo-despesa .prev-grupo-title { background: #fee2e2; color: #991b1b; }

    table.prev-table {
        width: 100%;
        border-collapse: collapse;
        background: #fff;
        border: 1px solid #e2e5ea;
        border-radius: 8px;
        overflow: hidden;
        box-shadow: 0 1px 3px rgba(0,0,0,.06);
    }
    table.prev-table th,
    table.prev-table td {
        padding: 9px 12px;
        border-bottom: 1px solid #eef2f7;
        font-size: .9rem;
        text-align: left;
        vertical-align: middle;
    }
    table.prev-table thead th {
        background: #f8fafc;
        color: #64748b;
        font-size: .72rem;
        font-weight: 600;
        letter-spacing: .5px;
        text-transform: uppercase;
    }
    table.prev-table tr:last-child td { border-bottom: 0; }

    table.prev-table td.num { text-align: right; white-space: nowrap; }
    table.prev-table td.edit { width: 220px; }
    table.prev-table input[type="text"] {
        width: 100%;
        padding: 6px 8px;
        border: 1px solid #e2e5ea;
        border-radius: 5px;
        text-align: right;
        font-size: .9rem;
        background: #fff;
        color: #1f2933;
    }
    table.prev-table input[type="text"]:focus {
        outline: 0;
        border-color: #2c5282;
        box-shadow: 0 0 0 3px rgba(44,82,130,.15);
    }
    table.prev-table tr.row-entrada td.item { color: #166534; }
    table.prev-table tr.row-despesa td.item { color: #991b1b; }

    .prev-total-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 10px 14px;
        margin-top: 10px;
        background: #f8fafc;
        border: 1px solid #e2e5ea;
        border-radius: 8px;
        flex-wrap: wrap;
        gap: 10px;
    }
    .prev-total-row .lbl { font-size: .78rem; text-transform: uppercase; letter-spacing: .5px; color: #64748b; font-weight: 600; }
    .prev-total-row .val { font-size: 1.15rem; font-weight: 700; }
    .prev-total-row .val.pos { color: #15803d; }
    .prev-total-row .val.neg { color: #b91c1c; }
</style>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <h1 style="margin-top:0;">Previsão Orçamentária</h1>
    <p class="muted" style="margin-top:0;">
        Compare o previsto com o realizado no ano. Categorias consideradas:
        <strong>Conta Corrente</strong>, <strong>Créditos Recebidos</strong> e <strong>Dívida Ativa</strong>.
    </p>

    <form method="get" action="/fin/previsao.php" style="display:inline;">
        <div class="prev-toolbar">
            <div class="prev-toolbar-left">
                <label for="f-ano">Ano:</label>
                <select id="f-ano" name="ano" onchange="this.form.submit()">
                    <?php foreach ($anos as $a): ?>
                        <option value="<?= (int) $a ?>" <?= ((int) $a === $anoSel) ? 'selected' : '' ?>>
                            <?= (int) $a ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="btn btn-sm">Ir</button></noscript>
            </div>
        </div>
    </form>

    <?php if (empty($classifs)): ?>
        <div class="alert alert-warning" role="alert">
            Nenhuma classificação cadastrada nas categorias consideradas
            (Conta Corrente / Créditos Recebidos / Dívida Ativa).
            Cadastre em <a href="/fin/categoria.php">Gerir Categorias</a>.
        </div>
    <?php else: ?>

        <form method="post" action="/fin/previsao.php?ano=<?= (int) $anoSel ?>">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="ano" value="<?= (int) $anoSel ?>">
            <input type="hidden" name="action" value="salvar">

            <div class="prev-toolbar">
                <div class="prev-toolbar-left">
                    <strong style="font-size:1rem;">Ano <?= (int) $anoSel ?></strong>
                </div>
                <div class="prev-toolbar-right">
                    <?php if ($podeEditar): ?>
                        <button type="submit" class="btn">💾 Salvar</button>
                        <button type="submit"
                                form="form-limpar-prev"
                                class="btn btn-secondary"
                                onclick="return confirm('Limpar TODAS as previsões de <?= (int) $anoSel ?>?\n\nEsta ação não pode ser desfeita.');">
                            🧹 Limpar
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <?php foreach (['entrada', 'despesa'] as $sent):
                $itens = $grupos[$sent];
                if (empty($itens)) continue;
                $rotuloSent = ($sent === 'entrada') ? 'Entradas' : 'Despesas';
                $classeGrupo = ($sent === 'entrada') ? 'prev-grupo-entrada' : 'prev-grupo-despesa';
                $classeRow = ($sent === 'entrada') ? 'row-entrada' : 'row-despesa';
            ?>
                <div class="prev-grupo <?= $classeGrupo ?>">
                    <div class="prev-grupo-title"><?= $rotuloSent ?></div>

                    <table class="prev-table">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th class="num" style="width:180px;">Realizado em <?= (int) $anoSel ?></th>
                                <th class="num" style="width:220px;">Previsão</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($itens as $c):
                                $id = (int) $c['ID'];
                                $real = $realizadoMap[$id] ?? 0.0;
                                $prev = $prevMap[$id]      ?? null;
                                $prevStr = ($prev === null) ? '' : number_format($prev, 2, ',', '.');
                            ?>
                                <tr class="<?= $classeRow ?>">
                                    <td class="item">
                                        <?= htmlspecialchars((string) $c['item'], ENT_QUOTES, 'UTF-8') ?>
                                        <?php if (!empty($c['categoria'])): ?>
                                            <small class="muted" style="font-size:.75rem; display:block;">
                                                <?= htmlspecialchars((string) $c['categoria'], ENT_QUOTES, 'UTF-8') ?>
                                            </small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="num">
                                        <?= ($sent === 'despesa' ? '-R$ ' : 'R$ ') . number_format($real, 2, ',', '.') ?>
                                    </td>
                                    <td class="edit">
                                        <?php if ($podeEditar): ?>
                                            <input type="text"
                                                   name="prev[<?= $id ?>]"
                                                   value="<?= htmlspecialchars($prevStr, ENT_QUOTES, 'UTF-8') ?>"
                                                   inputmode="decimal"
                                                   placeholder="0,00">
                                        <?php else: ?>
                                            <span class="muted">
                                                <?= ($prev === null) ? '—' : 'R$ ' . number_format($prev, 2, ',', '.') ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                    <div class="prev-total-row">
                        <div>
                            <div class="lbl">Subtotal <?= $rotuloSent ?> (previsão)</div>
                            <div class="val">
                                R$ <?= number_format($totalPrev[$sent], 2, ',', '.') ?>
                            </div>
                        </div>
                        <div>
                            <div class="lbl">Subtotal <?= $rotuloSent ?> (realizado)</div>
                            <div class="val">
                                R$ <?= number_format($totalReal[$sent], 2, ',', '.') ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>

            <div class="prev-total-row" style="margin-top:24px; border-color:#cbd5e1;">
                <div>
                    <div class="lbl">Saldo Previsto (entradas − despesas)</div>
                    <div class="val <?= $saldoPrev > 0 ? 'pos' : ($saldoPrev < 0 ? 'neg' : '') ?>">
                        <?= ($saldoPrev < 0 ? '-R$ ' : 'R$ ') . number_format(abs($saldoPrev), 2, ',', '.') ?>
                    </div>
                </div>
                <div>
                    <div class="lbl">Saldo Realizado (entradas − despesas)</div>
                    <div class="val <?= $saldoReal > 0 ? 'pos' : ($saldoReal < 0 ? 'neg' : '') ?>">
                        <?= ($saldoReal < 0 ? '-R$ ' : 'R$ ') . number_format(abs($saldoReal), 2, ',', '.') ?>
                    </div>
                </div>
            </div>
        </form>

        <?php if ($podeEditar): ?>
            <form id="form-limpar-prev" method="post" action="/fin/previsao.php?ano=<?= (int) $anoSel ?>" style="display:none;">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="ano" value="<?= (int) $anoSel ?>">
                <input type="hidden" name="action" value="limpar">
            </form>
        <?php endif; ?>

    <?php endif; ?>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';