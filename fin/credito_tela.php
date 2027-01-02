<?php
// =========================================================================
// /fin/credito_tela.php — Tela comum de divida.php e multa.php
//
// Quem inclui define $creditoTipo ('divida' | 'multa').
// Acesso: diretoria Financa.
// =========================================================================
declare(strict_types=1);

if (!isset($creditoTipo)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_credito.php';
require_once __DIR__ . '/../sys/fn_log.php';

fin_exigir($creditoTipo, 'ver');

$txt = $creditoTipo === 'multa'
    ? ['titulo' => 'Multas', 'botao' => 'Aplicar', 'um' => 'Multa', 'abertas' => 'Pendentes', 'url' => '/fin/multa.php']
    : ['titulo' => 'Dívidas', 'botao' => 'Registrar', 'um' => 'Dívida', 'abertas' => 'Pendentes', 'url' => '/fin/divida.php'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = null;
    $acao  = $_POST['action'] ?? '';

    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $flash = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
    } elseif ($acao === 'salvar') {
        $alvo = ($_POST['alvo'] ?? '') === 'clube' ? 'clube' : 'usuario';
        [$erros, $dados] = creditoValidar($creditoTipo, $alvo, $_POST);

        if (empty($erros) && ($id = creditoGravar($dados)) !== null) {
            @gravaLog((int) usuario_id(), $dados['idClube'], 'CREDITO', $txt['um'] . " #$id registrada");
            $flash = ['tipo' => 'success', 'texto' => 'Registro salvo.'];
        } else {
            $flash = ['tipo' => 'danger', 'texto' => empty($erros) ? 'Não foi possível salvar.' : implode(' ', $erros)];
            // reabre o diálogo com o que já foi digitado
            $_SESSION['credito_form'] = ['alvo' => $alvo] + array_intersect_key(
                $_POST, array_flip(['idAlvo', 'dtVencimento', 'valor', 'descricao'])
            );
        }
    } elseif ($acao === 'apagar') {
        $id = (int) ($_POST['id'] ?? 0);
        [$ok, $msg] = creditoApagar($id, $creditoTipo);
        if ($ok) @gravaLog((int) usuario_id(), null, 'CREDITO', $txt['um'] . " #$id apagada");
        $flash = ['tipo' => $ok ? 'success' : 'danger', 'texto' => $msg];
    }

    $_SESSION['flash'] = $flash;
    header('Location: ' . $txt['url'], true, 303);
    exit;
}

$flash = $_SESSION['flash'] ?? null;
$form  = $_SESSION['credito_form'] ?? null;
unset($_SESSION['flash'], $_SESSION['credito_form']);

$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$blocos = [$txt['abertas'] => [], 'Outras situações' => []];
$erroLista = false;
$clubes = $usuarios = [];
try {
    foreach (creditoListar($creditoTipo) as $r) {
        $bloco = strtoupper((string) $r['status']) === 'PENDING' ? $txt['abertas'] : 'Outras situações';
        $blocos[$bloco][] = $r;
    }
    $clubes   = creditoListaClubes();
    $usuarios = creditoListaUsuarios();
} catch (PDOException $e) {
    app_log('[fin::credito] ' . $e->getMessage(), 'ERRO');
    $erroLista = true;
}

$pageTitle   = $txt['titulo'] . ' — FBAF';
$activeNav   = 'fin';
$layCssExtra = ['layout_fin_credito'];
$layJsExtra  = ['layout_fin_credito'];
require_once __DIR__ . '/../lay/cabecalho.php';
require_once __DIR__ . '/../lay/topo_federacao.php';
fed_topo('dividas', $txt['url'], $creditoTipo === 'multa' ? '/fin/divida.php' : '/cad/usuario_federacao.php');
?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title"><?= $txt['titulo'] ?></h1>
        </div>
    </div>
</section>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= $h($flash['tipo']) ?>" role="alert"><?= $h($flash['texto']) ?></div>
<?php endif; ?>

<section class="card">
    <div class="cred-acoes">
        <button type="button" class="btn" data-dialog-open="dlg-clube"><?= $txt['botao'] ?> para Clube</button>
        <button type="button" class="btn" data-dialog-open="dlg-usuario"><?= $txt['botao'] ?> para Usuário</button>
    </div>

    <?php if ($erroLista): ?>
        <div class="alert alert-danger">Não foi possível carregar a lista. Confira se a tabela fin_creditos foi criada.</div>
    <?php else: foreach ($blocos as $titulo => $lista): ?>
        <h2 class="cred-titulo"><?= $h($titulo) ?> (<?= count($lista) ?>)</h2>
        <?php if (empty($lista)): ?>
            <p class="muted">Nenhum registro.</p>
        <?php else: ?>
            <table class="table cred-tabela">
                <thead>
                    <tr><th>Vencimento</th><th>Clube / Usuário</th><th>Situação</th><th><span class="cred-oculto">Apagar</span></th></tr>
                </thead>
                <tbody>
                    <?php foreach ($lista as $r):
                        $status = strtoupper((string) $r['status']);
                        $ehClube = $r['idClube'] !== null;
                        $nome = $ehClube ? ($r['nomeClube'] ?? 'Clube #' . $r['idClube'])
                                         : ($r['nomeUsuario'] ?? 'Usuário #' . $r['idUsuario']);
                        $vencida = $status === 'PENDING' && $r['dtVencimento'] < date('Y-m-d');
                    ?>
                        <tr>
                            <td data-rotulo="Vencimento"><?= $h(date('d/m/Y', strtotime((string) $r['dtVencimento']))) ?></td>
                            <td data-rotulo="<?= $ehClube ? 'Clube' : 'Usuário' ?>">
                                <strong><?= $ehClube ? '🏛️' : '👤' ?> <?= $h($nome) ?></strong>
                                <small class="cred-detalhe">R$ <?= number_format((float) $r['valor'], 2, ',', '.') ?> — <?= $h($r['descricao']) ?></small>
                            </td>
                            <td data-rotulo="Situação">
                                <?= $h(creditoStatusRotulo($status)) ?>
                                <?php if ($vencida): ?><small class="cred-vencida">vencida</small><?php endif; ?>
                            </td>
                            <td class="cred-apagar">
                                <?php if (!in_array($status, CREDITO_STATUS_TRAVADOS, true)): ?>
                                    <form method="post" data-confirm="Apagar este registro e a cobrança?">
                                        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                                        <input type="hidden" name="action" value="apagar">
                                        <input type="hidden" name="id" value="<?= (int) $r['ID'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" aria-label="Apagar">🗑️</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    <?php endforeach; endif; ?>
</section>

<?php foreach (['clube' => ['Clube', $clubes], 'usuario' => ['Usuário', $usuarios]] as $alvo => [$rotulo, $opcoes]):
    $v = ($form['alvo'] ?? '') === $alvo ? $form : [];
?>
    <dialog class="lay-dialogo lay-dialogo--sm" id="dlg-<?= $alvo ?>"<?= $v ? ' data-auto-open="1"' : '' ?> aria-labelledby="tit-<?= $alvo ?>">
        <h2 id="tit-<?= $alvo ?>"><?= $txt['botao'] ?> <?= $txt['um'] ?> — <?= $rotulo ?></h2>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
            <input type="hidden" name="action" value="salvar">
            <input type="hidden" name="alvo" value="<?= $alvo ?>">

            <div class="form-field">
                <label for="<?= $alvo ?>-alvo"><?= $rotulo ?></label>
                <select id="<?= $alvo ?>-alvo" name="idAlvo" required>
                    <option value="">— Escolha —</option>
                    <?php foreach ($opcoes as $o): ?>
                        <option value="<?= (int) $o['ID'] ?>"<?= (int) ($v['idAlvo'] ?? 0) === (int) $o['ID'] ? ' selected' : '' ?>><?= $h($o['nome']) ?> (<?= (int) $o['ID'] ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label for="<?= $alvo ?>-venc">Data de vencimento</label>
                <input type="date" id="<?= $alvo ?>-venc" name="dtVencimento" value="<?= $h($v['dtVencimento'] ?? '') ?>" required>
            </div>
            <div class="form-field">
                <label for="<?= $alvo ?>-valor">Valor a ser pago (R$)</label>
                <input type="text" id="<?= $alvo ?>-valor" name="valor" inputmode="decimal" placeholder="0,00" value="<?= $h($v['valor'] ?? '') ?>" required>
            </div>
            <div class="form-field">
                <label for="<?= $alvo ?>-desc">Resumo</label>
                <textarea id="<?= $alvo ?>-desc" name="descricao" rows="3" maxlength="<?= CREDITO_DESCRICAO_MAX ?>" required><?= $h($v['descricao'] ?? '') ?></textarea>
            </div>

            <div class="lay-dialogo-acoes">
                <button type="button" class="btn btn-secondary" data-dialog-close="dlg-<?= $alvo ?>">Cancelar</button>
                <button type="submit" class="btn">Salvar Registro</button>
            </div>
        </form>
    </dialog>
<?php endforeach; ?>

<?php
require_once __DIR__ . '/../lay/rodape.php';
