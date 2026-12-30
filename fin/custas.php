<?php
// =========================================================================
// /fin/custas.php — Regime de Custas
//
// CSS do módulo: /lay/layout_fin.css (auto-loaded)
// JS do módulo:  /lay/layout_fin.js  (finCustasAbrirNovoItem)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_custa.php';
require_once __DIR__ . '/../sys/fn_log.php';

fin_exigir('custas', 'ver');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$podeEditar = fin_pode('custas', 'editar');

function _custas_num(string $v): ?float
{
    $v = trim($v);
    if ($v === '') return 0.0;
    $v = preg_replace('/[^\d,.\-]/', '', $v);
    if ($v === '' || $v === '-') return 0.0;
    if (strpos($v, ',') !== false && strpos($v, '.') !== false) {
        $v = str_replace('.', '', $v);
        $v = str_replace(',', '.', $v);
    } elseif (strpos($v, ',') !== false) {
        $v = str_replace(',', '.', $v);
    }
    if (!is_numeric($v)) return null;
    $f = (float) $v;
    if ($f < 0) return null;
    return round($f, 2);
}

function _custas_pct(string $v): ?int
{
    $v = trim($v);
    if ($v === '') return 0;
    if (!preg_match('/^\d{1,3}$/', $v)) return null;
    $n = (int) $v;
    if ($n > 100) return null;
    return $n;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/custas.php', true, 303);
        exit;
    }
    if (!$podeEditar) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sem permissão para alterar custas.'];
        header('Location: /fin/custas.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'criar_item') {
        $itemNovo = trim((string) ($_POST['itemNovo'] ?? ''));
        if ($itemNovo === '') {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Informe a descrição do novo item.'];
            header('Location: /fin/custas.php', true, 303);
            exit;
        }
        if (mb_strlen($itemNovo) > 100) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Item deve ter no máximo 100 caracteres.'];
            header('Location: /fin/custas.php', true, 303);
            exit;
        }
        $existente = getCustaPorItem($itemNovo);
        if ($existente !== null) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => "Já existe um item chamado \"$itemNovo\"."];
            header('Location: /fin/custas.php', true, 303);
            exit;
        }
        $id = gravaCusta(['item' => $itemNovo]);
        if ($id !== false) {
            @gravaLog(usuario_id(), null, 'CUSTA_INS', "Criou item de custa $id ($itemNovo)");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Item '$itemNovo' criado. Preencha os valores e clique em Salvar."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível criar o item.'];
        }
        header('Location: /fin/custas.php', true, 303);
        exit;
    }

    if ($action === 'salvar') {
        $itens = $_POST['itens'] ?? [];
        if (!is_array($itens) || empty($itens)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Nada para salvar.'];
            header('Location: /fin/custas.php', true, 303);
            exit;
        }

        $okCount  = 0;
        $errCount = 0;
        $detalhes = [];

        $validos = [];
        $lista = listaCustas();
        if (is_array($lista)) {
            foreach ($lista as $c) $validos[(int) $c['ID']] = true;
        }

        try {
            $pdo = db();
            $pdo->beginTransaction();

            foreach ($itens as $idStr => $vals) {
                $id = (int) $idStr;
                if ($id <= 0 || !isset($validos[$id])) {
                    $errCount++;
                    $detalhes[] = "ID $id: não existe";
                    continue;
                }

                $txBase = _custas_num((string) ($vals['txBase'] ?? '0'));
                if ($txBase === null) {
                    $errCount++;
                    $detalhes[] = "ID $id: txBase inválido";
                    continue;
                }

                $pcts = [];
                $erroPct = false;
                foreach (CUSTA_DESCONTOS as $campo) {
                    $p = _custas_pct((string) ($vals[$campo] ?? '0'));
                    if ($p === null) {
                        $erroPct = true;
                        $detalhes[] = "ID $id: $campo inválido";
                        break;
                    }
                    $pcts[$campo] = $p;
                }
                if ($erroPct) { $errCount++; continue; }

                $dadosUpd = array_merge(
                    ['txBase' => number_format($txBase, 2, '.', '')],
                    $pcts
                );

                if (atualizaCusta($id, $dadosUpd)) {
                    $okCount++;
                } else {
                    $errCount++;
                    $detalhes[] = "ID $id: falha ao gravar";
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            app_log('[custas::salvar] ' . $e->getMessage(), 'ERRO');
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Erro ao salvar as custas.'];
            header('Location: /fin/custas.php', true, 303);
            exit;
        }

        $msg = "$okCount item(ns) salvo(s).";
        if ($errCount > 0) {
            $msg .= " $errCount inválido(s)";
            if (!empty($detalhes)) {
                $msg .= ': ' . implode('; ', array_slice($detalhes, 0, 3))
                      . (count($detalhes) > 3 ? '…' : '');
            }
        }
        $_SESSION['flash'] = ['tipo' => $errCount > 0 ? 'warning' : 'success', 'texto' => $msg];
        @gravaLog(usuario_id(), null, 'CUSTA_SET', "Salvou $okCount custa(s)");
        header('Location: /fin/custas.php', true, 303);
        exit;
    }

    if ($action === 'limpar') {
        if (apagaCustasTodas()) {
            @gravaLog(usuario_id(), null, 'CUSTA_CLR', 'Limpou todas as custas');
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Todas as custas foram limpas.'];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível limpar as custas.'];
        }
        header('Location: /fin/custas.php', true, 303);
        exit;
    }

    if ($action === 'apagar_item') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } elseif (apagaCusta($id)) {
            @gravaLog(usuario_id(), null, 'CUSTA_DEL', "Removeu item de custa ID $id");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Item ID $id removido."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível remover o item ID $id."];
        }
        header('Location: /fin/custas.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/custas.php', true, 303);
    exit;
}

$custas = listaCustas();
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Regime de Custas — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <div class="custas-header">
        <div>
            <h1 class="u-mb-4">Regime de Custas</h1>
            <p class="muted u-m-0">
                Taxa base e descontos por item. Aplica-se o maior desconto entre as regras;
                à vista soma-se o percentual configurado na coluna À Vista (limite 100%).
            </p>
        </div>
        <a href="/fin/painel.php" class="btn btn-secondary btn-sm">← Voltar</a>
    </div>
</section>

<section class="card">
    <?php fin_render_menu('/fin/custas.php'); ?>

    <div class="custas-toolbar">
        <div class="custas-toolbar-left">
            <strong class="u-fs-lg">Itens cadastrados</strong>
            <span class="muted u-fs-sm2">
                <?= is_array($custas) ? count($custas) : 0 ?> item(ns)
            </span>
        </div>
        <div class="custas-toolbar-right">
            <?php if ($podeEditar): ?>
                <button type="button" class="btn" onclick="finCustasAbrirNovoItem()">➕ Criar item</button>
                <button type="submit" form="form-salvar-custas" class="btn">💾 Salvar</button>
                <button type="submit" form="form-limpar-custas" class="btn btn-secondary">🧹 Limpar</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($custas === false): ?>
        <div class="alert alert-danger">Erro ao carregar custas. Verifique /log/app.log.</div>
    <?php elseif (empty($custas)): ?>
        <p class="muted u-mt-8">
            Nenhum item cadastrado.
            <?php if ($podeEditar): ?>Clique em <strong>Criar item</strong> para começar.<?php endif; ?>
        </p>
    <?php else: ?>
        <form id="form-salvar-custas" method="post" action="/fin/custas.php">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="salvar">

            <div class="custas-table-wrap">
            <table class="custas-table">
                <thead>
                    <tr>
                        <th class="u-text-left">Item</th>
                        <th>Taxa Base (R$)</th>
                        <th>Proj.<span class="th-help">Social</span></th>
                        <th>Sub<span class="th-help">18</span></th>
                        <th>60+<span class="th-help">Anos</span></th>
                        <th>Para<span class="th-help">tleta</span></th>
                        <th>À<span class="th-help">Vista</span></th>
                        <th>Presi<span class="th-help">dência</span></th>
                        <th>Conse<span class="th-help">lho</span></th>
                        <?php if ($podeEditar): ?>
                            <th>Ações</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($custas as $c):
                        $id      = (int) $c['ID'];
                        $txBase  = number_format((float) $c['txBase'], 2, ',', '.');
                    ?>
                        <tr>
                            <td class="item-col"><?= htmlspecialchars((string) $c['item'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="num">
                                <?php if ($podeEditar): ?>
                                    <input type="text" name="itens[<?= $id ?>][txBase]"
                                           value="<?= htmlspecialchars($txBase, ENT_QUOTES, 'UTF-8') ?>"
                                           inputmode="decimal" placeholder="0,00">
                                <?php else: ?>
                                    R$ <?= htmlspecialchars($txBase, ENT_QUOTES, 'UTF-8') ?>
                                <?php endif; ?>
                            </td>

                            <?php
                            $descontos = [
                                'seProjetoSocial' => 'Projeto Social',
                                'seSub18'         => 'Sub 18',
                                'se60Mais'        => '60 anos ou mais',
                                'seParatleta'     => 'Paratleta',
                                'seVista'         => 'À vista (somado ao maior desconto)',
                                'sePresidencia'   => 'Presidência',
                                'seConselho'      => 'Conselho',
                            ];
                            foreach ($descontos as $campo => $label):
                                $pct = (int) ($c[$campo] ?? 0);
                            ?>
                                <td class="pct">
                                    <?php if ($podeEditar): ?>
                                        <input type="text"
                                               name="itens[<?= $id ?>][<?= $campo ?>]"
                                               value="<?= htmlspecialchars((string) $pct, ENT_QUOTES, 'UTF-8') ?>"
                                               inputmode="numeric" maxlength="3"
                                               title="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>">
                                    <?php else: ?>
                                        <?= $pct ?>%
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>

                            <?php if ($podeEditar): ?>
                                <td class="acao">
                                    <button type="submit"
                                            form="form-del-item-<?= $id ?>"
                                            class="btn btn-sm btn-danger"
                                            title="Apagar item">
                                        🗑
                                    </button>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </form>

        <?php if ($podeEditar): ?>
            <?php foreach ($custas as $c):
                $msgDelItem = 'Apagar o item "' . (string) $c['item'] . '"?';
            ?>
                <form id="form-del-item-<?= (int) $c['ID'] ?>" method="post" action="/fin/custas.php" class="u-hidden"
                      data-confirm="<?= htmlspecialchars($msgDelItem, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="apagar_item">
                    <input type="hidden" name="id" value="<?= (int) $c['ID'] ?>">
                </form>
            <?php endforeach; ?>

            <?php
            $msgLimpar = "Limpar TODAS as custas cadastradas?\n\nEsta ação não pode ser desfeita.";
            ?>
            <form id="form-limpar-custas" method="post" action="/fin/custas.php" class="u-hidden"
                  data-confirm="<?= htmlspecialchars($msgLimpar, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="limpar">
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>

<?php if ($podeEditar): ?>
<dialog id="dialog-novo-item" class="lay-dialogo lay-dialogo--sm">
    <form method="post" action="/fin/custas.php">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="criar_item">

        <h2 class="u-mt-0">Novo item de custa</h2>

        <div class="form-field u-mb-14">
            <label for="itemNovo">Descrição do item *</label>
            <input type="text" id="itemNovo" name="itemNovo" required maxlength="100"
                   placeholder="Ex.: Anuidade, Taxa de Torneio">
        </div>

        <p class="muted u-fs-xs u-mt-0 u-mb-4">
            O item é criado com <strong>taxa base = R$ 0,00</strong> e todos os descontos = 0%.
            Após criar, edite a linha na tabela e clique em <strong>Salvar</strong>.
        </p>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-novo-item">Cancelar</button>
            <button type="submit" class="btn">Criar item</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php
require_once __DIR__ . '/../lay/rodape.php';