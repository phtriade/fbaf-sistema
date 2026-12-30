<?php
// =========================================================================
// /fin/auditoria.php — Auditoria do patrimônio (prestação de contas)
//
// Acesso: Conselho ou Financa (fin_exigir('patrimonio','ver'))
// CSS/JS: /lay/layout_fin.css e /lay/layout_fin.js (auto-loaded)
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

const AUD_SITUACOES_VALIDAS = ['Ativo', 'Avariado'];

function _aud_situacaoValida(?string $s): bool
{
    return in_array((string) $s, AUD_SITUACOES_VALIDAS, true);
}

function _aud_ultimaDep(array $pat, int $idPatrimonio): array
{
    $deps = listaPatDepreciacao($idPatrimonio);
    if (is_array($deps) && !empty($deps)) {
        $d = $deps[0];
        return [
            'qtd'    => (int) ($d['atualQtd'] ?? 0),
            'valor'  => (float) ($d['atualValor'] ?? 0),
            'dt'     => (string) ($d['dt'] ?? ''),
            'temDep' => true,
        ];
    }
    return [
        'qtd'    => (int) ($pat['qtdIni'] ?? 0),
        'valor'  => (float) ($pat['valorIni'] ?? 0),
        'dt'     => null,
        'temDep' => false,
    ];
}

function _aud_ultimaAuditoria(int $idPatrimonio): ?array
{
    $hist = listaPatAuditoriaDoPatrimonio($idPatrimonio);
    if (!is_array($hist) || empty($hist)) return null;
    return $hist[0];
}

// -------------------------------------------------------------------------
// POST
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/auditoria.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';
    $idUsuarioSel = (int) ($_POST['idUsuario'] ?? 0);

    if ($action === 'pedir' && $podeEditar) {
        $idPat = (int) ($_POST['idPatrimonio'] ?? 0);
        if ($idUsuarioSel <= 0 || $idPat <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Usuário ou patrimônio inválido.'];
        } else {
            $pat = getPatrimonio($idPat);
            if ($pat === false) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Patrimônio não encontrado.'];
            } elseif ((int) ($pat['idUsuario'] ?? 0) !== $idUsuarioSel) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Patrimônio não pertence ao usuário selecionado.'];
            } elseif (!_aud_situacaoValida((string) ($pat['situacao'] ?? ''))) {
                $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Só é possível pedir prestação de patrimônios Ativo ou Avariado.'];
            } else {
                $hoje  = date('Y-m-d');
                $dtFim = date('Y-m-d', strtotime('+30 days'));
                $id = gravaPatAuditoria([
                    'idUsuario'    => $idUsuarioSel,
                    'idPatrimonio' => $idPat,
                    'dtIni'        => $hoje,
                    'dtFim'        => $dtFim,
                    'status'       => 'Pendente',
                ]);
                if ($id !== false) {
                    @gravaLog(usuario_id(), null, 'PAT_AUD_PED', "Pediu prestação do patrimônio $idPat (usuário $idUsuarioSel, auditoria $id)");
                    $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Prestação pedida (ID $id). Prazo: " . date('d/m/Y', strtotime($dtFim)) . "."];
                } else {
                    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível criar o pedido (já existe pendência aberta?).'];
                }
            }
        }
        header('Location: /fin/auditoria.php?idUsuario=' . $idUsuarioSel, true, 303);
        exit;
    }

    if ($action === 'pedir_todos' && $podeEditar) {
        if ($idUsuarioSel <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Selecione um usuário primeiro.'];
            header('Location: /fin/auditoria.php', true, 303);
            exit;
        }
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids) || empty($ids)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Nenhum item para solicitar.'];
            header('Location: /fin/auditoria.php?idUsuario=' . $idUsuarioSel, true, 303);
            exit;
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $hoje  = date('Y-m-d');
        $dtFim = date('Y-m-d', strtotime('+30 days'));

        $okCount = 0; $skipCount = 0; $failCount = 0;
        foreach ($ids as $idPat) {
            if ($idPat <= 0) { $failCount++; continue; }
            $pat = getPatrimonio($idPat);
            if ($pat === false) { $failCount++; continue; }
            if ((int) ($pat['idUsuario'] ?? 0) !== $idUsuarioSel) { $failCount++; continue; }
            if (!_aud_situacaoValida((string) ($pat['situacao'] ?? ''))) { $skipCount++; continue; }
            $id = gravaPatAuditoria([
                'idUsuario'    => $idUsuarioSel,
                'idPatrimonio' => $idPat,
                'dtIni'        => $hoje,
                'dtFim'        => $dtFim,
                'status'       => 'Pendente',
            ]);
            if ($id !== false) $okCount++;
            else if (patAuditoriaAbertaDoPatrimonio($idPat) !== null) $skipCount++;
            else $failCount++;
        }

        if ($okCount > 0) {
            @gravaLog(usuario_id(), null, 'PAT_AUD_PED_TODOS',
                "Pediu prestação em lote para usuário $idUsuarioSel: $okCount ok, $skipCount ignorados, $failCount falhas");
        }
        $msg = "$okCount pedido(s) criado(s).";
        if ($skipCount > 0) $msg .= " $skipCount ignorado(s).";
        if ($failCount > 0) $msg .= " $failCount falha(s).";
        $_SESSION['flash'] = [
            'tipo'  => ($failCount > 0) ? 'warning' : (($okCount > 0) ? 'success' : 'warning'),
            'texto' => $msg,
        ];
        header('Location: /fin/auditoria.php?idUsuario=' . $idUsuarioSel, true, 303);
        exit;
    }

    if ($action === 'cancelar' && $podeEditar) {
        $idAud = (int) ($_POST['idAuditoria'] ?? 0);
        if ($idAud <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } elseif (apagaPatAuditoria($idAud)) {
            @gravaLog(usuario_id(), null, 'PAT_AUD_CANC', "Cancelou pedido de prestação (auditoria $idAud)");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Pedido $idAud cancelado."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível cancelar o pedido $idAud."];
        }
        header('Location: /fin/auditoria.php?idUsuario=' . $idUsuarioSel, true, 303);
        exit;
    }

    if ($action === 'aprovar' && $podeEditar) {
        $idAud = (int) ($_POST['idAuditoria'] ?? 0);
        if ($idAud <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } else {
            $aud = getPatAuditoria($idAud);
            if ($aud === false) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Auditoria não encontrada.'];
            } elseif ((string) $aud['status'] !== 'Aguardando') {
                $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Só é possível aprovar pedidos com status Aguardando.'];
            } else {
                $ok = atualizaPatAuditoria($idAud, ['status' => 'Aprovado', 'dtFim' => date('Y-m-d')]);
                if ($ok) {
                    @gravaLog(usuario_id(), null, 'PAT_AUD_APROV', "Aprovou auditoria $idAud");
                    $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Pedido $idAud aprovado."];
                } else {
                    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível aprovar o pedido $idAud."];
                }
            }
        }
        header('Location: /fin/auditoria.php?idUsuario=' . $idUsuarioSel, true, 303);
        exit;
    }

    if ($action === 'reprovar' && $podeEditar) {
        $idAud = (int) ($_POST['idAuditoria'] ?? 0);
        if ($idAud <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } else {
            $aud = getPatAuditoria($idAud);
            if ($aud === false) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Auditoria não encontrada.'];
            } elseif ((string) $aud['status'] !== 'Aguardando') {
                $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Só é possível reprovar pedidos com status Aguardando.'];
            } else {
                $ok = atualizaPatAuditoria($idAud, ['status' => 'Reprovado', 'dtFim' => date('Y-m-d')]);
                if ($ok) {
                    @gravaLog(usuario_id(), null, 'PAT_AUD_REPROV', "Reprovou auditoria $idAud");
                    $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Pedido $idAud reprovado."];
                } else {
                    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível reprovar o pedido $idAud."];
                }
            }
        }
        header('Location: /fin/auditoria.php?idUsuario=' . $idUsuarioSel, true, 303);
        exit;
    }

    if ($action === 'adiar' && $podeEditar) {
        $idAud = (int) ($_POST['idAuditoria'] ?? 0);
        if ($idAud <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } else {
            $aud = getPatAuditoria($idAud);
            if ($aud === false) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Auditoria não encontrada.'];
            } elseif ((string) $aud['status'] !== 'Vencido') {
                $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Só é possível adiar pedidos com status Vencido.'];
            } else {
                $dtFim = date('Y-m-d', strtotime('+15 days'));
                $ok = atualizaPatAuditoria($idAud, ['status' => 'Adiado', 'dtFim' => $dtFim]);
                if ($ok) {
                    @gravaLog(usuario_id(), null, 'PAT_AUD_ADI', "Adiou auditoria $idAud por 15 dias (novo dtFim $dtFim)");
                    $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Pedido $idAud adiado. Novo prazo: " . date('d/m/Y', strtotime($dtFim)) . "."];
                } else {
                    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível adiar o pedido $idAud."];
                }
            }
        }
        header('Location: /fin/auditoria.php?idUsuario=' . $idUsuarioSel, true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/auditoria.php?idUsuario=' . $idUsuarioSel, true, 303);
    exit;
}

// -------------------------------------------------------------------------
// GET
// -------------------------------------------------------------------------
$idUsuarioSel = isset($_GET['idUsuario']) ? (int) $_GET['idUsuario'] : 0;
if ($idUsuarioSel < 0) $idUsuarioSel = 0;

$usuariosComPat = [];
try {
    $sql = 'SELECT u.ID, u.nome, u.curto
              FROM cad_usuario u
             WHERE EXISTS (
                 SELECT 1 FROM fin_patrimonio p
                  WHERE p.idUsuario = u.ID
                    AND p.situacao IN ("Ativo", "Avariado")
             )
             ORDER BY u.nome ASC';
    $stmt = db()->query($sql);
    while ($r = $stmt->fetch()) $usuariosComPat[] = $r;
} catch (PDOException $e) {
    app_log('[auditoria::usuariosComPat] ' . $e->getMessage(), 'ERRO');
}

$blocoSemPendencia = [];
$blocoPendentes    = [];
$blocoAguardando   = [];
$blocoReprovVenc   = [];

if ($idUsuarioSel > 0) {
    $pats = listaPatrimonio(null, null, $idUsuarioSel, null, null, null);
    if (!is_array($pats)) $pats = [];

    foreach ($pats as $p) {
        if (!_aud_situacaoValida((string) ($p['situacao'] ?? ''))) continue;
        $idPat  = (int) $p['ID'];
        $ultAud = _aud_ultimaAuditoria($idPat);

        $ehLivre = false;
        if ($ultAud === null) $ehLivre = true;
        else {
            $st = (string) ($ultAud['status'] ?? '');
            if (in_array($st, ['Aprovado', 'Reprovado', 'Vencido'], true)) $ehLivre = true;
        }
        if ($ehLivre) {
            $blocoSemPendencia[] = ['pat' => $p, 'ultDep' => _aud_ultimaDep($p, $idPat)];
        }
    }

    $auds = listaPatAuditoria($idUsuarioSel, null, null, null, null);
    if (!is_array($auds)) $auds = [];
    foreach ($auds as $a) {
        $st = (string) ($a['status'] ?? '');
        $idPat = (int) ($a['idPatrimonio'] ?? 0);
        $pat = getPatrimonio($idPat);
        if ($pat === false) continue;
        if (!_aud_situacaoValida((string) ($pat['situacao'] ?? ''))) continue;

        $item = ['aud' => $a, 'pat' => $pat, 'ultDep' => _aud_ultimaDep($pat, $idPat)];
        if (in_array($st, ['Pendente', 'Adiado'], true)) $blocoPendentes[] = $item;
        elseif ($st === 'Aguardando') $blocoAguardando[] = $item;
        elseif (in_array($st, ['Reprovado', 'Vencido'], true)) $blocoReprovVenc[] = $item;
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Auditoria — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <?php fin_render_menu('/fin/patrimonio.php'); ?>

    <div class="fin-submenu">
        <form method="get" action="/fin/auditoria.php" class="u-flex u-gap-12 u-flex-align-end u-flex-wrap">
            <div class="form-field">
                <label for="aud-usuario" class="c-field__label">Usuário:</label>
                <select id="aud-usuario" name="idUsuario" data-auto-submit class="fin-ano-select">
                    <option value="0" <?= $idUsuarioSel === 0 ? 'selected' : '' ?>>— Nenhum —</option>
                    <?php foreach ($usuariosComPat as $u):
                        $lbl = !empty($u['curto']) ? $u['curto'] . ' — ' . $u['nome'] : (string) $u['nome'];
                    ?>
                        <option value="<?= (int) $u['ID'] ?>" <?= ((int) $u['ID'] === $idUsuarioSel) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($lbl, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <noscript><button type="submit" class="btn btn-sm">Ir</button></noscript>
        </form>

        <div class="spacer"></div>
        <a href="/fin/patrimonio.php" class="btn btn-secondary">← Voltar</a>
    </div>

    <p class="muted u-fs-md u-m-0">
        Selecione um usuário para ver os patrimônios e gerir os pedidos de prestação de contas.
        Apenas patrimônios <strong>Ativo</strong> ou <strong>Avariado</strong> são exibidos.
    </p>
</section>

<?php if ($idUsuarioSel <= 0): ?>
    <section class="card">
        <p class="muted u-m-0">Nenhum usuário selecionado. Escolha um usuário no combo acima.</p>
    </section>
<?php else: ?>

    <section class="card fin-bloco-livre">
        <div class="fin-bloco-head">
            <h2 class="fin-bloco-titulo">
                Sem pendência / liberados
                <span class="cont">(<?= count($blocoSemPendencia) ?> item(ns))</span>
            </h2>
            <?php if ($podeEditar && !empty($blocoSemPendencia)): ?>
                <form method="post" class="u-inline"
                      data-confirm="Solicitar prestação de contas de TODOS os <?= count($blocoSemPendencia) ?> item(ns) do bloco?&#10;&#10;Será criado um pedido (status Pendente, prazo 30 dias) para cada item.">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="pedir_todos">
                    <input type="hidden" name="idUsuario" value="<?= (int) $idUsuarioSel ?>">
                    <?php foreach ($blocoSemPendencia as $it): ?>
                        <input type="hidden" name="ids[]" value="<?= (int) $it['pat']['ID'] ?>">
                    <?php endforeach; ?>
                    <button type="submit" class="btn btn-sm">📨 Solicitar de Todos</button>
                </form>
            <?php endif; ?>
        </div>

        <?php if (empty($blocoSemPendencia)): ?>
            <p class="muted u-m-0">Nenhum patrimônio disponível para pedido.</p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th class="u-w-140 u-text-right">Qtd atual</th>
                        <th class="u-w-160 u-text-right">Valor atual</th>
                        <?php if ($podeEditar): ?><th class="u-w-180 u-text-right">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($blocoSemPendencia as $it):
                        $pat   = $it['pat'];
                        $idPat = (int) $pat['ID'];
                        $nome  = (string) ($pat['nome'] ?? '—');
                        $dep   = $it['ultDep'];
                        $msgConf = "Pedir prestação de contas do patrimônio ID $idPat ($nome)?" . "\n\nPrazo: 30 dias a partir de hoje.";
                    ?>
                        <tr>
                            <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="u-text-right u-nowrap"><?= (int) $dep['qtd'] ?></td>
                            <td class="u-text-right u-nowrap">R$ <?= number_format((float) $dep['valor'], 2, ',', '.') ?></td>
                            <?php if ($podeEditar): ?>
                                <td class="u-text-right u-nowrap">
                                    <form method="post" class="u-inline"
                                          data-confirm="<?= htmlspecialchars($msgConf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="pedir">
                                        <input type="hidden" name="idUsuario" value="<?= (int) $idUsuarioSel ?>">
                                        <input type="hidden" name="idPatrimonio" value="<?= $idPat ?>">
                                        <button type="submit" class="fin-btn-icon ok">📨 Pedir Prestação</button>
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
            Pendentes / Adiados
            <span class="cont">(<?= count($blocoPendentes) ?> item(ns))</span>
        </h2>

        <?php if (empty($blocoPendentes)): ?>
            <p class="muted u-m-0">Nenhum pedido pendente ou adiado.</p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th class="u-w-140 u-text-right">Qtd atual</th>
                        <th class="u-w-160 u-text-right">Valor atual</th>
                        <th class="u-w-110">Status</th>
                        <?php if ($podeEditar): ?><th class="u-w-180 u-text-right">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($blocoPendentes as $it):
                        $a     = $it['aud'];
                        $idAud = (int) $a['ID'];
                        $pat   = $it['pat'];
                        $nome  = $pat !== null ? (string) ($pat['nome'] ?? '—') : '—';
                        $dep   = $it['ultDep'];
                        $st    = (string) ($a['status'] ?? '');
                        $stCls = 'fin-status-' . strtolower($st);
                        $msgC  = "Cancelar o pedido de prestação ID $idAud?" . "\n\nA linha será apagada de fin_pat_auditoria.";
                    ?>
                        <tr>
                            <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="u-text-right u-nowrap"><?= (int) $dep['qtd'] ?></td>
                            <td class="u-text-right u-nowrap">R$ <?= number_format((float) $dep['valor'], 2, ',', '.') ?></td>
                            <td><span class="lay-badge <?= $stCls ?>"><?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?></span></td>
                            <?php if ($podeEditar): ?>
                                <td class="u-text-right u-nowrap">
                                    <div class="fin-acoes-btns">
                                        <form method="post" class="u-inline"
                                              data-confirm="<?= htmlspecialchars($msgC, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="cancelar">
                                            <input type="hidden" name="idUsuario" value="<?= (int) $idUsuarioSel ?>">
                                            <input type="hidden" name="idAuditoria" value="<?= $idAud ?>">
                                            <button type="submit" class="fin-btn-icon danger">🗑 Cancelar Pedido</button>
                                        </form>
                                    </div>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="card fin-bloco-aguard">
        <h2 class="fin-bloco-titulo">
            Aguardando
            <span class="cont">(<?= count($blocoAguardando) ?> item(ns))</span>
        </h2>

        <?php if (empty($blocoAguardando)): ?>
            <p class="muted u-m-0">Nenhum pedido aguardando aprovação/reprovação.</p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th class="u-w-140 u-text-right">Qtd atual</th>
                        <th class="u-w-160 u-text-right">Valor atual</th>
                        <th class="u-w-110">Status</th>
                        <?php if ($podeEditar): ?><th class="u-w-220 u-text-right">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($blocoAguardando as $it):
                        $a     = $it['aud'];
                        $idAud = (int) $a['ID'];
                        $pat   = $it['pat'];
                        $nome  = $pat !== null ? (string) ($pat['nome'] ?? '—') : '—';
                        $dep   = $it['ultDep'];
                        $st    = (string) ($a['status'] ?? '');
                        $msgAp = "Aprovar a prestação ID $idAud?";
                        $msgRp = "Reprovar a prestação ID $idAud?";
                    ?>
                        <tr>
                            <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="u-text-right u-nowrap"><?= (int) $dep['qtd'] ?></td>
                            <td class="u-text-right u-nowrap">R$ <?= number_format((float) $dep['valor'], 2, ',', '.') ?></td>
                            <td><span class="lay-badge fin-status-aguardando"><?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?></span></td>
                            <?php if ($podeEditar): ?>
                                <td class="u-text-right u-nowrap">
                                    <div class="fin-acoes-btns">
                                        <form method="post" class="u-inline"
                                              data-confirm="<?= htmlspecialchars($msgAp, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="aprovar">
                                            <input type="hidden" name="idUsuario" value="<?= (int) $idUsuarioSel ?>">
                                            <input type="hidden" name="idAuditoria" value="<?= $idAud ?>">
                                            <button type="submit" class="fin-btn-icon ok">✅ Aprovar</button>
                                        </form>
                                        <form method="post" class="u-inline"
                                              data-confirm="<?= htmlspecialchars($msgRp, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="reprovar">
                                            <input type="hidden" name="idUsuario" value="<?= (int) $idUsuarioSel ?>">
                                            <input type="hidden" name="idAuditoria" value="<?= $idAud ?>">
                                            <button type="submit" class="fin-btn-icon danger">❌ Reprovar</button>
                                        </form>
                                    </div>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="card fin-bloco-reprov">
        <h2 class="fin-bloco-titulo">
            Reprovados / Vencidos
            <span class="cont">(<?= count($blocoReprovVenc) ?> item(ns))</span>
        </h2>

        <?php if (empty($blocoReprovVenc)): ?>
            <p class="muted u-m-0">Nenhum pedido reprovado ou vencido.</p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th class="u-w-140 u-text-right">Qtd atual</th>
                        <th class="u-w-160 u-text-right">Valor atual</th>
                        <th class="u-w-110">Status</th>
                        <th class="u-w-110">Prazo</th>
                        <?php if ($podeEditar): ?><th class="u-w-140 u-text-right">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($blocoReprovVenc as $it):
                        $a     = $it['aud'];
                        $idAud = (int) $a['ID'];
                        $pat   = $it['pat'];
                        $nome  = $pat !== null ? (string) ($pat['nome'] ?? '—') : '—';
                        $dep   = $it['ultDep'];
                        $st    = (string) ($a['status'] ?? '');
                        $stCls = 'fin-status-' . strtolower($st);
                        $dtFim = (string) ($a['dtFim'] ?? '');
                        $dtFimFmt = $dtFim !== '' ? date('d/m/Y', strtotime($dtFim)) : '—';
                        $msgAd = "Adiar o pedido ID $idAud por mais 15 dias?" . "\n\nNovo prazo: hoje + 15 dias. Status muda para Adiado.";
                    ?>
                        <tr>
                            <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="u-text-right u-nowrap"><?= (int) $dep['qtd'] ?></td>
                            <td class="u-text-right u-nowrap">R$ <?= number_format((float) $dep['valor'], 2, ',', '.') ?></td>
                            <td><span class="lay-badge <?= $stCls ?>"><?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td><?= htmlspecialchars($dtFimFmt, ENT_QUOTES, 'UTF-8') ?></td>
                            <?php if ($podeEditar): ?>
                                <td class="u-text-right u-nowrap">
                                    <?php if ($st === 'Vencido'): ?>
                                        <form method="post" class="u-inline"
                                              data-confirm="<?= htmlspecialchars($msgAd, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="adiar">
                                            <input type="hidden" name="idUsuario" value="<?= (int) $idUsuarioSel ?>">
                                            <input type="hidden" name="idAuditoria" value="<?= $idAud ?>">
                                            <button type="submit" class="fin-btn-icon warn">⏳ Adiar</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="muted u-fs-xs">—</span>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

<?php endif; ?>

<?php
require_once __DIR__ . '/../lay/rodape.php';