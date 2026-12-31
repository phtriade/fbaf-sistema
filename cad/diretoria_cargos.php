<?php
// =========================================================================
// /cad/diretoria_cargos.php — Definição dos cargos da diretoria
//
// Acesso: Presidência (acessDiretoria) ou Master.
// Altera somente o campo cad_usuario.cargo.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../sys/fn_cargo.php';

inicia_sessao();
exigir_usuario();

if (opcao_diretoria_atual() !== 'Presidencia' && !is_master()) {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Área restrita à Presidência.'];
    header('Location: /cad/usuario_federacao.php', true, 303);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = null;
    $id    = (int) ($_POST['idUsuario'] ?? 0);

    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $flash = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
    } else {
        [$cargo, $erro] = cargoDoPost($_POST);
        try {
            $stmt = db()->prepare('SELECT nome FROM cad_usuario WHERE ID = :id');
            $stmt->execute([':id' => $id]);
            $nome = $stmt->fetchColumn();

            if ($erro !== null) {
                $flash = ['tipo' => 'danger', 'texto' => $erro];
            } elseif ($nome === false) {
                $flash = ['tipo' => 'danger', 'texto' => 'Escolha um usuário.'];
            } else {
                db()->beginTransaction();
                $anteriores = cargoLiberarOutros($cargo, $id);
                $stmt = db()->prepare('UPDATE cad_usuario SET cargo = :c WHERE ID = :id');
                $stmt->execute([':c' => $cargo, ':id' => $id]);
                db()->commit();

                @gravaLog((int) usuario_id(), null, 'CARGO', "Usuário ID $id: cargo " . ($cargo ?? '(removido)'));
                $texto = $cargo === null ? "Cargo removido de $nome." : "$nome agora é $cargo.";
                if (!empty($anteriores)) $texto .= ' Cargo retirado de ' . implode(', ', $anteriores) . '.';
                $flash = ['tipo' => 'success', 'texto' => $texto];
            }
        } catch (PDOException $e) {
            if (db()->inTransaction()) db()->rollBack();
            app_log('[diretoria_cargos] ' . $e->getMessage(), 'ERRO');
            $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar.'];
        }
    }

    $_SESSION['flash'] = $flash;
    header('Location: /cad/diretoria_cargos.php', true, 303);
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$h         = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$usuarios  = db()->query('SELECT ID, nome, cargo FROM cad_usuario ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC);
$ocupantes = cargoOcupantes();

$pageTitle = 'Cargos da diretoria — FBAF';
$activeNav = 'inicio';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Cargos da diretoria</h1>
            <p class="muted c-page-header__subtitle">O que for definido aqui aparece na página pública de Dirigentes.</p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_federacao.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </div>
</section>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= $h($flash['tipo']) ?>" role="alert"><?= $h($flash['texto']) ?></div>
<?php endif; ?>

<section class="card">
    <h2>Definir ou remover cargo</h2>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
        <div class="form-field">
            <label for="idUsuario">Usuário</label>
            <select id="idUsuario" name="idUsuario" required>
                <option value="">— Escolha —</option>
                <?php foreach ($usuarios as $u): ?>
                    <option value="<?= (int) $u['ID'] ?>"><?= $h($u['nome']) ?> (<?= (int) $u['ID'] ?>)<?= !empty($u['cargo']) ? ' — ' . $h($u['cargo']) : '' ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?= cargoCamposHtml('') ?>
        <p class="muted">Presidente, Vice e Diretores têm um único ocupante: ao escolher outra pessoa, o anterior perde o cargo.</p>
        <button type="submit" class="btn">Salvar</button>
    </form>
</section>

<section class="card">
    <h2>Cargos ocupados</h2>
    <?php if (empty($ocupantes)): ?>
        <p class="muted">Nenhum cargo definido.</p>
    <?php else: ?>
        <table class="table">
            <thead><tr><th>Cargo</th><th>Nome</th></tr></thead>
            <tbody>
                <?php foreach ($ocupantes as $o): ?>
                    <tr><td><?= $h($o['cargo']) ?></td><td><?= $h($o['nome']) ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';
