<?php
// =========================================================================
// /adm/adm_diverso.php — Ferramentas "Diversos" do painel Master
//
// Acesso: exigir_master()
// Mostra botões para ferramentas administrativas diversas e gerencia
// as imagens e o destaque do mês da página inicial.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../sys/fn_site.php';

inicia_sessao();
exigir_master();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ok = null;
    $erros = [];
    $acao = $_POST['action'] ?? '';

    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        // POST vazio também acontece quando os arquivos passam do limite do servidor
        $erros[] = empty($_POST) ? 'Envio grande demais: mande menos fotos de cada vez.' : 'Sessão expirada. Recarregue a página.';
    } elseif ($acao === 'add_rolagem') {
        $enviadas = 0;
        $f = $_FILES['fotos'] ?? null;
        foreach (($f['name'] ?? []) as $i => $nomeOriginal) {
            if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
            $destino = SITE_ROLAGEM_DIR . 'rol_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.jpg';
            $erro = siteSalvarImagem($f['tmp_name'][$i], $f['error'][$i], $f['size'][$i], $destino);
            if ($erro === null) $enviadas++;
            else $erros[] = basename((string) $nomeOriginal) . ': ' . $erro;
        }
        if ($enviadas > 0) $ok = "$enviadas imagem(ns) adicionada(s).";
        elseif (empty($erros)) $erros[] = 'Selecione ao menos uma imagem.';
    } elseif ($acao === 'del_rolagem') {
        $nome = (string) ($_POST['arquivo'] ?? '');
        // só apaga o que está na lista da própria pasta
        if (in_array($nome, siteRolagemArquivos(), true) && @unlink(SITE_ROLAGEM_DIR . $nome)) {
            $ok = 'Imagem excluída.';
        } else {
            $erros[] = 'Não foi possível excluir a imagem.';
        }
    } elseif ($acao === 'destaque') {
        $texto = trim(str_replace("\r\n", "\n", (string) ($_POST['texto'] ?? '')));
        if (mb_strlen($texto) > SITE_TEXTO_MAX) {
            $erros[] = 'O texto do destaque deve ter no máximo ' . SITE_TEXTO_MAX . ' caracteres.';
        } elseif (!siteGravaDestaqueTexto($texto)) {
            $erros[] = 'Não foi possível gravar o texto.';
        } else {
            $ok = 'Destaque salvo.';
        }
        $foto = $_FILES['foto'] ?? null;
        if (empty($erros) && $foto !== null && $foto['error'] !== UPLOAD_ERR_NO_FILE) {
            $erro = siteSalvarImagem($foto['tmp_name'], $foto['error'], $foto['size'], SITE_DESTAQUE_DIR . 'destaque.jpg', 1200);
            if ($erro !== null) { $erros[] = $erro; $ok = null; }
        }
    }

    if ($ok !== null) @gravaLog((int) usuario_id(), null, 'SITE', $ok);
    $_SESSION['flash'] = !empty($erros)
        ? ['tipo' => 'danger',  'texto' => trim(($ok ?? '') . ' ' . implode(' ', $erros))]
        : ['tipo' => 'success', 'texto' => (string) $ok];
    header('Location: /adm/adm_diverso.php', true, 303);
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$h            = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$fotos        = siteRolagemArquivos();
$temDestaque  = is_file(SITE_DESTAQUE_DIR . 'destaque.jpg');

$layCssExtra = ['layout_adm_diverso'];
$pageTitle = 'Diversos — Sistema — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Diversos</h1>
            <p class="muted c-page-header__subtitle">Ferramentas administrativas do sistema (Master).</p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </div>

    <nav class="btn-grid" aria-label="Ferramentas diversas">
        <a href="/adm/adm_log.php" class="btn">
            <span class="btn-icon" aria-hidden="true">📜</span>
            LOG
        </a>
    </nav>
</section>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= $h($flash['tipo']) ?>" role="alert"><?= $h($flash['texto']) ?></div>
<?php endif; ?>

<section class="card">
    <h2>Página inicial — rolagem de fotos</h2>
    <p class="muted">Proporção ideal 2:1 (1200×600). Outras proporções são cortadas na parte de baixo.</p>

    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
        <input type="hidden" name="action" value="add_rolagem">
        <div class="form-field">
            <input type="file" name="fotos[]" accept="image/jpeg,image/png,image/webp" multiple required>
        </div>
        <button type="submit" class="btn">Adicionar fotos</button>
    </form>

    <?php if (empty($fotos)): ?>
        <p class="muted">Nenhuma foto na pasta /img/rolagem.</p>
    <?php else: ?>
        <div class="site-fotos">
            <?php foreach ($fotos as $nome): ?>
                <form method="post" class="site-foto" data-confirm="Excluir esta foto?">
                    <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                    <input type="hidden" name="action" value="del_rolagem">
                    <input type="hidden" name="arquivo" value="<?= $h($nome) ?>">
                    <img src="<?= $h(siteImgUrl('rolagem', $nome)) ?>" alt="<?= $h($nome) ?>" loading="lazy">
                    <button type="submit" class="btn btn-secondary btn-sm">Excluir</button>
                </form>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Página inicial — destaque do mês</h2>

    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
        <input type="hidden" name="action" value="destaque">

        <?php if ($temDestaque): ?>
            <img class="site-destaque-atual" src="<?= $h(siteImgUrl('destaque', 'destaque.jpg')) ?>" alt="Destaque atual">
        <?php endif; ?>

        <div class="form-field">
            <label for="foto">Foto <?= $temDestaque ? '(envie só se quiser trocar)' : '' ?></label>
            <input type="file" id="foto" name="foto" accept="image/jpeg,image/png,image/webp">
            <small class="muted">Aparece em formato quadrado na página inicial.</small>
        </div>

        <div class="form-field">
            <label for="texto">Texto do destaque</label>
            <textarea id="texto" name="texto" rows="6" maxlength="<?= SITE_TEXTO_MAX ?>"><?= $h(siteDestaqueTexto()) ?></textarea>
        </div>

        <button type="submit" class="btn">Salvar destaque</button>
    </form>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';