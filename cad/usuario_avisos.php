<?php
// =========================================================================
// /cad/usuario_avisos.php — Avisos da diretoria
//
// Acesso: acesso de diretoria (acessDiretoria != Null/Não).
//   - Lista apenas avisos criados PELO PRÓPRIO usuário logado
//   - Ordem: dtFim DESC (mais recentes primeiro)
//   - 3 colunas: Publicado até, Mensagem, Ações
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../sys/fn_avisos.php';

inicia_sessao();
exigir_usuario();

if (!pode_gerenciar_avisos()) {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Área restrita à diretoria.'];
    header('Location: /cad/usuario_federacao.php', true, 303);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$urgenciaLabels = [
    'noticia'    => 'Notícia',
    'importante' => 'Aviso Importante',
    'urgente'    => 'Aviso Urgente',
];

// =========================================================================
// POST
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /cad/usuario_avisos.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'insert') {
        $dados = [
            'idUsuario' => usuario_id(),
            'dtIni'     => trim((string) ($_POST['dtIni'] ?? '')),
            'dtFim'     => trim((string) ($_POST['dtFim'] ?? '')),
            'urgencia'  => trim((string) ($_POST['urgencia'] ?? '')),
            'msg'       => trim((string) ($_POST['msg'] ?? '')),
        ];

        $erros = aviso_validar($dados);
        if (!empty($erros)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
            $_SESSION['aviso_dialog_open'] = 'insert';
            $_SESSION['aviso_dialog_data'] = [
                'dtIni'    => $dados['dtIni'],
                'dtFim'    => $dados['dtFim'],
                'urgencia' => $dados['urgencia'],
                'msg'      => $dados['msg'],
            ];
            header('Location: /cad/usuario_avisos.php', true, 303);
            exit;
        }

        $id = gravaAviso($dados);
        if ($id !== false) {
            @gravaLog(usuario_id(), null, 'AVISO_INS', "Criou aviso ID $id");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Aviso publicado (ID $id)."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível publicar o aviso.'];
            $_SESSION['aviso_dialog_open'] = 'insert';
            $_SESSION['aviso_dialog_data'] = [
                'dtIni'    => $dados['dtIni'],
                'dtFim'    => $dados['dtFim'],
                'urgencia' => $dados['urgencia'],
                'msg'      => $dados['msg'],
            ];
        }
        header('Location: /cad/usuario_avisos.php', true, 303);
        exit;
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } elseif (apagaAviso($id)) {
            @gravaLog(usuario_id(), null, 'AVISO_DEL', "Removeu aviso ID $id");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Aviso ID $id removido."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível remover o aviso ID $id."];
        }
        header('Location: /cad/usuario_avisos.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /cad/usuario_avisos.php', true, 303);
    exit;
}

// =========================================================================
// GET
// =========================================================================
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$dialogOpen = $_SESSION['aviso_dialog_open'] ?? null;
$dialogData = $_SESSION['aviso_dialog_data'] ?? [];
unset($_SESSION['aviso_dialog_open'], $_SESSION['aviso_dialog_data']);

// Lista APENAS avisos criados pelo próprio usuário (idUsuario = usuario_id()),
// ordenados por dtFim DESC.
$avisos = listaAviso(null, null, usuario_id());
if (!is_array($avisos)) $avisos = [];
usort($avisos, static function ($a, $b) {
    $cmp = strcmp((string) ($b['dtFim'] ?? ''), (string) ($a['dtFim'] ?? ''));
    if ($cmp !== 0) return $cmp;
    return (int) ($b['ID'] ?? 0) <=> (int) ($a['ID'] ?? 0);
});

$pageTitle = 'Avisos — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<style>
    .lay-badge {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 10px;
        font-size: .72rem;
        font-weight: 700;
        margin-right: 8px;
        white-space: nowrap;
        text-transform: uppercase;
        letter-spacing: .3px;
    }
    .lay-badge-urgente    { background: #fef2f2; color: #991b1b; }
    .lay-badge-importante { background: #fffbeb; color: #92400e; }
    .lay-badge-noticia    { background: #eff6ff; color: #1e40af; }

    .lay-dialog {
        border: none;
        border-radius: 8px;
        padding: 20px;
        max-width: 560px;
        width: calc(100% - 32px);
        box-shadow: 0 10px 30px rgba(0,0,0,.2);
    }
    .lay-dialog::backdrop { background: rgba(0,0,0,.5); }
    .lay-dialog h2 { margin-top: 0; }

    .lay-msg-cell {
        line-height: 1.5;
        word-break: break-word;
    }
</style>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; margin-bottom:8px;">
        <div>
            <h1 style="margin-bottom:4px;">Avisos</h1>
            <p class="muted" style="margin:0;">
                Avisos exibidos na página inicial. Ordenados por data de encerramento (mais recentes primeiro).
            </p>
        </div>
        <a href="/cad/usuario_federacao.php" class="btn btn-secondary btn-sm">← Voltar</a>
    </div>

    <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:8px;">
        <button type="button" class="btn" onclick="abrirNovo()">➕ Criar aviso</button>
    </div>
</section>

<section class="card">
    <?php if (empty($avisos)): ?>
        <p class="muted" style="margin:0;">Nenhum aviso cadastrado.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th style="width:130px;">Publicado até</th>
                    <th>Mensagem</th>
                    <th style="width:80px; text-align:right;">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($avisos as $a):
                    $id       = (int) $a['ID'];
                    $dtFim    = (string) ($a['dtFim'] ?? '');
                    $urgencia = (string) ($a['urgencia'] ?? '');
                    $msg      = (string) ($a['msg'] ?? '');
                    $label    = $urgenciaLabels[$urgencia] ?? ucfirst($urgencia);
                ?>
                    <tr>
                        <td style="white-space:nowrap;">
                            <?= $dtFim !== '' ? htmlspecialchars(date('d/m/Y', strtotime($dtFim)), ENT_QUOTES, 'UTF-8') : '—' ?>
                        </td>
                        <td class="av-msg-cell">
                            <span class="av-badge av-badge-<?= htmlspecialchars($urgencia, ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <?= nl2br(htmlspecialchars($msg, ENT_QUOTES, 'UTF-8')) ?>
                        </td>
                        <td style="text-align:right;">
                            <form method="post" style="display:inline;"
                                  onsubmit="return confirm('Apagar o aviso ID <?= $id ?>?\n\nEsta ação não pode ser desfeita.');">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $id ?>">
                                <button type="submit" class="btn btn-sm btn-danger" title="Apagar aviso">🗑</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<dialog id="dialog-aviso" class="av-dialog">
    <form method="post" id="form-aviso" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="insert">

        <h2>Publicar aviso</h2>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
            <div class="form-field">
                <label for="dtIni">Data de Publicação (Início) *</label>
                <input type="date" id="dtIni" name="dtIni" required>
            </div>
            <div class="form-field">
                <label for="dtFim">Data de Publicação (Fim) *</label>
                <input type="date" id="dtFim" name="dtFim" required>
            </div>
        </div>

        <div class="form-field">
            <label for="urgencia">Tipo *</label>
            <select id="urgencia" name="urgencia" required>
                <option value="">— Selecione —</option>
                <option value="noticia">Notícia</option>
                <option value="importante">Aviso Importante</option>
                <option value="urgente">Aviso Urgente</option>
            </select>
        </div>

        <div class="form-field">
            <label for="msg">Mensagem *</label>
            <textarea id="msg" name="msg" required rows="4" maxlength="5000"
                      placeholder="Texto exibido na página inicial"></textarea>
        </div>

        <div style="display:flex; gap:10px; justify-content:flex-end; margin-top:16px;">
            <button type="button" class="btn btn-secondary" onclick="fecharDialog()">Cancelar</button>
            <button type="submit" class="btn">Publicar</button>
        </div>
    </form>
</dialog>

<script>
function abrirNovo() {
    var form = document.getElementById('form-aviso');
    form.reset();
    document.getElementById('dialog-aviso').showModal();
    setTimeout(function () { document.getElementById('dtIni').focus(); }, 50);
}
function fecharDialog() {
    document.getElementById('dialog-aviso').close();
}

<?php if (!empty($dialogOpen) && !empty($dialogData)): ?>
document.addEventListener('DOMContentLoaded', function () {
    var data = <?= json_encode($dialogData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    document.getElementById('dtIni').value = data.dtIni || '';
    document.getElementById('dtFim').value = data.dtFim || '';
    document.getElementById('urgencia').value = data.urgencia || '';
    document.getElementById('msg').value = data.msg || '';

    document.getElementById('dialog-aviso').showModal();
});
<?php endif; ?>
</script>

<?php
require_once __DIR__ . '/../lay/rodape.php';
