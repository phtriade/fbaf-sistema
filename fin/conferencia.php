<?php
// =========================================================================
// /fin/conferencia.php — Conferência de lançamentos × patrimônio
//
// Acesso: Conselho ou Financa (fin_exigir('patrimonio','ver'))
// CSS/JS: /lay/layout_fin.css e /lay/layout_fin.js (auto-loaded)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_patrimonio.php';
require_once __DIR__ . '/fn_movimento.php';
require_once __DIR__ . '/../sys/fn_log.php';

fin_exigir('patrimonio', 'ver');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$podeEditar = fin_pode('patrimonio', 'editar');

$anoAtual = (int) date('Y');
$anoIni   = 2021;
if ($anoIni > $anoAtual) $anoIni = $anoAtual;
$anos = range($anoAtual, $anoIni);

$anoSel = $anoAtual;
if (!empty($_GET['ano']) && ctype_digit((string) $_GET['ano'])) {
    $a = (int) $_GET['ano'];
    if (in_array($a, $anos, true)) $anoSel = $a;
}
$mostrarVincular = (!empty($_GET['vincular']));

// -------------------------------------------------------------------------
// POST
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/conferencia.php?ano=' . $anoSel, true, 303);
        exit;
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'desvincular_mov' && $podeEditar) {
        $idMov   = (int) ($_POST['id'] ?? 0);
        $anoDest = (int) ($_POST['ano'] ?? $anoSel);
        if ($idMov <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } else {
            $r = patrimonio_desvincularMovimento($idMov);
            if ($r['ok']) {
                $msg = "Movimento ID $idMov removido.";
                if (!empty($r['idPatrimonio'])) $msg .= " Patrimônio ID {$r['idPatrimonio']} desvinculado.";
                @gravaLog(usuario_id(), null, 'MOV_DESV', "Desvinculou movimento ID $idMov da conferência");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => $msg];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao desvincular: ' . ($r['erro'] ?? 'erro')];
            }
        }
        $dest = '/fin/conferencia.php?ano=' . $anoDest;
        if (!empty($_POST['vincular'])) $dest .= '&vincular=1';
        header('Location: ' . $dest, true, 303);
        exit;
    }

    if ($action === 'vincular_pat' && $podeEditar) {
        $idPat   = (int) ($_POST['idPatrimonio'] ?? 0);
        $anoDest = (int) ($_POST['ano'] ?? $anoSel);
        if ($idPat <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Patrimônio inválido.'];
        } else {
            $r = patrimonio_vincularMovimento($idPat);
            if ($r['ok']) {
                @gravaLog(usuario_id(), null, 'PAT_VINC', "Vinculou patrimônio $idPat ao movimento ID {$r['idMovimento']}");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Vinculado ao movimento ID {$r['idMovimento']}."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao vincular: ' . ($r['erro'] ?? 'erro')];
            }
        }
        header('Location: /fin/conferencia.php?ano=' . $anoDest . '&vincular=1', true, 303);
        exit;
    }

    if ($action === 'vincular_todos' && $podeEditar) {
        $anoDest = (int) ($_POST['ano'] ?? $anoSel);
        $lista   = patrimoniosSemMovimento($anoDest);
        $okCount = 0; $failCount = 0; $detalhes = [];

        foreach ($lista as $p) {
            $idPat = (int) $p['ID'];
            $nome  = (string) ($p['nome'] ?? "ID $idPat");
            $r = patrimonio_vincularMovimento($idPat);
            if ($r['ok']) $okCount++;
            else {
                $failCount++;
                $detalhes[] = "ID $idPat ($nome): " . ($r['erro'] ?? 'erro');
            }
        }

        if ($okCount > 0) {
            @gravaLog(usuario_id(), null, 'PAT_VINC_TODOS',
                "Vinculou $okCount patrimônio(s) em lote no ano $anoDest (falhas: $failCount)");
        }

        if ($failCount === 0 && $okCount > 0) {
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "$okCount patrimônio(s) vinculado(s) com sucesso."];
        } elseif ($okCount > 0) {
            $det = count($detalhes) > 5 ? implode('; ', array_slice($detalhes, 0, 5)) . '…' : implode('; ', $detalhes);
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => "$okCount vinculado(s), $failCount falha(s): $det"];
        } elseif ($okCount === 0 && empty($lista)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Nenhum patrimônio para vincular.'];
        } else {
            $det = count($detalhes) > 5 ? implode('; ', array_slice($detalhes, 0, 5)) . '…' : implode('; ', $detalhes);
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível vincular: $det"];
        }
        header('Location: /fin/conferencia.php?ano=' . $anoDest . '&vincular=1', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/conferencia.php?ano=' . $anoSel, true, 303);
    exit;
}

// -------------------------------------------------------------------------
// GET
// -------------------------------------------------------------------------
$lancamentos = [];
try {
    $sql = "SELECT m.ID, m.idClass, m.dt, m.valor, m.descricao,
                   c.bloco, c.circulante, c.sentido, c.categoria, c.item,
                   (SELECT p.ID FROM fin_patrimonio p WHERE p.idMovimento = m.ID LIMIT 1) AS patrimonioId
              FROM fin_movimento m
              INNER JOIN fin_classificacao c ON c.ID = m.idClass
             WHERE YEAR(m.dt) = :ano
               AND UPPER(REPLACE(REPLACE(c.categoria, 'Í', 'I'), 'Ó', 'O')) = 'BENS IMOVEIS'
             ORDER BY m.dt DESC, m.ID DESC";
    $stmt = db()->prepare($sql);
    $stmt->execute([':ano' => $anoSel]);
    $lancamentos = $stmt->fetchAll();
} catch (PDOException $e) {
    app_log('[conferencia::lancamentos] ' . $e->getMessage(), 'ERRO');
    $lancamentos = [];
}

$patrimoniosSemMov = $mostrarVincular ? patrimoniosSemMovimento($anoSel) : [];

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Conferência — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <?php fin_render_menu('/fin/movimentacao.php'); ?>

    <div class="fin-submenu">
        <form method="get" action="/fin/conferencia.php" class="u-flex u-gap-10 u-flex-align-end u-flex-wrap">
            <?php if ($mostrarVincular): ?>
                <input type="hidden" name="vincular" value="1">
            <?php endif; ?>
            <div class="form-field">
                <label for="conf-ano" class="c-field__label">Ano:</label>
                <select id="conf-ano" name="ano" data-auto-submit class="fin-ano-select">
                    <?php foreach ($anos as $a): ?>
                        <option value="<?= (int) $a ?>" <?= $a === $anoSel ? 'selected' : '' ?>><?= (int) $a ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <noscript><button type="submit" class="btn btn-sm">Ir</button></noscript>
        </form>

        <?php if ($podeEditar): ?>
            <a class="btn btn-secondary" href="/fin/conferencia.php?ano=<?= (int) $anoSel ?>&vincular=1">
                🔗 Vincular Lançamentos
            </a>
        <?php endif; ?>

        <a href="/fin/calculo.php?ano=<?= (int) $anoSel ?>" class="btn">🧮 Calcular Ano</a>

        <div class="spacer"></div>
        <a href="/fin/movimentacao.php" class="btn btn-secondary">← Voltar</a>
    </div>

    <p class="muted u-fs-md u-m-0">
        Lista os lançamentos de <strong>Bens Imóveis</strong> em <?= (int) $anoSel ?>.
        Use "Vincular Lançamentos" para ver os patrimônios ainda sem vínculo
        com um movimento daquele ano e criar a movimentação correspondente.
        O botão <strong>Desvincular</strong> remove o lançamento financeiro e
        zera o vínculo no patrimônio (o patrimônio <strong>não</strong> é apagado).
    </p>
</section>

<section class="card fin-bloco-lanc">
    <div class="fin-bloco-head">
        <h2 class="fin-bloco-titulo">
            Lançamentos — Bens Imóveis (<?= (int) $anoSel ?>)
            <span class="cont">(<?= count($lancamentos) ?> registro(s))</span>
        </h2>
    </div>

    <?php if (empty($lancamentos)): ?>
        <p class="muted u-m-0">Nenhum lançamento de Bens Imóveis em <?= (int) $anoSel ?>.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th class="u-w-110">Data</th>
                    <th>Descrição</th>
                    <th>Item</th>
                    <th class="u-w-90">Sentido</th>
                    <th class="u-w-130 u-text-right">Valor</th>
                    <?php if ($podeEditar): ?><th class="u-w-130 u-text-right">Ações</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lancamentos as $m):
                    $idMov  = (int) $m['ID'];
                    $dt     = (string) ($m['dt'] ?? '');
                    $dtFmt  = $dt !== '' ? date('d/m/Y', strtotime($dt)) : '—';
                    $desc   = (string) ($m['descricao'] ?? '—');
                    $item   = (string) ($m['item'] ?? '—');
                    $sent   = (string) ($m['sentido'] ?? '');
                    $valor  = (float) ($m['valor'] ?? 0);
                    $sentClass = $sent === 'entrada' ? 'fin-badge-entrada' : 'fin-badge-despesa';
                    $valorCls  = $sent === 'entrada' ? 'fin-valor-pos' : 'fin-valor-neg';
                    $patId  = (int) ($m['patrimonioId'] ?? 0);
                    $vinculado = ($patId > 0);
                    $msgDesc = "Desvincular o movimento ID $idMov?" . "\n\n"
                        . ($vinculado
                            ? "O patrimônio #$patId será desvinculado (idMovimento = NULL) e o lançamento financeiro será apagado. O patrimônio NÃO será apagado."
                            : "O lançamento financeiro será apagado. Nenhum patrimônio está vinculado a este movimento.")
                        . "\n\nEsta ação não pode ser desfeita.";
                ?>
                    <tr>
                        <td class="u-nowrap"><?= htmlspecialchars($dtFmt, ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <?= htmlspecialchars($desc, ENT_QUOTES, 'UTF-8') ?>
                            <?php if ($vinculado): ?>
                                <span class="fin-tag-vinculado" title="Vinculado ao patrimônio ID <?= $patId ?>">patrimônio #<?= $patId ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($item, ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <span class="lay-badge <?= $sentClass ?>">
                                <?= htmlspecialchars(ucfirst($sent), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td class="u-text-right u-nowrap <?= $valorCls ?>">
                            <?= $sent === 'despesa' ? '-' : '' ?>R$ <?= number_format($valor, 2, ',', '.') ?>
                        </td>
                        <?php if ($podeEditar): ?>
                            <td class="u-text-right u-nowrap">
                                <div class="fin-acoes-btns">
                                    <form method="post" class="u-inline"
                                          data-confirm="<?= htmlspecialchars($msgDesc, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="desvincular_mov">
                                        <input type="hidden" name="id" value="<?= $idMov ?>">
                                        <input type="hidden" name="ano" value="<?= (int) $anoSel ?>">
                                        <?php if ($mostrarVincular): ?>
                                            <input type="hidden" name="vincular" value="1">
                                        <?php endif; ?>
                                        <button type="submit" class="fin-btn-icon danger" title="Desvincular patrimônio e apagar o movimento">
                                            🔓 Desvincular
                                        </button>
                                    </form>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="muted u-fs-sm2 u-mt-10 u-mb-0">
            <strong>Desvincular</strong> remove o lançamento em <code>fin_movimento</code>
            e zera <code>idMovimento</code> no patrimônio vinculado. O patrimônio em
            <code>fin_patrimonio</code> <strong>não é apagado</strong> — apenas volta a
            ficar "sem vínculo", pronto para ser re-vinculado.
        </p>
    <?php endif; ?>
</section>

<?php if ($mostrarVincular): ?>
    <section class="card fin-bloco-vinc">
        <div class="fin-bloco-head">
            <h2 class="fin-bloco-titulo">
                Patrimônios sem vínculo de movimento (<?= (int) $anoSel ?>)
                <span class="cont">(<?= count($patrimoniosSemMov) ?> item(ns))</span>
            </h2>

            <?php if (!empty($patrimoniosSemMov) && $podeEditar):
                $msgTodos = "Vincular TODOS os " . count($patrimoniosSemMov)
                          . " patrimônio(s) sem vínculo de $anoSel?" . "\n\n"
                          . "Será criado um lançamento em fin_movimento para cada item "
                          . "(idClass 25/26 conforme o modo do patrimônio).";
            ?>
                <div class="fin-bloco-head-acoes">
                    <form method="post" class="u-inline"
                          data-confirm="<?= htmlspecialchars($msgTodos, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="vincular_todos">
                        <input type="hidden" name="ano" value="<?= (int) $anoSel ?>">
                        <button type="submit" class="btn btn-sm">🔗 Vincular Todos</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>

        <?php if (empty($patrimoniosSemMov)): ?>
            <p class="muted u-m-0">
                Todos os patrimônios de <?= (int) $anoSel ?> já estão vinculados a um movimento
                (ou não há patrimônios com <code>dtIni</code> nesse ano).
            </p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th class="u-w-110">Data</th>
                        <th>Nome</th>
                        <th class="u-w-120">Modo</th>
                        <th class="u-w-130 u-text-right">Valor total</th>
                        <?php if ($podeEditar): ?><th class="u-w-120 u-text-right">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($patrimoniosSemMov as $p):
                        $idPat = (int) $p['ID'];
                        $dt    = (string) ($p['dtIni'] ?? '');
                        $dtFmt = $dt !== '' ? date('d/m/Y', strtotime($dt)) : '—';
                        $nome  = (string) ($p['nome'] ?? '—');
                        $modo  = (string) ($p['modo'] ?? '');
                        $valor = (float) ($p['valorTotal'] ?? 0);
                        $msgV  = "Vincular o patrimônio ID $idPat ($nome)?" . "\n\n"
                               . "Será criado um lançamento em Bens Imóveis com data $dtFmt e valor R$ "
                               . number_format($valor, 2, ',', '.') . ".";
                    ?>
                        <tr>
                            <td class="u-nowrap"><?= htmlspecialchars($dtFmt, ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars(patrimonio_modoLabel($modo), ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="u-text-right u-nowrap">R$ <?= number_format($valor, 2, ',', '.') ?></td>
                            <?php if ($podeEditar): ?>
                                <td class="u-text-right u-nowrap">
                                    <form method="post" class="u-inline"
                                          data-confirm="<?= htmlspecialchars($msgV, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="vincular_pat">
                                        <input type="hidden" name="idPatrimonio" value="<?= $idPat ?>">
                                        <input type="hidden" name="ano" value="<?= (int) $anoSel ?>">
                                        <button type="submit" class="fin-btn-icon ok">🔗 Vincular</button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p class="muted u-fs-sm2 u-mt-10 u-mb-0">
                Ao vincular:
                <strong>compra</strong> → movimentação com idClass 25 (Imobilizados Adquiridos);
                <strong>doação</strong> → idClass 26 (Imobilizados via Doação).
                A data é a <code>dtIni</code> do patrimônio, o valor é
                <code>qtdIni × valorIni</code> e a descrição segue o padrão
                "Compra/Doação - (categoria) nome".
            </p>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php
require_once __DIR__ . '/../lay/rodape.php';