<?php
// =========================================================================
// /fin/arquivos.php — Arquivos (fotos + nota fiscal) do patrimônio
//
// Acesso: Conselho ou Financa (fin_exigir('patrimonio','ver'))
// CSS/JS: /lay/layout_fin.css e /lay/layout_fin.js (finArqAbrirFoto, finArqAbrirNota, finArqAbrirPreview)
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

// -------------------------------------------------------------------------
// POST
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/arquivos.php', true, 303);
        exit;
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'upload_foto' && $podeEditar) {
        $idPat = (int) ($_POST['idPatrimonio'] ?? 0);
        if ($idPat <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Patrimônio inválido.'];
        } elseif (empty($_FILES['foto']) || $_FILES['foto']['error'] === UPLOAD_ERR_NO_FILE) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Selecione uma foto.'];
        } else {
            $ok = patrimonio_salvarFoto($idPat, $_FILES['foto']);
            if ($ok) {
                @gravaLog(usuario_id(), null, 'PAT_FOTO', "Adicionou foto ao patrimônio ID $idPat");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Foto adicionada (rotação aplicada).'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar a foto. Verifique formato (JPG/PNG) e tamanho (máx 5 MB).'];
            }
        }
        header('Location: /fin/arquivos.php' . (!empty($_POST['voltar_qs']) ? '?' . $_POST['voltar_qs'] : ''), true, 303);
        exit;
    }

    if ($action === 'upload_nota' && $podeEditar) {
        $idPat = (int) ($_POST['idPatrimonio'] ?? 0);
        if ($idPat <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Patrimônio inválido.'];
        } elseif (empty($_FILES['nota']) || $_FILES['nota']['error'] === UPLOAD_ERR_NO_FILE) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Selecione uma nota fiscal.'];
        } else {
            $ok = patrimonio_salvarNota($idPat, $_FILES['nota']);
            if ($ok) {
                @gravaLog(usuario_id(), null, 'PAT_NOTA', "Adicionou nota fiscal ao patrimônio ID $idPat");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Nota fiscal salva (a anterior foi removida se existia).'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar a nota. Verifique formato (PDF/JPG) e tamanho (máx 10 MB).'];
            }
        }
        header('Location: /fin/arquivos.php' . (!empty($_POST['voltar_qs']) ? '?' . $_POST['voltar_qs'] : ''), true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/arquivos.php', true, 303);
    exit;
}

// -------------------------------------------------------------------------
// GET
// -------------------------------------------------------------------------
$fAno       = trim((string) ($_GET['ano']       ?? ''));
$fNome      = trim((string) ($_GET['nome']      ?? ''));
$fCategoria = trim((string) ($_GET['categoria'] ?? ''));

$fAnoInt = ctype_digit($fAno) ? (int) $fAno : null;
if ($fAnoInt !== null && ($fAnoInt < 2000 || $fAnoInt > 2100)) $fAnoInt = null;

$anos = [(int) date('Y')];
try {
    $stmt = db()->query("SELECT DISTINCT YEAR(dtIni) AS ano FROM fin_patrimonio WHERE dtIni IS NOT NULL ORDER BY ano DESC");
    while ($r = $stmt->fetch()) {
        $a = (int) $r['ano'];
        if ($a > 0) $anos[] = $a;
    }
} catch (PDOException $e) {
    app_log('[arquivos::anos] ' . $e->getMessage(), 'ERRO');
}
$anos = array_values(array_unique($anos));
rsort($anos);

$lista = [];
try {
    $sql = 'SELECT p.ID, p.idUsuario, p.categoria, p.nome, p.dtIni, p.modo, p.qtdIni, p.valorIni, p.unit,
                   u.curto AS usuarioCurto, u.nome AS usuarioNome
              FROM fin_patrimonio p
              LEFT JOIN cad_usuario u ON u.ID = p.idUsuario
             WHERE 1=1';
    $params = [];
    if ($fAnoInt !== null) { $sql .= ' AND YEAR(p.dtIni) = :ano'; $params[':ano'] = $fAnoInt; }
    if ($fNome !== '')      { $sql .= ' AND p.nome LIKE :nome'; $params[':nome'] = '%' . $fNome . '%'; }
    if ($fCategoria !== '') { $sql .= ' AND p.categoria LIKE :cat'; $params[':cat'] = '%' . $fCategoria . '%'; }
    $sql .= ' ORDER BY p.nome ASC, p.ID ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $lista = $stmt->fetchAll();
} catch (PDOException $e) {
    app_log('[arquivos::lista] ' . $e->getMessage(), 'ERRO');
    $lista = [];
}

foreach ($lista as &$p) {
    $p['_doc'] = patrimonio_getDoc((int) $p['ID']);
}
unset($p);

$categorias = [];
foreach ($lista as $p) {
    $c = trim((string) ($p['categoria'] ?? ''));
    if ($c !== '') $categorias[$c] = true;
}
$categorias = array_keys($categorias);
sort($categorias);

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$qsAtual = http_build_query(array_filter([
    'ano'       => $fAnoInt ?? '',
    'nome'      => $fNome,
    'categoria' => $fCategoria,
], static fn($v) => $v !== '' && $v !== null));

// JSON para o JS (fotos + nota por idPatrimonio)
$arqItens = [];
foreach ($lista as $p) {
    $doc = $p['_doc'] ?? null;
    $arqItens[(int) $p['ID']] = [
        'nome'  => (string) ($p['nome'] ?? ''),
        'fotos' => [
            $doc['foto1'] ?? null,
            $doc['foto2'] ?? null,
            $doc['foto3'] ?? null,
            $doc['foto4'] ?? null,
            $doc['foto5'] ?? null,
        ],
        'nota'  => $doc['nota'] ?? null,
    ];
}

$pageTitle = 'Arquivos — Patrimônio — FBAF';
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

    <div class="c-page-header u-mb-8">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title u-mb-4">Arquivos do Patrimônio</h1>
            <p class="muted c-page-header__subtitle u-m-0">
                Fotos (até 5) e nota fiscal (1) por item de patrimônio.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/fin/patrimonio.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </div>
</section>

<section class="card">
    <h2 class="u-mt-0">Filtros</h2>
    <form method="get" action="/fin/arquivos.php">
        <div class="arq-filtros-campos">
            <div class="form-field">
                <label for="f-ano">Ano</label>
                <select id="f-ano" name="ano">
                    <option value="">— Todos —</option>
                    <?php foreach ($anos as $a): ?>
                        <option value="<?= (int) $a ?>" <?= ((int) $a === $fAnoInt) ? 'selected' : '' ?>>
                            <?= (int) $a ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label for="f-nome">Nome</label>
                <input type="text" id="f-nome" name="nome"
                       value="<?= htmlspecialchars($fNome, ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="Buscar por nome...">
            </div>

            <div class="form-field">
                <label for="f-categoria">Categoria</label>
                <input type="text" id="f-categoria" name="categoria"
                       value="<?= htmlspecialchars($fCategoria, ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="Ex.: Equipamentos" list="arq-cat-sugestoes">
                <datalist id="arq-cat-sugestoes">
                    <?php foreach ($categorias as $c): ?>
                        <option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="u-flex u-gap-8">
                <button type="submit" class="btn">Filtrar</button>
                <a href="/fin/arquivos.php" class="btn btn-secondary">Limpar</a>
            </div>
        </div>
    </form>
</section>

<section class="card">
    <h2 class="fin-bloco-titulo u-mt-0">
        Itens
        <span class="cont">(<?= count($lista) ?> item(ns))</span>
    </h2>

    <?php if (empty($lista)): ?>
        <p class="muted u-m-0">Nenhum patrimônio encontrado com os filtros atuais.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th class="fin-td-thumb">Foto</th>
                    <th>Nome</th>
                    <th class="u-w-200">Responsável</th>
                    <?php if ($podeEditar): ?><th class="u-w-230 u-text-right">Ações</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lista as $p):
                    $idPat = (int) $p['ID'];
                    $nome  = (string) ($p['nome'] ?? '—');
                    $resp  = !empty($p['usuarioCurto'])
                        ? (string) $p['usuarioCurto']
                        : (!empty($p['usuarioNome'])
                            ? (string) $p['usuarioNome']
                            : '#' . (int) ($p['idUsuario'] ?? 0));
                    $doc   = $p['_doc'];
                    $primeiraFoto = patrimonio_primeiraFoto($doc);
                    $temNota = !empty($doc['nota'] ?? '');
                ?>
                    <tr>
                        <td class="fin-td-thumb">
                            <?php if ($primeiraFoto !== null): ?>
                                <img src="<?= htmlspecialchars($primeiraFoto, ENT_QUOTES, 'UTF-8') ?>"
                                     alt="Foto de <?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?>"
                                     class="fin-thumb">
                            <?php else: ?>
                                <span class="fin-thumb-vazio" title="Sem foto">🚫</span>
                            <?php endif; ?>
                            <?php if ($temNota): ?>
                                <span class="fin-badge-nf" title="Possui nota fiscal">📄</span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($resp, ENT_QUOTES, 'UTF-8') ?></td>
                        <?php if ($podeEditar): ?>
                            <td class="u-text-right u-nowrap">
                                <div class="fin-acoes-btns">
                                    <button type="button" class="fin-btn-icon ok"
                                            data-pat-id="<?= $idPat ?>"
                                            data-pat-nome="<?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?>"
                                            onclick="finArqAbrirFoto(this)">📷 Editar Foto</button>
                                    <button type="button" class="fin-btn-icon warn"
                                            data-pat-id="<?= $idPat ?>"
                                            data-pat-nome="<?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?>"
                                            data-nota-url="<?= $temNota ? htmlspecialchars((string) $doc['nota'], ENT_QUOTES, 'UTF-8') : '' ?>"
                                            onclick="finArqAbrirNota(this)">📄 Editar Nota</button>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<dialog id="arq-dialog-foto" class="lay-dialogo">
    <form method="post" enctype="multipart/form-data" id="arq-form-foto">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="upload_foto">
        <input type="hidden" name="idPatrimonio" id="arq-foto-idpat" value="">
        <input type="hidden" name="voltar_qs" value="<?= htmlspecialchars($qsAtual, ENT_QUOTES, 'UTF-8') ?>">

        <h2 id="arq-foto-titulo">Editar foto</h2>

        <div class="form-field">
            <label for="arq-foto-file">Nova foto (JPG/PNG, máx 5 MB)</label>
            <input type="file" id="arq-foto-file" name="foto" accept="image/jpeg,image/png" required>
            <p class="muted u-fs-xs u-mt-4 u-mb-0">
                Ao salvar, a nova vira a <strong>foto 1</strong>. As existentes são empurradas:
                foto 5 ← foto 4, foto 4 ← foto 3, foto 3 ← foto 2, foto 2 ← foto 1.
                A <strong>foto 5</strong> antiga (se existia) será <strong>apagada</strong>.
            </p>
        </div>

        <div class="fin-dialog-thumbs" id="arq-foto-thumbs"></div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="arq-dialog-foto">Cancelar</button>
            <button type="submit" class="btn">Salvar foto</button>
        </div>
    </form>
</dialog>

<dialog id="arq-dialog-nota" class="lay-dialogo">
    <form method="post" enctype="multipart/form-data" id="arq-form-nota">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="upload_nota">
        <input type="hidden" name="idPatrimonio" id="arq-nota-idpat" value="">
        <input type="hidden" name="voltar_qs" value="<?= htmlspecialchars($qsAtual, ENT_QUOTES, 'UTF-8') ?>">

        <h2 id="arq-nota-titulo">Editar nota fiscal</h2>

        <div id="arq-nota-atual" class="fin-nota-info u-hidden">
            Nota fiscal atual: <a href="#" id="arq-nota-atual-link" target="_blank" rel="noopener">Abrir 📄</a>
        </div>

        <div class="form-field u-mt-12">
            <label for="arq-nota-file">Nova nota fiscal (PDF/JPG/JPEG, máx 10 MB)</label>
            <input type="file" id="arq-nota-file" name="nota" accept=".pdf,application/pdf,image/jpeg" required>
            <p class="muted u-fs-xs u-mt-4 u-mb-0">
                Ao salvar, a nota anterior (se existir) será <strong>apagada</strong>.
            </p>
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="arq-dialog-nota">Cancelar</button>
            <button type="submit" class="btn">Salvar nota</button>
        </div>
    </form>
</dialog>

<dialog id="arq-dialog-preview" class="fin-dialog-preview">
    <img id="arq-preview-img" src="" alt="Preview">
    <div class="fin-preview-acoes">
        <button type="button" data-dialog-close="arq-dialog-preview">Fechar</button>
    </div>
</dialog>

<script>
window.FIN_ARQ_ITENS = <?= json_encode($arqItens, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<?php
require_once __DIR__ . '/../lay/rodape.php';