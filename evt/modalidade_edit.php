<?php
// =========================================================================
// /evt/modalidade_edit.php — Gerenciar modalidades de competição
//
// Acesso: Presidencia, Tecnica ou Master (pode_gerenciar_eventos)
//
// Modos:
//   - Lista (sem parâmetro): tabela com todas as modalidades + "Nova Modalidade"
//   - Criar (?novo=1): formulário em branco
//   - Editar (?id=NNN): formulário preenchido
//
// POST:
//   - salvar (insert/update)
//   - apagar (bloqueia se em uso por alguma competição)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/fn_evento.php';

inicia_sessao();

if (!usuario_logado()) {
    header('Location: /cad/login.php', true, 303);
    exit;
}
if (!pode_gerenciar_eventos()) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    exit('Acesso negado.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// =========================================================================
// POST
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /evt/modalidade_edit.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    // -------- Salvar (insert/update) --------
    if ($action === 'salvar') {
        $id = (int) ($_POST['id'] ?? 0);

        $dados = [
            'nome' => trim((string) ($_POST['nome'] ?? '')),
            'tipo' => trim((string) ($_POST['tipo'] ?? '')),
        ];

        // alvos (texto livre, nullable)
        $alvos = [
            'alvoB', 'alvoBS15', 'alvoBS18', 'alvoBS21', 'alvoB50', 'alvoB65',
            'alvoC', 'alvoCS15', 'alvoCS18', 'alvoCS21', 'alvoC50', 'alvoC65',
            'alvoR', 'alvoRS15', 'alvoRS18', 'alvoRS21', 'alvoR50', 'alvoR65',
            'alvoW1', 'alvoW1S21', 'alvoVI', 'alvoVIS21', 'alvoI',
        ];
        foreach ($alvos as $c) {
            $v = trim((string) ($_POST[$c] ?? ''));
            $dados[$c] = ($v !== '') ? $v : null;
        }

        // distâncias (0..100)
        $dists = [
            'distB', 'distBS15', 'distBS18', 'distBS21', 'distB50', 'distB65',
            'distC', 'distCS15', 'distCS18', 'distCS21', 'distC50', 'distC65',
            'distR', 'distRS15', 'distRS18', 'distRS21', 'distR50', 'distR65',
            'distW1', 'distW1S21', 'distVI', 'distVIS21', 'distI',
        ];
        foreach ($dists as $c) {
            $n = (int) ($_POST[$c] ?? 0);
            if ($n < 0) $n = 0;
            if ($n > 100) $n = 100;
            $dados[$c] = $n;
        }

        $erros = [];
        if ($dados['nome'] === '') $erros[] = 'Nome é obrigatório.';
        elseif (mb_strlen($dados['nome']) > 50) $erros[] = 'Nome > 50 caracteres.';
        if (!in_array($dados['tipo'], EVT_COMP_MODAL_TIPOS, true)) {
            $erros[] = 'Tipo inválido (use Indoor, Outdoor ou Field).';
        }

        if (!empty($erros)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
            $_SESSION['modal_dialog_data'] = $dados + ['id' => $id];
            header('Location: /evt/modalidade_edit.php' . ($id > 0 ? '?id=' . $id : '?novo=1'), true, 303);
            exit;
        }

        if ($id > 0) {
            if (atualizaCompetModalidade($id, $dados)) {
                @gravaLog(usuario_id(), null, 'MOD_UPD', "Atualizou modalidade ID $id");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Modalidade ID $id atualizada."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível atualizar a modalidade ID $id."];
            }
        } else {
            $novoId = gravaCompetModalidade($dados);
            if ($novoId !== false) {
                @gravaLog(usuario_id(), null, 'MOD_INS', "Incluiu modalidade ID $novoId");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Modalidade incluída (ID $novoId)."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível incluir a modalidade.'];
            }
        }
        header('Location: /evt/modalidade_edit.php', true, 303);
        exit;
    }

    // -------- Apagar --------
    if ($action === 'apagar') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } elseif (apagaCompetModalidade($id)) {
            @gravaLog(usuario_id(), null, 'MOD_DEL', "Removeu modalidade ID $id");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Modalidade ID $id removida."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => "Não foi possível remover a modalidade ID $id (pode estar em uso por competição)."];
        }
        header('Location: /evt/modalidade_edit.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /evt/modalidade_edit.php', true, 303);
    exit;
}

// =========================================================================
// GET — modo (lista / criar / editar)
// =========================================================================
$idParam  = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$novoParam = !empty($_GET['novo']);

$modo     = 'lista';
$modalRow = null;

if ($idParam > 0) {
    $modalRow = getCompetModalidade($idParam);
    if ($modalRow === false) {
        http_response_code(404);
        exit('Modalidade não encontrada.');
    }
    $modo = 'editar';
} elseif ($novoParam) {
    $modo = 'criar';
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$dialogData = $_SESSION['modal_dialog_data'] ?? null;
unset($_SESSION['modal_dialog_data']);

$lista = ($modo === 'lista') ? listaCompetModalidades() : [];
if (!is_array($lista)) $lista = [];

// Dados do form
$formData = [];
if ($modo === 'editar' && $modalRow !== null) {
    $formData = $modalRow;
} elseif ($modo === 'criar') {
    $formData = ['nome' => '', 'tipo' => 'Indoor'];
} elseif ($dialogData !== null) {
    $formData = $dialogData;
}

$pageTitle = 'Modalidades — Eventos — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<?php if ($modo === 'lista'): ?>

    <section class="card">
        <div class="c-page-header">
            <div class="c-page-header__main">
                <h1 class="c-page-header__title">Modalidades de Competição</h1>
                <p class="muted c-page-header__subtitle">
                    Gerencie as modalidades (Indoor / Outdoor / Field) e seus alvos/distâncias.
                </p>
            </div>
            <div class="c-page-header__actions">
                <a href="/evt/modalidade_edit.php?novo=1" class="btn btn-sm">➕ Nova Modalidade</a>
                <a href="/evt/evento.php" class="btn btn-secondary btn-sm">← Voltar</a>
            </div>
        </div>
    </section>

    <section class="card">
        <h2 class="lay-secao-titulo">
            Modalidades cadastradas
            <span class="evt-contador">(<?= count($lista) ?> item(ns))</span>
        </h2>

        <?php if (empty($lista)): ?>
            <p class="muted u-m-0">
                Nenhuma modalidade cadastrada. Clique em <strong>Nova Modalidade</strong> para começar.
            </p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th class="u-w-60">ID</th>
                        <th>Nome</th>
                        <th class="u-w-130">Tipo</th>
                        <th class="u-w-140 c-table-actions">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lista as $m):
                        $idM  = (int) $m['ID'];
                        $tipo = (string) ($m['tipo'] ?? '');
                    ?>
                        <tr>
                            <td><?= $idM ?></td>
                            <td><?= htmlspecialchars((string) ($m['nome'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <span class="lay-badge lay-badge--upper evt-badge-<?= htmlspecialchars(strtolower($tipo), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td class="c-table-actions">
                                <div class="u-inline-flex u-gap-4 u-flex-end">
                                    <a href="/evt/modalidade_edit.php?id=<?= $idM ?>"
                                       class="evt-btn-icon">✏ Editar</a>
                                    <form method="post" class="u-inline"
                                          data-confirm="Apagar a modalidade ID <?= $idM ?> (<?= htmlspecialchars((string) ($m['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)?&#10;&#10;Esta ação não pode ser desfeita.">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="apagar">
                                        <input type="hidden" name="id" value="<?= $idM ?>">
                                        <button type="submit" class="evt-btn-icon evt-btn-icon--danger">🗑</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

<?php else: ?>

    <section class="card">
        <div class="c-page-header">
            <div class="c-page-header__main">
                <h1 class="c-page-header__title">
                    <?= $modo === 'editar' ? 'Editar' : 'Nova' ?> Modalidade
                </h1>
                <p class="muted c-page-header__subtitle">
                    <?= $modo === 'editar' ? 'Altere os campos e clique em Salvar.' : 'Preencha os campos e clique em Salvar.' ?>
                </p>
            </div>
            <a href="/evt/modalidade_edit.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </section>

    <section class="card">
        <form method="post" novalidate>
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="salvar">
            <input type="hidden" name="id" value="<?= (int) ($formData['ID'] ?? 0) ?>">

            <h2 class="u-mt-0">Dados Básicos</h2>
            <div class="c-form-grid c-form-grid--2">
                <div class="form-field">
                    <label for="nome">Nome *</label>
                    <input type="text" id="nome" name="nome" required maxlength="50"
                           placeholder="Ex.: Recurvo, Composto, Barebow"
                           value="<?= htmlspecialchars((string) ($formData['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-field">
                    <label for="tipo">Tipo *</label>
                    <select id="tipo" name="tipo" required>
                        <?php foreach (EVT_COMP_MODAL_TIPOS as $tp): ?>
                            <option value="<?= htmlspecialchars($tp, ENT_QUOTES, 'UTF-8') ?>"
                                <?= ((string) ($formData['tipo'] ?? 'Indoor') === $tp) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($tp, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <h2>Alvos (texto livre, opcional)</h2>
            <div class="evt-alvos-grid">
                <?php
                $alvos = [
                    'alvoB' => 'B', 'alvoBS15' => 'B S15', 'alvoBS18' => 'B S18',
                    'alvoBS21' => 'B S21', 'alvoB50' => 'B 50', 'alvoB65' => 'B 65',
                    'alvoC' => 'C', 'alvoCS15' => 'C S15', 'alvoCS18' => 'C S18',
                    'alvoCS21' => 'C S21', 'alvoC50' => 'C 50', 'alvoC65' => 'C 65',
                    'alvoR' => 'R', 'alvoRS15' => 'R S15', 'alvoRS18' => 'R S18',
                    'alvoRS21' => 'R S21', 'alvoR50' => 'R 50', 'alvoR65' => 'R 65',
                    'alvoW1' => 'W1', 'alvoW1S21' => 'W1 S21', 'alvoVI' => 'VI',
                    'alvoVIS21' => 'VI S21', 'alvoI' => 'I',
                ];
                foreach ($alvos as $campo => $label): ?>
                    <div class="form-field">
                        <label for="<?= $campo ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" id="<?= $campo ?>" name="<?= $campo ?>" maxlength="30"
                               value="<?= htmlspecialchars((string) ($formData[$campo] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                <?php endforeach; ?>
            </div>

            <h2>Distâncias (0 a 100)</h2>
            <div class="evt-dist-grid">
                <?php
                $dists = [
                    'distB' => 'B', 'distBS15' => 'B S15', 'distBS18' => 'B S18',
                    'distBS21' => 'B S21', 'distB50' => 'B 50', 'distB65' => 'B 65',
                    'distC' => 'C', 'distCS15' => 'C S15', 'distCS18' => 'C S18',
                    'distCS21' => 'C S21', 'distC50' => 'C 50', 'distC65' => 'C 65',
                    'distR' => 'R', 'distRS15' => 'R S15', 'distRS18' => 'R S18',
                    'distRS21' => 'R S21', 'distR50' => 'R 50', 'distR65' => 'R 65',
                    'distW1' => 'W1', 'distW1S21' => 'W1 S21', 'distVI' => 'VI',
                    'distVIS21' => 'VI S21', 'distI' => 'I',
                ];
                foreach ($dists as $campo => $label): ?>
                    <div class="form-field">
                        <label for="<?= $campo ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="number" id="<?= $campo ?>" name="<?= $campo ?>"
                               min="0" max="100" step="1"
                               value="<?= (int) ($formData[$campo] ?? 0) ?>">
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="c-form-actions">
                <button type="submit" class="btn">💾 Salvar</button>
                <a href="/evt/modalidade_edit.php" class="btn btn-secondary">Cancelar</a>
            </div>
        </form>

        <?php if ($modo === 'editar' && !empty($formData['ID'])): ?>
            <div class="evt-delete-box">
                <h2 class="u-mt-0">Apagar modalidade</h2>
                <p class="muted u-mt-0">
                    A modalidade só pode ser apagada se não estiver em uso por nenhuma competição.
                </p>
                <form method="post"
                      data-confirm="Apagar a modalidade ID <?= (int) $formData['ID'] ?>?&#10;&#10;Esta ação não pode ser desfeita.">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="apagar">
                    <input type="hidden" name="id" value="<?= (int) $formData['ID'] ?>">
                    <button type="submit" class="btn btn-danger">🗑 Apagar modalidade</button>
                </form>
            </div>
        <?php endif; ?>
    </section>

<?php endif; ?>

<?php
require_once __DIR__ . '/../lay/rodape.php';