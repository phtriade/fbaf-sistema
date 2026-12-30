<?php
// =========================================================================
// /fin/depreciacao_auto.php — Depreciação automática por categoria
//
// Acesso: Conselho ou Financa (fin_exigir('patrimonio','ver'))
//
// Fluxo:
//   - Recebe ?categoria=XXX (vinda do dialog em depreciacao.php)
//   - Lista itens da categoria (ordem alfabética) com:
//       [checkbox] | Nome | Valor atual
//   - Sub-menu:
//       Data | % (1..100) | Selecionar todos | Limpar | Depreciar | ← Voltar
//   - Itens com atualQtd=0 ou atualValor=0 aparecem em vermelho (checkbox disabled)
//   - Ao depreciar:
//       • Base = valor ATUAL do item (último atualValor; ou valorIni se nunca depreciado)
//       • deltaValor = base × (pct/100)
//       • Se deltaValor < 0 → 0
//       • Ignora itens com atualQtd=0 ou atualValor=0
//       • Cria uma linha em fin_pat_depreciacao para cada item selecionado
//       • Usa a DATA informada no formulário
//       • Lista é recarregada (as novas depreciações aparecem como últimas)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_patrimonio.php';
require_once __DIR__ . '/../sys/fn_log.php';

fin_exigir('patrimonio', 'ver');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$podeEditar = fin_pode('patrimonio', 'editar');

// =========================================================================
// Helpers
// =========================================================================

/**
 * Converte string de data (YYYY-MM-DD ou DD/MM/YYYY) para Y-m-d, ou null.
 */
function _da_dataYmd(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') return null;
    foreach (['Y-m-d', 'd/m/Y'] as $fmt) {
        $d = DateTime::createFromFormat($fmt, $raw);
        if ($d !== false && $d->format($fmt) === $raw) return $d->format('Y-m-d');
    }
    return null;
}

/**
 * Calcula estado atual de um patrimônio:
 *   - qtdAtual   = atualQtd da última depreciação (ou qtdIni se nunca depreciado)
 *   - valorAtual = atualValor da última depreciação (ou valorIni se nunca depreciado)
 *   - temDp      = true se já existe alguma depreciação
 *
 * IMPORTANTE: procura a mais recente internamente (dt DESC, ID DESC) —
 * independente da ordem em que $deps chega.
 */
function _da_calcularAtual(array $pat, array $deps): array
{
    $qtdIni   = (int) ($pat['qtdIni'] ?? 0);
    $valorIni = (float) ($pat['valorIni'] ?? 0);

    if (!empty($deps)) {
        $maisRecente = null;
        foreach ($deps as $d) {
            if ($maisRecente === null) { $maisRecente = $d; continue; }
            $dtAtual = (string) ($d['dt'] ?? '');
            $dtRec   = (string) ($maisRecente['dt'] ?? '');
            if ($dtAtual > $dtRec
                || ($dtAtual === $dtRec && (int) ($d['ID'] ?? 0) > (int) ($maisRecente['ID'] ?? 0))
            ) {
                $maisRecente = $d;
            }
        }
        return [
            'qtdAtual'   => (int) ($maisRecente['atualQtd'] ?? 0),
            'valorAtual' => (float) ($maisRecente['atualValor'] ?? 0),
            'temDp'      => true,
        ];
    }

    return [
        'qtdAtual'   => $qtdIni,
        'valorAtual' => $valorIni,
        'temDp'      => false,
    ];
}

// =========================================================================
// POST — depreciação automática
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/depreciacao_auto.php', true, 303);
        exit;
    }

    $action    = $_POST['action'] ?? '';
    $categoria = trim((string) ($_POST['categoria'] ?? ''));

    if ($action === 'depreciar' && $podeEditar) {
        $pctRaw  = trim((string) ($_POST['pct'] ?? ''));
        $dtRaw   = trim((string) ($_POST['dt'] ?? ''));
        $ids     = $_POST['ids'] ?? [];

        if ($categoria === '') {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Categoria inválida.'];
            header('Location: /fin/depreciacao_auto.php', true, 303);
            exit;
        }
        if (!ctype_digit($pctRaw) || (int) $pctRaw < 1 || (int) $pctRaw > 100) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Percentual inválido (use 1 a 100).'];
            header('Location: /fin/depreciacao_auto.php?categoria=' . urlencode($categoria), true, 303);
            exit;
        }
        $pct = (int) $pctRaw;

        $dt = _da_dataYmd($dtRaw);
        if ($dt === null) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Data inválida. Use AAAA-MM-DD.'];
            header('Location: /fin/depreciacao_auto.php?categoria=' . urlencode($categoria), true, 303);
            exit;
        }

        if (!is_array($ids) || empty($ids)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Nenhum item selecionado.'];
            header('Location: /fin/depreciacao_auto.php?categoria=' . urlencode($categoria), true, 303);
            exit;
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));

        $okCount   = 0;
        $skipCount = 0;
        $failCount = 0;

        foreach ($ids as $idPat) {
            if ($idPat <= 0) { $failCount++; continue; }

            $pat = getPatrimonio($idPat);
            if ($pat === false) { $failCount++; continue; }
            if (($pat['categoria'] ?? '') !== $categoria) {
                // defesa em profundidade — só deprecia itens da categoria escolhida
                $failCount++;
                continue;
            }

            $deps = listaPatDepreciacao($idPat);
            if (!is_array($deps)) $deps = [];
            $estado = _da_calcularAtual($pat, $deps);

            // Ignora itens esgotados
            if ($estado['qtdAtual'] <= 0 || $estado['valorAtual'] <= 0) {
                app_log("[depreciacao_auto] Item $idPat ignorado (esgotado — qtd={$estado['qtdAtual']}, valor={$estado['valorAtual']}).", 'INFO');
                $skipCount++;
                continue;
            }

            // Base = valor ATUAL do item (unitário).
            $base = (float) $estado['valorAtual'];
            $deltaValor = round($base * ($pct / 100), 2);
            if ($deltaValor <= 0) {
                $skipCount++;
                continue;
            }

            $id = patrimonio_registrarDepreciacaoPorDelta(
                $idPat,
                0,            // não mexe na quantidade
                $deltaValor,
                $dt           // data informada no formulário
            );
            if ($id !== false) {
                $okCount++;
            } else {
                $failCount++;
            }
        }

        @gravaLog(usuario_id(), null, 'PAT_DEP_AUTO',
            "Depreciação automática ({$pct}%, data $dt) — cat '$categoria': $okCount ok, $skipCount ignorados, $failCount falhas");

        $msg = "$okCount depreciação(ões) criada(s) em " . date('d/m/Y', strtotime($dt)) . ".";
        if ($failCount > 0) $msg .= " $failCount falha(s).";

        $_SESSION['flash'] = [
            'tipo'  => ($failCount > 0) ? 'warning' : (($okCount > 0) ? 'success' : 'info'),
            'texto' => $msg,
        ];
        header('Location: /fin/depreciacao_auto.php?categoria=' . urlencode($categoria), true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/depreciacao_auto.php', true, 303);
    exit;
}

// =========================================================================
// GET
// =========================================================================
$categoria = trim((string) ($_GET['categoria'] ?? ''));

if ($categoria === '') {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Selecione uma categoria para depreciar.'];
    header('Location: /fin/depreciacao.php', true, 303);
    exit;
}

// Busca itens da categoria
$itens = [];
try {
    $stmt = db()->prepare(
        'SELECT ID, idUsuario, categoria, tipo, modo, unit, nome,
                dtIni, qtdIni, valorIni, situacao
           FROM fin_patrimonio
          WHERE categoria = :c
          ORDER BY nome ASC, ID ASC'
    );
    $stmt->execute([':c' => $categoria]);
    while ($r = $stmt->fetch()) {
        $idPat = (int) $r['ID'];
        $deps  = listaPatDepreciacao($idPat);
        if (!is_array($deps)) $deps = [];
        $estado = _da_calcularAtual($r, $deps);

        $r['_qtdAtual']   = $estado['qtdAtual'];
        $r['_valorAtual'] = $estado['valorAtual'];
        $r['_temDp']      = $estado['temDp'];
        $r['_esgotado']   = ($estado['qtdAtual'] <= 0 || $estado['valorAtual'] <= 0);
        $itens[] = $r;
    }
} catch (PDOException $e) {
    app_log('[depreciacao_auto::lista] ' . $e->getMessage(), 'ERRO');
    $itens = [];
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Depreciação Automática — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
fin_render_css();
?>

<style>
    .da-submenu {
        display: flex;
        gap: 10px;
        flex-wrap: wrap;
        align-items: flex-end;
        margin-bottom: 16px;
    }
    .da-field {
        display: flex;
        flex-direction: column;
        gap: 4px;
    }
    .da-field label {
        font-size: .82rem;
        font-weight: 600;
        color: #1f2933;
        display: block;
    }
    .da-field input[type="number"],
    .da-field input[type="date"] {
        padding: 6px 8px;
        border: 1px solid #e2e5ea;
        border-radius: 6px;
        font-size: .92rem;
        background: #fff;
        color: #1f2933;
    }
    .da-field input[type="number"] { width: 90px; }
    .da-field input[type="date"]   { width: 150px; }

    .da-submenu .btn { padding: 8px 14px; }

    .da-esgotado { color: #b91c1c !important; }
    .da-tag-esgotado {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 10px;
        font-size: .72rem;
        font-weight: 700;
        background: #fef2f2;
        color: #991b1b;
        margin-left: 6px;
    }

    .da-tabela {
        width: 100%;
        border-collapse: collapse;
        background: #fff;
        border: 1px solid #e2e5ea;
        border-radius: 8px;
        overflow: hidden;
    }
    .da-tabela th,
    .da-tabela td {
        padding: 10px 12px;
        border-bottom: 1px solid #eef2f7;
        font-size: .9rem;
        vertical-align: middle;
    }
    .da-tabela thead th {
        background: #f8fafc;
        color: #64748b;
        font-size: .72rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: .5px;
        text-align: left;
    }
    .da-tabela td.da-check-cell {
        width: 40px;
        text-align: center;
    }
    .da-tabela td.da-num {
        text-align: right;
        white-space: nowrap;
    }
</style>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<!-- ============================ TOPO ============================ -->
<section class="card">
    <?php fin_render_menu('/fin/patrimonio.php'); ?>

    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap; margin-bottom:6px;">
        <div style="flex:1; min-width:200px;">
            <h1 style="margin-bottom:4px;">Depreciação Automática</h1>
            <p class="muted" style="margin:0;">
                Categoria: <strong><?= htmlspecialchars($categoria, ENT_QUOTES, 'UTF-8') ?></strong>
            </p>
        </div>
    </div>
</section>

<!-- ============================ FORM DE DEPRECIAÇÃO ============================ -->
<form method="post" id="form-da">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="depreciar">
    <input type="hidden" name="categoria" value="<?= htmlspecialchars($categoria, ENT_QUOTES, 'UTF-8') ?>">

    <section class="card">
        <div class="da-submenu">
            <div class="da-field">
                <label for="da-dt">Data da depreciação *</label>
                <input type="date" id="da-dt" name="dt" required
                       value="<?= date('Y-m-d') ?>">
            </div>
            <div class="da-field">
                <label for="da-pct">% de depreciação *</label>
                <input type="number" id="da-pct" name="pct" min="1" max="100" step="1"
                       value="10" required>
            </div>
            <button type="button" class="btn btn-secondary" onclick="daSelecionarTodos()">Selecionar todos</button>
            <button type="button" class="btn btn-secondary" onclick="daLimpar()">Limpar</button>
            <?php if ($podeEditar): ?>
                <button type="submit" class="btn"
                        onclick="return daConfirmar()">💾 Depreciar automaticamente</button>
            <?php endif; ?>
            <a href="/fin/depreciacao.php" class="btn btn-secondary">← Voltar</a>
        </div>

        <p class="muted" style="font-size:.82rem; margin:0;">
            A % é aplicada sobre o <strong>valor unitário atual</strong> de cada item
            (último <code>atualValor</code> da depreciação; se o item nunca foi depreciado,
            é o <code>valorIni</code>).
            Itens com quantidade ou valor atual zerados aparecem em vermelho e são ignorados.
            A depreciação <strong>não</strong> altera a quantidade — só o valor unitário.
        </p>
    </section>

    <section class="card">
        <h2 style="margin-top:0;">
            Itens da categoria
            <span class="muted" style="font-size:.82rem; font-weight:normal;">
                (<?= count($itens) ?> item(ns))
            </span>
        </h2>

        <?php if (empty($itens)): ?>
            <p class="muted" style="margin:0;">Nenhum item nesta categoria.</p>
        <?php else: ?>
            <table class="da-tabela">
                <thead>
                    <tr>
                        <th class="da-check-cell"></th>
                        <th>Nome</th>
                        <th style="text-align:right; width:180px;">Valor unitário atual</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($itens as $p):
                        $idP      = (int) $p['ID'];
                        $nomeP    = (string) ($p['nome'] ?? '—');
                        $valorP   = (float) ($p['_valorAtual'] ?? 0);
                        $esgotado = (bool) ($p['_esgotado'] ?? false);
                        $cls      = $esgotado ? ' class="da-esgotado"' : '';
                    ?>
                        <tr<?= $cls ?>>
                            <td class="da-check-cell">
                                <input type="checkbox"
                                       name="ids[]"
                                       value="<?= $idP ?>"
                                       class="da-check-item"
                                       <?= $esgotado ? 'disabled title="Item esgotado"' : '' ?>>
                            </td>
                            <td>
                                <?= htmlspecialchars($nomeP, ENT_QUOTES, 'UTF-8') ?>
                                <?php if ($esgotado): ?>
                                    <span class="da-tag-esgotado">esgotado</span>
                                <?php endif; ?>
                            </td>
                            <td class="da-num">
                                R$ <?= number_format($valorP, 2, ',', '.') ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</form>

<script>
function daSelecionarTodos() {
    document.querySelectorAll('.da-check-item').forEach(function (cb) {
        if (!cb.disabled) cb.checked = true;
    });
}
function daLimpar() {
    document.querySelectorAll('.da-check-item').forEach(function (cb) {
        cb.checked = false;
    });
}
function daConfirmar() {
    var dt  = document.getElementById('da-dt').value;
    var pct = parseInt(document.getElementById('da-pct').value, 10);

    if (!dt) {
        alert('Informe a data da depreciação.');
        return false;
    }
    if (isNaN(pct) || pct < 1 || pct > 100) {
        alert('Informe um percentual entre 1 e 100.');
        return false;
    }
    var marcados = document.querySelectorAll('.da-check-item:checked').length;
    if (marcados === 0) {
        alert('Selecione ao menos um item.');
        return false;
    }

    // Formata dd/mm/aaaa para o confirm
    var partes = dt.split('-');
    var dtFmt = partes.length === 3 ? (partes[2] + '/' + partes[1] + '/' + partes[0]) : dt;

    return confirm('Depreciar ' + marcados + ' item(ns) em ' + pct + '% com data ' + dtFmt + '?\n\nEsta ação cria uma nova linha em fin_pat_depreciacao para cada item selecionado.');
}
</script>

<?php
require_once __DIR__ . '/../lay/rodape.php';