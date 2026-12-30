<?php
// =========================================================================
// /fin/prestacao.php — Prestação de Contas (visão do usuário)
//
// Acesso: qualquer usuário logado (gate do _init.php)
// CSS/JS: /lay/layout_fin.css e /lay/layout_fin.js (finPrestAbrirFoto, finPrestAbrirMsg)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_patrimonio.php';
require_once __DIR__ . '/../sys/fn_log.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$idUsuarioLogado = (int) usuario_id();

// -------------------------------------------------------------------------
// Helpers locais
//
// ATENÇÃO (Lote 6): _prest_thumb / _prest_salvarArquivoFoto / _prest_salvarFoto
// duplicam lógica de patrimonio_getDoc / patrimonio_primeiraFoto /
// patrimonio_salvarFoto em fn_patrimonio.php. Candidatos a refatoração
// (ou substituição) quando abrirmos fn_patrimonio.php.
// -------------------------------------------------------------------------

function _prest_thumb(int $idPatrimonio): ?string
{
    $doc = patrimonio_getDoc($idPatrimonio);
    if ($doc === null) return null;
    foreach (['foto1', 'foto2', 'foto3', 'foto4', 'foto5'] as $c) {
        if (!empty($doc[$c])) return (string) $doc[$c];
    }
    return null;
}

function _prest_salvarArquivoFoto(array $files, int $idUsuario): ?string
{
    if (!isset($files['tmp_name'], $files['error'], $files['size'], $files['name'])) return null;
    if ($files['error'] !== UPLOAD_ERR_OK) return null;
    if ($files['size'] > 5 * 1024 * 1024) return null;

    $ext = strtolower(pathinfo($files['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) return null;

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $files['tmp_name']);
        finfo_close($finfo);
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) return null;
    }

    $baseDir = __DIR__ . '/doc/fotos/';
    if (!is_dir($baseDir)) {
        if (!@mkdir($baseDir, 0755, true)) return null;
    }

    $nomeBase    = $idUsuario . '_' . date('Ymd_His') . '_foto';
    $nomeArquivo = $nomeBase . '.' . $ext;
    $contador    = 1;
    while (is_file($baseDir . $nomeArquivo)) {
        $nomeArquivo = $nomeBase . '_' . $contador . '.' . $ext;
        $contador++;
    }
    $destino = $baseDir . $nomeArquivo;
    if (!move_uploaded_file($files['tmp_name'], $destino)) return null;
    @chmod($destino, 0644);

    return '/fin/doc/fotos/' . $nomeArquivo;
}

function _prest_salvarFoto(int $idPatrimonio, array $file, int $idUsuario): bool
{
    $pat = getPatrimonio($idPatrimonio);
    if ($pat === false) return false;

    $doc = patrimonio_getDoc($idPatrimonio);
    $foto1 = $doc['foto1'] ?? null;
    $foto2 = $doc['foto2'] ?? null;
    $foto3 = $doc['foto3'] ?? null;
    $foto4 = $doc['foto4'] ?? null;
    $foto5 = $doc['foto5'] ?? null;

    $nova = _prest_salvarArquivoFoto($file, $idUsuario);
    if ($nova === null) return false;

    $idDoc = null;
    if ($doc !== null) {
        $idDoc = (int) $doc['ID'];
    } else {
        try {
            $stmt = db()->prepare('INSERT INTO fin_pat_doc (idPatrimonio) VALUES (:p)');
            $stmt->execute([':p' => $idPatrimonio]);
            $idDoc = (int) db()->lastInsertId();
        } catch (PDOException $e) {
            app_log('[prestacao::salvarFoto/garantirLinha] ' . $e->getMessage(), 'ERRO');
            @unlink(__DIR__ . $nova);
            return false;
        }
    }

    try {
        $stmt = db()->prepare(
            'UPDATE fin_pat_doc
                SET foto1 = :f1, foto2 = :f2, foto3 = :f3, foto4 = :f4, foto5 = :f5
              WHERE ID = :id'
        );
        $stmt->execute([
            ':f1' => $nova,
            ':f2' => $foto1,
            ':f3' => $foto2,
            ':f4' => $foto3,
            ':f5' => $foto4,
            ':id' => $idDoc,
        ]);
    } catch (PDOException $e) {
        app_log('[prestacao::salvarFoto] ' . $e->getMessage(), 'ERRO');
        @unlink(__DIR__ . $nova);
        return false;
    }

    if (!empty($foto5)) {
        $abs = dirname(__DIR__) . $foto5;
        if (is_file($abs)) @unlink($abs);
    }
    return true;
}

// -------------------------------------------------------------------------
// POST
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/prestacao.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';
    $idAud  = (int) ($_POST['idAuditoria'] ?? 0);

    $aud = $idAud > 0 ? getPatAuditoria($idAud) : false;
    if ($aud === false) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Pedido não encontrado.'];
        header('Location: /fin/prestacao.php', true, 303);
        exit;
    }
    if ((int) ($aud['idUsuario'] ?? 0) !== $idUsuarioLogado) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Este pedido não pertence a você.'];
        header('Location: /fin/prestacao.php', true, 303);
        exit;
    }
    $statusAtual = (string) ($aud['status'] ?? '');
    if (!in_array($statusAtual, ['Pendente', 'Adiado'], true)) {
        $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Este pedido não está mais pendente.'];
        header('Location: /fin/prestacao.php', true, 303);
        exit;
    }

    $idPat = (int) ($aud['idPatrimonio'] ?? 0);

    if ($action === 'enviar_foto') {
        if (empty($_FILES['foto']) || $_FILES['foto']['error'] === UPLOAD_ERR_NO_FILE) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Selecione uma foto.'];
        } else {
            $ok = _prest_salvarFoto($idPat, $_FILES['foto'], $idUsuarioLogado);
            if ($ok) {
                atualizaPatAuditoria($idAud, ['enviouFoto' => 1]);
                @gravaLog($idUsuarioLogado, null, 'PREST_FOTO', "Enviou foto do patrimônio $idPat (auditoria $idAud)");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Foto enviada.'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar a foto. Verifique formato (JPG/PNG) e tamanho (máx 5 MB).'];
            }
        }
        header('Location: /fin/prestacao.php', true, 303);
        exit;
    }

    if ($action === 'salvar_msg') {
        $msg = trim((string) ($_POST['msg'] ?? ''));
        if (mb_strlen($msg) > 255) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Mensagem > 255 caracteres.'];
        } elseif (mb_strlen($msg) < 10) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Mensagem deve ter pelo menos 10 caracteres.'];
        } else {
            $ok = atualizaPatAuditoria($idAud, ['msg' => $msg, 'enviouMsg' => 1]);
            if ($ok) {
                @gravaLog($idUsuarioLogado, null, 'PREST_MSG', "Preencheu relatório da auditoria $idAud");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Relatório salvo.'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar o relatório.'];
            }
        }
        header('Location: /fin/prestacao.php', true, 303);
        exit;
    }

    if ($action === 'enviar') {
        $msg     = trim((string) ($aud['msg'] ?? ''));
        $temFoto = ((int) ($aud['enviouFoto'] ?? 0)) === 1;
        $temMsg  = ((int) ($aud['enviouMsg']  ?? 0)) === 1;

        if (!$temFoto) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Envie uma foto antes de finalizar.'];
        } elseif (!$temMsg || mb_strlen($msg) < 10) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Preencha o relatório (mínimo 10 caracteres) antes de finalizar.'];
        } else {
            $ok = atualizaPatAuditoria($idAud, ['status' => 'Aguardando']);
            if ($ok) {
                @gravaLog($idUsuarioLogado, null, 'PREST_ENV', "Enviou prestação da auditoria $idAud");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Prestação enviada. Status: Aguardando.'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível enviar.'];
            }
        }
        header('Location: /fin/prestacao.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/prestacao.php', true, 303);
    exit;
}

// -------------------------------------------------------------------------
// GET
// -------------------------------------------------------------------------
$auds = listaPatAuditoria($idUsuarioLogado, null, null, null, null);
if (!is_array($auds)) $auds = [];

$blocoPendentes = [];
$blocoOutros    = [];
foreach ($auds as $a) {
    $idPat = (int) ($a['idPatrimonio'] ?? 0);
    $pat = getPatrimonio($idPat);
    if ($pat === false) continue;
    $st = (string) ($a['status'] ?? '');
    $item = ['aud' => $a, 'pat' => $pat, 'thumb' => _prest_thumb($idPat)];
    if (in_array($st, ['Pendente', 'Adiado'], true)) $blocoPendentes[] = $item;
    else $blocoOutros[] = $item;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// JSON para o JS
$prestItens = [];
foreach ($blocoPendentes as $it) {
    $idAud = (int) $it['aud']['ID'];
    $doc   = patrimonio_getDoc((int) $it['pat']['ID']);
    $prestItens[$idAud] = [
        'patId' => (int) $it['pat']['ID'],
        'nome'  => (string) ($it['pat']['nome'] ?? ''),
        'fotos' => [
            $doc['foto1'] ?? null,
            $doc['foto2'] ?? null,
            $doc['foto3'] ?? null,
            $doc['foto4'] ?? null,
            $doc['foto5'] ?? null,
        ],
        'msg'   => (string) ($it['aud']['msg'] ?? ''),
    ];
}

$pageTitle = 'Prestação de Contas — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title u-mb-4">Prestação de Contas</h1>
            <p class="muted c-page-header__subtitle u-m-0">
                Envie fotos e relatório dos itens sob sua responsabilidade.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_federacao.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </div>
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
                    <th class="fin-td-thumb">Foto</th>
                    <th>Nome do item</th>
                    <th class="u-w-120">Prazo</th>
                    <th class="u-w-360 u-text-right">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($blocoPendentes as $it):
                    $a      = $it['aud'];
                    $idAud  = (int) $a['ID'];
                    $pat    = $it['pat'];
                    $idPat  = (int) $pat['ID'];
                    $nome   = (string) ($pat['nome'] ?? '—');
                    $thumb  = $it['thumb'];
                    $st     = (string) ($a['status'] ?? '');
                    $dtFim  = (string) ($a['dtFim'] ?? '');
                    $dtFimFmt = $dtFim !== '' ? date('d/m/Y', strtotime($dtFim)) : '—';
                    $msg    = (string) ($a['msg'] ?? '');
                    $temFoto = ((int) ($a['enviouFoto'] ?? 0)) === 1;
                    $temMsg  = ((int) ($a['enviouMsg']  ?? 0)) === 1;
                    $podeEnviar = $temFoto && $temMsg && mb_strlen(trim($msg)) >= 10;
                    $msgConf = "Enviar a prestação de contas do item \"$nome\"?" . "\n\nO status mudará para Aguardando.";
                ?>
                    <tr>
                        <td class="fin-td-thumb">
                            <?php if ($thumb !== null): ?>
                                <img src="<?= htmlspecialchars($thumb, ENT_QUOTES, 'UTF-8') ?>" alt="Foto" class="fin-thumb">
                            <?php else: ?>
                                <span class="fin-thumb-vazio" title="Sem foto">🚫</span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="u-nowrap"><?= htmlspecialchars($dtFimFmt, ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="u-text-right u-nowrap">
                            <div class="fin-acoes-btns">
                                <button type="button" class="fin-btn-icon ok"
                                        data-aud-id="<?= $idAud ?>"
                                        data-pat-id="<?= $idPat ?>"
                                        data-pat-nome="<?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?>"
                                        onclick="finPrestAbrirFoto(this)">📷 Enviar Foto</button>
                                <button type="button" class="fin-btn-icon warn"
                                        data-aud-id="<?= $idAud ?>"
                                        data-pat-nome="<?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?>"
                                        data-msg="<?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>"
                                        onclick="finPrestAbrirMsg(this)">📝 Preencher Relatório</button>

                                <?php if ($podeEnviar): ?>
                                    <form method="post" class="u-inline"
                                          data-confirm="<?= htmlspecialchars($msgConf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="enviar">
                                        <input type="hidden" name="idAuditoria" value="<?= $idAud ?>">
                                        <button type="submit" class="fin-btn-icon primary">📤 Enviar</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section class="card fin-bloco-hist">
    <h2 class="fin-bloco-titulo">
        Histórico
        <span class="cont">(<?= count($blocoOutros) ?> item(ns))</span>
    </h2>

    <?php if (empty($blocoOutros)): ?>
        <p class="muted u-m-0">Nenhum item em outros status.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th class="u-w-110">Status</th>
                    <th class="fin-td-thumb">Foto</th>
                    <th>Nome do item</th>
                    <th class="u-w-120">Prazo</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($blocoOutros as $it):
                    $a     = $it['aud'];
                    $pat   = $it['pat'];
                    $nome  = (string) ($pat['nome'] ?? '—');
                    $thumb = $it['thumb'];
                    $st    = (string) ($a['status'] ?? '');
                    $stCls = 'fin-status-' . strtolower($st);
                    $dtFim = (string) ($a['dtFim'] ?? '');
                    $dtFimFmt = $dtFim !== '' ? date('d/m/Y', strtotime($dtFim)) : '—';
                ?>
                    <tr>
                        <td><span class="lay-badge <?= $stCls ?>"><?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td class="fin-td-thumb">
                            <?php if ($thumb !== null): ?>
                                <img src="<?= htmlspecialchars($thumb, ENT_QUOTES, 'UTF-8') ?>" alt="Foto" class="fin-thumb">
                            <?php else: ?>
                                <span class="fin-thumb-vazio" title="Sem foto">🚫</span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="u-nowrap"><?= htmlspecialchars($dtFimFmt, ENT_QUOTES, 'UTF-8') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<dialog id="prest-dialog-foto" class="lay-dialogo">
    <form method="post" enctype="multipart/form-data" id="prest-form-foto">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="enviar_foto">
        <input type="hidden" name="idAuditoria" id="prest-foto-aud" value="">

        <h2 id="prest-foto-titulo">Enviar foto</h2>

        <div class="form-field">
            <label for="prest-foto-file">Nova foto (JPG/PNG, máx 5 MB)</label>
            <input type="file" id="prest-foto-file" name="foto" accept="image/jpeg,image/png" required>
            <p class="muted u-fs-xs u-mt-4 u-mb-0">
                A nova vira a <strong>foto 1</strong>. As existentes são empurradas:
                foto 5 ← foto 4, foto 4 ← foto 3, foto 3 ← foto 2, foto 2 ← foto 1.
                A <strong>foto 5</strong> antiga (se existia) será <strong>apagada</strong>.
            </p>
        </div>

        <div class="fin-dialog-thumbs" id="prest-foto-thumbs"></div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="prest-dialog-foto">Cancelar</button>
            <button type="submit" class="btn">Salvar Foto</button>
        </div>
    </form>
</dialog>

<dialog id="prest-dialog-msg" class="lay-dialogo lay-dialogo--sm">
    <form method="post" id="prest-form-msg">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="salvar_msg">
        <input type="hidden" name="idAuditoria" id="prest-msg-aud" value="">

        <h2 id="prest-msg-titulo">Preencher relatório</h2>

        <div class="form-field">
            <label for="prest-msg-texto">Relatório (mínimo 10, máximo 255 caracteres)</label>
            <textarea id="prest-msg-texto" name="msg" maxlength="255" rows="5"
                      placeholder="Descreva detalhes do item..." required
                      data-counter-target="prest-msg-cont"></textarea>
            <p class="muted u-fs-xs u-mt-4 u-mb-0">
                <span id="prest-msg-cont">0</span> / 255 caracteres
            </p>
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="prest-dialog-msg">Cancelar</button>
            <button type="submit" class="btn">Salvar Relatório</button>
        </div>
    </form>
</dialog>

<script>
window.FIN_PREST_ITENS = <?= json_encode($prestItens, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<?php
require_once __DIR__ . '/../lay/rodape.php';