<?php
// =========================================================================
// /fin/categoria.php — Gestão de categorias (fin_classificacao)
//
// Acesso: Financa (fin_exigir('categoria','ver'))
// Lista sem filtros, ordem alfabética por item (item ASC, categoria ASC).
// Colunas: ID, sentido, item, categoria, circulante, bloco (+ ações).
//
// CSS do módulo: /lay/layout_fin.css (auto-loaded)
// JS do módulo:  /lay/layout_fin.js  (finCatAbrirNova / finCatAbrirEditar)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_categoria.php';
require_once __DIR__ . '/../sys/fn_log.php';

fin_exigir('categoria', 'ver');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// =========================================================================
// Helpers
// =========================================================================
function _cat_circ_label(?string $c): string
{
    $c = strtolower(trim((string) $c));
    return ($c === 'não' || $c === 'nao') ? 'Não-circulante' : 'Circulante';
}

function _cat_validar(array $d): array
{
    $erros = [];
    if (!in_array($d['bloco'] ?? '', ['ativo', 'passivo'], true)) {
        $erros[] = 'Bloco inválido.';
    }
    $circ = strtolower(trim((string) ($d['circulante'] ?? '')));
    if (in_array($circ, ['nao', 'não'], true)) {
        $d['circulante'] = 'não';
    } elseif ($circ === 'sim') {
        $d['circulante'] = 'sim';
    } else {
        $erros[] = 'Circulante inválido (sim/não).';
    }
    if (!in_array($d['sentido'] ?? '', ['entrada', 'despesa'], true)) {
        $erros[] = 'Sentido inválido.';
    }
    $item = trim((string) ($d['item'] ?? ''));
    if ($item === '') {
        $erros[] = 'Item obrigatório.';
    } elseif (mb_strlen($item) > 30) {
        $erros[] = 'Item > 30 caracteres.';
    }
    $cat = trim((string) ($d['categoria'] ?? ''));
    if ($cat !== '' && mb_strlen($cat) > 30) {
        $erros[] = 'Categoria > 30 caracteres.';
    }
    return $erros;
}

// =========================================================================
// POST
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/categoria.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    // -------- INSERT --------
    if ($action === 'insert') {
        $dados = [
            'bloco'      => trim($_POST['bloco'] ?? ''),
            'circulante' => trim($_POST['circulante'] ?? ''),
            'sentido'    => trim($_POST['sentido'] ?? ''),
            'categoria'  => trim($_POST['categoria'] ?? ''),
            'item'       => trim($_POST['item'] ?? ''),
        ];
        $erros = _cat_validar($dados);
        if (!empty($erros)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
            $_SESSION['cat_dialog_open'] = 'insert';
            $_SESSION['cat_dialog_data'] = $dados;
        } else {
            $dados['categoria'] = $dados['categoria'] !== '' ? $dados['categoria'] : null;
            $id = gravaCategoria($dados);
            if ($id !== false) {
                @gravaLog(usuario_id(), null, 'CAT_INS', "Incluiu categoria ID $id");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Categoria incluída (ID $id)."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível incluir (item já pode existir).'];
                $_SESSION['cat_dialog_open'] = 'insert';
                $_SESSION['cat_dialog_data'] = $dados;
            }
        }
        header('Location: /fin/categoria.php', true, 303);
        exit;
    }

    // -------- UPDATE --------
    if ($action === 'update') {
        $id = (int) ($_POST['id'] ?? 0);
        $dados = [
            'bloco'      => trim($_POST['bloco'] ?? ''),
            'circulante' => trim($_POST['circulante'] ?? ''),
            'sentido'    => trim($_POST['sentido'] ?? ''),
            'categoria'  => trim($_POST['categoria'] ?? ''),
            'item'       => trim($_POST['item'] ?? ''),
        ];
        $erros = _cat_validar($dados);
        if ($id <= 0) $erros[] = 'ID inválido.';
        if (!empty($erros)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
            $_SESSION['cat_dialog_open'] = 'update';
            $_SESSION['cat_dialog_data'] = $dados + ['id' => $id];
        } else {
            $dados['categoria'] = $dados['categoria'] !== '' ? $dados['categoria'] : null;
            if (atualizaCategoria($id, $dados)) {
                @gravaLog(usuario_id(), null, 'CAT_UPD', "Editou categoria ID $id");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Categoria ID $id atualizada."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível atualizar (item pode estar duplicado)."];
                $_SESSION['cat_dialog_open'] = 'update';
                $_SESSION['cat_dialog_data'] = $dados + ['id' => $id];
            }
        }
        header('Location: /fin/categoria.php', true, 303);
        exit;
    }

    // -------- DELETE --------
    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } elseif (categoriaEmUso($id) > 0) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Não é possível apagar: há movimentações usando esta categoria.'];
        } elseif (apagaCategoria($id)) {
            @gravaLog(usuario_id(), null, 'CAT_DEL', "Removeu categoria ID $id");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Categoria ID $id removida."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível remover a categoria ID $id."];
        }
        header('Location: /fin/categoria.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/categoria.php', true, 303);
    exit;
}

// =========================================================================
// GET
// =========================================================================
$categorias = listaCategoria();

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$dialogOpen = $_SESSION['cat_dialog_open'] ?? null;
$dialogData = $_SESSION['cat_dialog_data'] ?? [];
unset($_SESSION['cat_dialog_open'], $_SESSION['cat_dialog_data']);

// Estado do dialog (usado para pré-preencher inputs e auto-abrir via layout.js)
$dialogAutoOpen = !empty($dialogOpen);
$dialogAction   = $dialogOpen === 'update' ? 'update' : 'insert';
$dialogId       = (int) ($dialogData['id'] ?? 0);
$dialogTitle    = $dialogOpen === 'update'
    ? 'Editar categoria #' . $dialogId
    : 'Incluir categoria';

$dSentido   = (string) ($dialogData['sentido'] ?? 'entrada');
$dBloco     = (string) ($dialogData['bloco'] ?? 'ativo');
$dCircRaw   = strtolower((string) ($dialogData['circulante'] ?? 'sim'));
$dCirc      = ($dCircRaw === 'não' || $dCircRaw === 'nao') ? 'não' : 'sim';
$dItem      = (string) ($dialogData['item'] ?? '');
$dCategoria = (string) ($dialogData['categoria'] ?? '');

// =========================================================================
// Render
// =========================================================================
$pageTitle = 'Categorias — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <h1 class="u-mt-0">Categorias</h1>
    <p class="muted">Classificações disponíveis para lançamento de movimentações.</p>

    <div class="u-flex u-gap-10 u-flex-wrap">
        <button type="button" class="btn" onclick="finCatAbrirNova()">➕ Incluir Categoria</button>
        <a href="/fin/movimentacao.php" class="btn btn-secondary">← Voltar</a>
    </div>
</section>

<section class="card">
    <?php fin_render_menu('/fin/categoria.php'); ?>

    <?php if ($categorias === false): ?>
        <div class="alert alert-danger">Erro ao carregar as categorias. Verifique /log/app.log.</div>
    <?php elseif (empty($categorias)): ?>
        <p class="muted">Nenhuma categoria cadastrada. Clique em <strong>Incluir Categoria</strong> para começar.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Sentido</th>
                    <th>Item</th>
                    <th>Categoria</th>
                    <th>Circulante</th>
                    <th>Bloco</th>
                    <th class="u-text-right">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($categorias as $c): ?>
                    <?php
                    $sent = (string) $c['sentido'];
                    $sentClass = $sent === 'entrada' ? 'fin-badge-entrada' : 'fin-badge-despesa';
                    $circ = strtolower((string) ($c['circulante'] ?? ''));
                    $circClass = ($circ === 'não' || $circ === 'nao') ? 'fin-badge-nao-circulante' : 'fin-badge-circulante';
                    $circLbl = _cat_circ_label((string) $c['circulante']);
                    $bloco = (string) $c['bloco'];
                    $blocoClass = $bloco === 'ativo' ? 'fin-badge-ativo' : 'fin-badge-passivo';
                    $qtdUso = (int) ($c['qtd_movs'] ?? 0);
                    $msgDel = "Apagar a categoria ID " . (int) $c['ID'] . " (" . $c['item'] . ")?\n\n"
                              . ($qtdUso > 0
                                  ? "Há $qtdUso movimentação(ões) usando esta categoria — não será possível apagar."
                                  : "Esta ação não pode ser desfeita.");
                    ?>
                    <tr>
                        <td><?= (int) $c['ID'] ?></td>
                        <td>
                            <span class="lay-badge <?= $sentClass ?>">
                                <?= htmlspecialchars(ucfirst($sent), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td><?= htmlspecialchars((string) $c['item'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($c['categoria'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <span class="lay-badge <?= $circClass ?>">
                                <?= htmlspecialchars($circLbl, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td>
                            <span class="lay-badge <?= $blocoClass ?>">
                                <?= htmlspecialchars(ucfirst($bloco), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td class="u-text-right u-nowrap">
                            <div class="fin-acoes-btns">
                                <button type="button" class="fin-btn-icon"
                                        data-id="<?= (int) $c['ID'] ?>"
                                        data-bloco="<?= htmlspecialchars((string) $c['bloco'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-circulante="<?= htmlspecialchars((string) $c['circulante'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-sentido="<?= htmlspecialchars((string) $c['sentido'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-categoria="<?= htmlspecialchars((string) ($c['categoria'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                        data-item="<?= htmlspecialchars((string) $c['item'], ENT_QUOTES, 'UTF-8') ?>"
                                        onclick="finCatAbrirEditar(this)">✏ Editar</button>
                                <form method="post" class="u-inline"
                                      data-confirm="<?= htmlspecialchars($msgDel, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int) $c['ID'] ?>">
                                    <button type="submit" class="fin-btn-icon danger">🗑 Apagar</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<dialog id="dialog-cat" class="lay-dialogo"<?= $dialogAutoOpen ? ' data-auto-open="1"' : '' ?>>
    <form method="post" id="form-cat">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" id="form-cat-action" value="<?= htmlspecialchars($dialogAction, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="id" id="form-cat-id" value="<?= $dialogId ?>">

        <h2 id="form-cat-title"><?= htmlspecialchars($dialogTitle, ENT_QUOTES, 'UTF-8') ?></h2>

        <div class="c-form-grid c-form-grid--2 c-form-grid--gap-10">
            <div class="form-field">
                <label for="cat-sentido">Sentido *</label>
                <select id="cat-sentido" name="sentido" required>
                    <option value="entrada"<?= $dSentido === 'entrada' ? ' selected' : '' ?>>Entrada</option>
                    <option value="despesa"<?= $dSentido === 'despesa' ? ' selected' : '' ?>>Despesa</option>
                </select>
            </div>
            <div class="form-field">
                <label for="cat-bloco">Bloco *</label>
                <select id="cat-bloco" name="bloco" required>
                    <option value="ativo"<?= $dBloco === 'ativo' ? ' selected' : '' ?>>Ativo</option>
                    <option value="passivo"<?= $dBloco === 'passivo' ? ' selected' : '' ?>>Passivo</option>
                </select>
            </div>
        </div>

        <div class="form-field">
            <label for="cat-circulante">Circulante *</label>
            <select id="cat-circulante" name="circulante" required>
                <option value="sim"<?= $dCirc === 'sim' ? ' selected' : '' ?>>Sim — Circulante</option>
                <option value="não"<?= $dCirc === 'não' ? ' selected' : '' ?>>Não — Não-circulante</option>
            </select>
        </div>

        <div class="form-field">
            <label for="cat-item">Item *</label>
            <input type="text" id="cat-item" name="item" required maxlength="30"
                   value="<?= htmlspecialchars($dItem, ENT_QUOTES, 'UTF-8') ?>"
                   placeholder="Ex.: Anuidade, Taxas de Torneio">
        </div>

        <div class="form-field">
            <label for="cat-categoria">Categoria</label>
            <input type="text" id="cat-categoria" name="categoria" maxlength="30"
                   value="<?= htmlspecialchars($dCategoria, ENT_QUOTES, 'UTF-8') ?>"
                   placeholder="Ex.: Conta Corrente">
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-cat">Cancelar</button>
            <button type="submit" class="btn">Salvar</button>
        </div>
    </form>
</dialog>

<?php
require_once __DIR__ . '/../lay/rodape.php';