<?php
// =========================================================================
// /fin/calculo.php — Cálculo Anual (depreciação + patrimônio → movimentos)
//
// Acesso: Conselho ou Financa (fin_exigir('patrimonio','ver'))
// CSS/JS: /lay/layout_fin.css (auto-loaded)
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

// -------------------------------------------------------------------------
// POST
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/calculo.php?ano=' . $anoSel, true, 303);
        exit;
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'vincular' && $podeEditar) {
        $tipo    = trim((string) ($_POST['tipo'] ?? ''));
        $anoDest = (int) ($_POST['ano'] ?? $anoSel);
        $r = calculo_vincular($anoDest, $tipo);
        if ($r['ok']) {
            @gravaLog(usuario_id(), null, 'CALC_VINC', "Vinculou cálculo '$tipo' do ano $anoDest → mov {$r['idMovimento']}");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Movimento {$r['idMovimento']} criado."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha: ' . ($r['erro'] ?? 'erro')];
        }
        header('Location: /fin/calculo.php?ano=' . $anoDest, true, 303);
        exit;
    }

    if ($action === 'desvincular' && $podeEditar) {
        $idMov   = (int) ($_POST['id'] ?? 0);
        $anoDest = (int) ($_POST['ano'] ?? $anoSel);
        $r = calculo_desvincular($idMov);
        if ($r['ok']) {
            @gravaLog(usuario_id(), null, 'CALC_DESV', "Desvinculou cálculo mov $idMov (ano $anoDest)");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Movimento ID $idMov removido."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha: ' . ($r['erro'] ?? 'erro')];
        }
        header('Location: /fin/calculo.php?ano=' . $anoDest, true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/calculo.php?ano=' . $anoSel, true, 303);
    exit;
}

// -------------------------------------------------------------------------
// GET
// -------------------------------------------------------------------------
$existentes = calculo_lancamentos_do_ano($anoSel);
$calc       = calculo_calcular_ano($anoSel);

$pendentes = [];
$mapaTipo = [
    'dep'   => ['label' => 'Depreciação Acumulada (-)',   'idClass' => CALCULO_IDCLASS_DEPRECIACAO],
    'saldo' => ['label' => 'Imobilizados: Saldo Anterior', 'idClass' => CALCULO_IDCLASS_SALDO_ANTERIOR],
    'pl'    => ['label' => 'Patrimônio Líquido - Imóveis', 'idClass' => CALCULO_IDCLASS_PL_IMOVEIS],
];
foreach ($mapaTipo as $tipo => $info) {
    $c = $calc[$tipo];
    if ($tipo === 'saldo' && empty($c['disponivel'])) continue;
    $jaVinculado = !empty($existentes[$tipo]);
    $pendentes[] = [
        'tipo'      => $tipo,
        'label'     => $info['label'],
        'idClass'   => $info['idClass'],
        'valor'     => abs((float) $c['valor']),
        'data'      => (string) $c['data'],
        'vinculado' => $jaVinculado,
        'motivo'    => (string) ($c['motivo'] ?? ''),
    ];
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Cálculo Anual — Financeiro — FBAF';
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
        <form method="get" action="/fin/calculo.php" class="u-flex u-gap-10 u-flex-align-end u-flex-wrap">
            <div class="form-field">
                <label for="calc-ano" class="c-field__label">Ano:</label>
                <select id="calc-ano" name="ano" data-auto-submit class="fin-ano-select">
                    <?php foreach ($anos as $a): ?>
                        <option value="<?= (int) $a ?>" <?= $a === $anoSel ? 'selected' : '' ?>><?= (int) $a ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <noscript><button type="submit" class="btn btn-sm">Ir</button></noscript>
        </form>

        <div class="spacer"></div>
        <a href="/fin/conferencia.php?ano=<?= (int) $anoSel ?>" class="btn btn-secondary">← Voltar</a>
    </div>

    <p class="muted u-fs-md u-m-0">
        Cálculos anuais derivados do patrimônio e depreciações do ano.
        <strong>Vincular</strong> cria o lançamento em <code>fin_movimento</code>
        (idClass 27, 25 e 33).
        <strong>Desvincular</strong> apaga o lançamento financeiro.
        <?php if ($anoSel === 2021): ?>
            <br><strong>Ano 2021</strong> — o "Saldo Anterior" é a soma dos
            patrimônios com <code>dtIni</code> até 2020-12-31.
        <?php else: ?>
            <br>Para <?= (int) $anoSel ?>, o "Saldo Anterior" é o |PL Imóveis| de <?= (int) ($anoSel - 1) ?>.
        <?php endif; ?>
    </p>
</section>

<section class="card fin-bloco-vinc">
    <h2 class="fin-bloco-titulo">
        Lançamentos vinculados (<?= (int) $anoSel ?>)
        <span class="cont">
            (<?= count(array_filter($existentes)) ?> de 3 vinculados)
        </span>
    </h2>

    <?php
    $vinculados = [];
    foreach ($existentes as $tipo => $mov) {
        if ($mov !== null) $vinculados[] = ['tipo' => $tipo, 'mov' => $mov];
    }
    ?>

    <?php if (empty($vinculados)): ?>
        <p class="muted u-m-0">Nenhum cálculo vinculado em <?= (int) $anoSel ?>.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th class="u-w-60">ID</th>
                    <th class="u-w-120">Data</th>
                    <th>Cálculo</th>
                    <th class="u-w-130 u-text-right">Valor</th>
                    <?php if ($podeEditar): ?><th class="u-w-130 u-text-right">Ações</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($vinculados as $v):
                    $mov   = $v['mov'];
                    $tipo  = $v['tipo'];
                    $idMov = (int) $mov['ID'];
                    $dt    = (string) ($mov['dt'] ?? '');
                    $dtFmt = $dt !== '' ? date('d/m/Y', strtotime($dt)) : '—';
                    $valor = (float) ($mov['valor'] ?? 0);
                    $label = $mapaTipo[$tipo]['label'] ?? $tipo;
                    $desc  = (string) ($mov['descricao'] ?? '');
                    $msgD  = "Desvincular (apagar o movimento ID $idMov)?" . "\n\nO cálculo em si (virtual) continuará disponível para re-vincular depois.";
                ?>
                    <tr>
                        <td><?= $idMov ?></td>
                        <td class="u-nowrap"><?= htmlspecialchars($dtFmt, ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <strong><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></strong><br>
                            <small class="muted u-fs-xs">
                                <?= htmlspecialchars($desc, ENT_QUOTES, 'UTF-8') ?>
                                · idClass <?= (int) ($mov['idClass'] ?? 0) ?>
                            </small>
                        </td>
                        <td class="u-text-right u-nowrap">R$ <?= number_format($valor, 2, ',', '.') ?></td>
                        <?php if ($podeEditar): ?>
                            <td class="u-text-right u-nowrap">
                                <form method="post" class="u-inline"
                                      data-confirm="<?= htmlspecialchars($msgD, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="desvincular">
                                    <input type="hidden" name="id" value="<?= $idMov ?>">
                                    <input type="hidden" name="ano" value="<?= (int) $anoSel ?>">
                                    <button type="submit" class="fin-btn-icon danger">🔓 Desvincular</button>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section class="card fin-bloco-pend">
    <h2 class="fin-bloco-titulo">
        Cálculos pendentes (<?= (int) $anoSel ?>)
        <span class="cont">
            (<?= count(array_filter($pendentes, fn($p) => !$p['vinculado'])) ?> para vincular)
        </span>
    </h2>

    <?php $paraVincular = array_values(array_filter($pendentes, fn($p) => !$p['vinculado'])); ?>

    <?php if (empty($paraVincular)): ?>
        <p class="muted u-m-0">Todos os cálculos de <?= (int) $anoSel ?> já estão vinculados.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Cálculo</th>
                    <th class="u-w-120">Data</th>
                    <th class="u-w-130 u-text-right">Valor</th>
                    <th class="u-w-130 u-text-right">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($paraVincular as $p):
                    $dtFmt = $p['data'] !== '' ? date('d/m/Y', strtotime($p['data'])) : '—';
                    $msgV  = "Vincular o cálculo \"{$p['label']}\" como movimento em fin_movimento?" . "\n\n"
                           . "ID class: {$p['idClass']}" . "\n"
                           . "Data: $dtFmt" . "\n"
                           . "Valor: R$ " . number_format($p['valor'], 2, ',', '.');
                ?>
                    <tr>
                        <td>
                            <strong><?= htmlspecialchars($p['label'], ENT_QUOTES, 'UTF-8') ?></strong>
                            <span class="fin-tag-pend">pendente</span><br>
                            <small class="muted u-fs-xs">idClass <?= (int) $p['idClass'] ?></small>
                        </td>
                        <td class="u-nowrap"><?= htmlspecialchars($dtFmt, ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="u-text-right u-nowrap">R$ <?= number_format($p['valor'], 2, ',', '.') ?></td>
                        <td class="u-text-right u-nowrap">
                            <?php if ($p['valor'] <= 0): ?>
                                <span class="muted u-fs-xs">valor zero</span>
                            <?php else: ?>
                                <form method="post" class="u-inline"
                                      data-confirm="<?= htmlspecialchars($msgV, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="vincular">
                                    <input type="hidden" name="tipo" value="<?= htmlspecialchars($p['tipo'], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="ano" value="<?= (int) $anoSel ?>">
                                    <button type="submit" class="fin-btn-icon ok">🔗 Vincular</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <details class="u-mt-14">
        <summary class="muted u-fs-md u-cursor-pointer">Ver memória de cálculo</summary>
        <div class="muted u-fs-sm2 u-mt-8">
            <strong>Depreciação Acumulada</strong> = Σ <code>dpValor</code> das depreciações de <?= (int) $anoSel ?>:
            <strong>R$ <?= number_format((float) $calc['debug']['dep'], 2, ',', '.') ?></strong><br>
            <strong>Adquiridos</strong> (modo=compra, dtIni em <?= (int) $anoSel ?>):
            <strong>R$ <?= number_format((float) $calc['debug']['adquirido'], 2, ',', '.') ?></strong><br>
            <strong>Doação</strong> (modo=doacao, dtIni em <?= (int) $anoSel ?>):
            <strong>R$ <?= number_format((float) $calc['debug']['doacao'], 2, ',', '.') ?></strong><br>
            <strong>Saldo Anterior</strong>:
            <strong>R$ <?= number_format((float) $calc['debug']['saldo'], 2, ',', '.') ?></strong>
            <?php if ($anoSel === 2021): ?>
                (soma dos patrimônios com <code>dtIni</code> até 2020-12-31)
            <?php else: ?>
                (|PL Imóveis| de <?= (int) ($anoSel - 1) ?>)
            <?php endif; ?>
            <br>
            <strong>PL Imóveis</strong> = |Saldo Anterior + Adquiridos + Doação − Depreciação| =
            <strong>R$ <?= number_format(abs((float) $calc['pl']['valor']), 2, ',', '.') ?></strong>
        </div>
    </details>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';