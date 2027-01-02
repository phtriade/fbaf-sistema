<?php
// =========================================================================
// /fin/balanco.php — Balanço Patrimonial
//
// Acesso:
//   - TODOS os filiados logados (gate do _init.php) → aba "Baixar Balanços"
//   - Presidencia ou Financa → aba "Gerar Relatório de Balanço" + aba "Fechar"
//   - Financa               → pode fechar/reabrir ano
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_balanco.php';
require_once __DIR__ . '/../sys/fn_log.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$podeGerarRelatorio = fin_pode('balanco_gerar', 'ver');   // Presidencia ou Financa
$podeFecharAno      = fin_pode('balanco_fechar', 'ver');  // Financa

// -------------------------------------------------------------------------
// POST — alternar fechado/aberto do ano
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/balanco.php?tab=fechar', true, 303);
        exit;
    }

    if (!$podeFecharAno) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sem permissão para alterar o bloqueio do ano.'];
        header('Location: /fin/balanco.php?tab=fechar', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'fechar_ano' || $action === 'reabrir_ano') {
        $ano = (int) ($_POST['ano'] ?? 0);
        if ($ano < 2000 || $ano > 2100) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Ano inválido.'];
            header('Location: /fin/balanco.php?tab=fechar', true, 303);
            exit;
        }

        $fechar = ($action === 'fechar_ano');

        if ($fechar) {
            $bal = calcularBalanco($ano);
            if (!$bal['consistente']) {
                $_SESSION['flash'] = [
                    'tipo'  => 'danger',
                    'texto' => "Não é possível fechar $ano: balanço inconsistente (ativo = R$ "
                             . number_format($bal['ativo']['total'], 2, ',', '.')
                             . ", passivo = R$ "
                             . number_format($bal['passivo']['total'], 2, ',', '.') . ").",
                ];
                header('Location: /fin/balanco.php?tab=fechar', true, 303);
                exit;
            }
        }

        if (fecharAno($ano, $fechar)) {
            @gravaLog(usuario_id(), null, $fechar ? 'BAL_CLOSE' : 'BAL_OPEN',
                ($fechar ? 'Fechou' : 'Reabriu') . " o ano $ano");
            $_SESSION['flash'] = [
                'tipo'  => 'success',
                'texto' => ($fechar ? "Ano $ano fechado. Novas movimentações serão bloqueadas."
                                    : "Ano $ano reaberto."),
            ];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Falha ao alterar o estado do ano $ano."];
        }
        header('Location: /fin/balanco.php?tab=fechar', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/balanco.php', true, 303);
    exit;
}

// -------------------------------------------------------------------------
// GET — determina a aba ativa e o ano selecionado
// -------------------------------------------------------------------------
$tab = $_GET['tab'] ?? 'baixar';
if (!in_array($tab, ['baixar', 'relatorio', 'fechar'], true)) $tab = 'baixar';

if ($tab === 'relatorio' && !$podeGerarRelatorio) $tab = 'baixar';
if ($tab === 'fechar' && !$podeFecharAno) $tab = 'baixar';

$anos = anosBalancoDisponiveis();

$anoRel = null;
if ($tab === 'relatorio') {
    $anoParam = $_GET['ano'] ?? '';
    if (ctype_digit((string) $anoParam)) {
        $anoRel = (int) $anoParam;
        if ($anoRel < 2000 || $anoRel > 2100) $anoRel = null;
    }
}

$balRel = $anoRel !== null ? calcularBalanco($anoRel) : null;
$balancosFechados = listaBalancosFechados();

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Balanço Patrimonial — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
require_once __DIR__ . '/../lay/topo_federacao.php';
fed_topo('painel', '/fin/balanco.php', '/fin/painel.php');
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <h1 class="u-mt-0">Balanço Patrimonial</h1>

    <nav class="bal-tabs">
        <a href="/fin/balanco.php?tab=baixar" class="bal-tab <?= $tab === 'baixar' ? 'active' : '' ?>">
            📄 Baixar Balanços
        </a>
        <?php if ($podeGerarRelatorio): ?>
            <a href="/fin/balanco.php?tab=relatorio" class="bal-tab <?= $tab === 'relatorio' ? 'active' : '' ?>">
                📊 Gerar Relatório de Balanço
            </a>
        <?php endif; ?>
        <?php if ($podeFecharAno): ?>
            <a href="/fin/balanco.php?tab=fechar" class="bal-tab <?= $tab === 'fechar' ? 'active' : '' ?>">
                🔒 Fechar / Reabrir Ano
            </a>
        <?php endif; ?>
    </nav>

    <?php /* ============== ABA 1: BAIXAR ============== */ ?>
    <?php if ($tab === 'baixar'): ?>
        <p class="muted">Baixe os balanços patrimoniais já aprovados e assinados pela diretoria.</p>

        <?php if (empty($balancosFechados)): ?>
            <p class="muted">Nenhum balanço fechado disponível para download.</p>
        <?php else: ?>
            <div class="bal-lista">
                <?php foreach ($balancosFechados as $b): ?>
                    <div class="bal-lista-item">
                        <strong>Balanço <?= (int) $b['ano'] ?></strong>
                        <?php if (!empty($b['doc']) && is_file(dirname(__DIR__) . $b['doc'])): ?>
                            <a href="<?= htmlspecialchars($b['doc'], ENT_QUOTES, 'UTF-8') ?>"
                               target="_blank" rel="noopener" class="btn btn-sm">⬇ Baixar PDF</a>
                        <?php else: ?>
                            <span class="muted u-fs-sm">PDF não gerado</span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php /* ============== ABA 2: RELATÓRIO ============== */ ?>
    <?php if ($tab === 'relatorio' && $podeGerarRelatorio): ?>
        <form method="get" action="/fin/balanco.php" class="u-flex u-gap-10 u-flex-align-end u-flex-wrap">
            <input type="hidden" name="tab" value="relatorio">
            <div>
                <label for="f-ano" class="c-field__label">Ano do balanço</label>
                <select id="f-ano" name="ano" data-auto-submit class="fin-ano-select">
                    <option value="">— Selecione —</option>
                    <?php foreach ($anos as $a): ?>
                        <option value="<?= (int) $a ?>" <?= ((int) $a === $anoRel) ? 'selected' : '' ?>><?= (int) $a ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <noscript><button type="submit" class="btn btn-sm">Ir</button></noscript>
        </form>

        <?php if ($balRel === null): ?>
            <p class="muted u-mt-16">Escolha um ano acima para gerar o relatório do balanço.</p>
        <?php else: ?>
            <?php
            $okSaldo  = $balRel['consistente'];
            $saldoStr = ($balRel['saldo'] < 0 ? '-R$ ' : 'R$ ') . number_format(abs($balRel['saldo']), 2, ',', '.');
            ?>
            <div class="bal-saldo <?= $okSaldo ? 'ok' : 'err' ?>">
                <span>
                    <?php if ($okSaldo): ?>
                        ✅ Balanço consistente — Ativo + Passivo = 0.
                    <?php else: ?>
                        ⚠ Balanço <strong>inconsistente</strong>: diferença de <strong><?= htmlspecialchars($saldoStr, ENT_QUOTES, 'UTF-8') ?></strong> entre Ativo e Passivo.
                        Corrija as movimentações antes de gerar o PDF.
                    <?php endif; ?>
                </span>
                <span class="muted u-fs-md">
                    Saldo: <?= htmlspecialchars($saldoStr, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>

            <div class="bal-wrap">
                <!-- ATIVO -->
                <div class="bal-bloco">
                    <div class="bal-bloco-head">
                        <span>ATIVO</span>
                        <span class="valor">R$ <?= number_format($balRel['ativo']['total'], 2, ',', '.') ?></span>
                    </div>

                    <div class="bal-divisao">Circulante</div>
                    <?php if (empty($balRel['ativo']['circulante'])): ?>
                        <div class="bal-itens"><span class="muted">—</span></div>
                    <?php else: foreach ($balRel['ativo']['circulante'] as $cat): ?>
                        <div class="bal-cat">
                            <span><?= htmlspecialchars($cat['categoria'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="valor">R$ <?= number_format($cat['total'], 2, ',', '.') ?></span>
                        </div>
                        <div class="bal-itens">
                            <?php foreach ($cat['itens'] as $it): ?>
                                <div class="bal-item">
                                    <span><?= htmlspecialchars($it['item'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="valor">R$ <?= number_format($it['valor'], 2, ',', '.') ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; endif; ?>

                    <div class="bal-divisao">Não Circulante</div>
                    <?php if (empty($balRel['ativo']['nao_circulante'])): ?>
                        <div class="bal-itens"><span class="muted">—</span></div>
                    <?php else: foreach ($balRel['ativo']['nao_circulante'] as $cat): ?>
                        <div class="bal-cat">
                            <span><?= htmlspecialchars($cat['categoria'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="valor">R$ <?= number_format($cat['total'], 2, ',', '.') ?></span>
                        </div>
                        <div class="bal-itens">
                            <?php foreach ($cat['itens'] as $it): ?>
                                <div class="bal-item">
                                    <span><?= htmlspecialchars($it['item'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="valor">R$ <?= number_format($it['valor'], 2, ',', '.') ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; endif; ?>
                </div>

                <!-- PASSIVO -->
                <div class="bal-bloco">
                    <div class="bal-bloco-head">
                        <span>PASSIVO</span>
                        <span class="valor">R$ <?= number_format($balRel['passivo']['total'], 2, ',', '.') ?></span>
                    </div>

                    <div class="bal-divisao">Circulante</div>
                    <?php if (empty($balRel['passivo']['circulante'])): ?>
                        <div class="bal-itens"><span class="muted">—</span></div>
                    <?php else: foreach ($balRel['passivo']['circulante'] as $cat): ?>
                        <div class="bal-cat">
                            <span><?= htmlspecialchars($cat['categoria'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="valor">R$ <?= number_format($cat['total'], 2, ',', '.') ?></span>
                        </div>
                        <div class="bal-itens">
                            <?php foreach ($cat['itens'] as $it): ?>
                                <div class="bal-item">
                                    <span><?= htmlspecialchars($it['item'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="valor">R$ <?= number_format($it['valor'], 2, ',', '.') ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; endif; ?>

                    <div class="bal-divisao">Não Circulante</div>
                    <?php if (empty($balRel['passivo']['nao_circulante'])): ?>
                        <div class="bal-itens"><span class="muted">—</span></div>
                    <?php else: foreach ($balRel['passivo']['nao_circulante'] as $cat): ?>
                        <div class="bal-cat">
                            <span><?= htmlspecialchars($cat['categoria'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="valor">R$ <?= number_format($cat['total'], 2, ',', '.') ?></span>
                        </div>
                        <div class="bal-itens">
                            <?php foreach ($cat['itens'] as $it): ?>
                                <div class="bal-item">
                                    <span><?= htmlspecialchars($it['item'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="valor">R$ <?= number_format($it['valor'], 2, ',', '.') ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>

            <div class="c-form-actions">
                <?php if ($okSaldo): ?>
                    <a href="/fin/balanco_pdf.php?ano=<?= (int) $anoRel ?>" class="btn" target="_blank" rel="noopener">
                        📄 Gerar PDF
                    </a>
                <?php else: ?>
                    <button type="button" class="btn" disabled title="Balanço inconsistente — corrija antes de gerar o PDF">
                        📄 Gerar PDF
                    </button>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php /* ============== ABA 3: FECHAR / REABRIR ============== */ ?>
    <?php if ($tab === 'fechar' && $podeFecharAno): ?>
        <p class="muted">
            Ao <strong>fechar</strong> um ano, novas movimentações (incluindo edição e exclusão)
            daquele ano ficam bloqueadas pelo banco. O balanço precisa estar consistente para fechar.
        </p>

        <table class="bal-fechar-table">
            <thead>
                <tr>
                    <th>Ano</th>
                    <th>Estado</th>
                    <th class="u-text-right">Ação</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($anos as $a):
                    $bal = getBalanco($a);
                    $fechado = ($bal['fechado'] ?? 'N') === 'S';
                    $consistente = calcularBalanco($a)['consistente'];
                ?>
                    <tr>
                        <td><strong><?= (int) $a ?></strong></td>
                        <td>
                            <span class="bal-estado <?= $fechado ? 'fechado' : 'aberto' ?>">
                                <?= $fechado ? 'Fechado' : 'Aberto' ?>
                            </span>
                            <?php if ($fechado && !empty($bal['doc'])): ?>
                                <small class="muted u-ml-6">PDF gerado</small>
                            <?php endif; ?>
                        </td>
                        <td class="u-text-right">
                            <?php if ($fechado): ?>
                                <form method="post" class="u-inline"
                                      data-confirm="<?= htmlspecialchars(
                                          "Reabrir o ano " . (int) $a . "?\n\nMovimentações voltarão a ser permitidas.",
                                          ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="reabrir_ano">
                                    <input type="hidden" name="ano" value="<?= (int) $a ?>">
                                    <button type="submit" class="btn btn-sm btn-secondary">🔓 Reabrir</button>
                                </form>
                            <?php else: ?>
                                <form method="post" class="u-inline"
                                      data-confirm="<?= htmlspecialchars(
                                          "Fechar o ano " . (int) $a . "?\n\n"
                                          . (!$consistente
                                              ? "ATENÇÃO: o balanço de {$a} está inconsistente. O fechamento será bloqueado."
                                              : "Após fechar, novas movimentações deste ano serão bloqueadas."),
                                          ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="fechar_ano">
                                    <input type="hidden" name="ano" value="<?= (int) $a ?>">
                                    <button type="submit" class="btn btn-sm" <?= $consistente ? '' : 'disabled' ?>>🔒 Fechar</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';