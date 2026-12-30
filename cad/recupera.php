<?php
// =========================================================================
// /cad/recupera.php — Recuperação de senha (usuário ou clube)
//
// Modo 1 (bloco 1): via E-MAIL
//   - Digita o e-mail, sistema gera senha aleatória (8 dígitos),
//     grava em cad_usuario/cad_clube, envia e-mail com senha + link
//   - Ao clicar no link (?codigo=XXX), confirma a troca
//
// Modo 2 (bloco 2): via NOME + DT.NASCIMENTO + CPF (somente usuário)
//   - Valida os três campos; se OK, abre dialog para nova senha
//
// Acesso público (não exige login).
// CSS específico: /lay/layout_cad.css (via $layCssExtra = ['layout_cad'])
// JS: /lay/layout.js (global — auto-open + data-dialog-close)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../sys/fn_recupera.php';

inicia_sessao();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$flash = null;

// -------------------------------------------------------------------------
// ?codigo=XXX → confirma token (link do e-mail)
// -------------------------------------------------------------------------
$tokenConfirmado = null;
if (!empty($_GET['codigo'])) {
    $tok = recupera_confirmarToken((string) $_GET['codigo']);
    if ($tok !== null) {
        $tokenConfirmado = $tok;
        @gravaLog(
            $tok['tipo'] === 'usuario' ? $tok['ID'] : null,
            $tok['tipo'] === 'clube'   ? $tok['ID'] : null,
            'RECUPERA_OK',
            "Confirmação de recuperação de senha via link"
        );
    } else {
        $flash = ['tipo' => 'danger', 'texto' => 'Código de recuperação inválido ou expirado.'];
    }
}

// -------------------------------------------------------------------------
// POST
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $flash = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
    } else {
        $action = $_POST['action'] ?? '';

        // -------- Modo 1: enviar senha aleatória por e-mail --------
        if ($action === 'enviar_email') {
            $email = trim((string) ($_POST['email'] ?? ''));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $flash = ['tipo' => 'danger', 'texto' => 'Informe um e-mail válido.'];
            } else {
                $baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://')
                         . ($_SERVER['HTTP_HOST'] ?? 'localhost');
                $ok = recupera_porEmail($email, $baseUrl);
                // Mensagem genérica para não enumerar contas
                $flash = ['tipo' => 'success', 'texto' => 'Se o e-mail estiver cadastrado, você receberá a senha temporária e o link de confirmação.'];
                if ($ok) {
                    @gravaLog(null, null, 'RECUPERA_MAIL', "Solicitou recuperação via e-mail: $email");
                } else {
                    app_log('[recupera::enviar_email] falha para ' . $email, 'AVISO');
                }
            }
        }

        // -------- Modo 2a: validar CPF+dtNasc+nome --------
        if ($action === 'validar_cpf') {
            $nome   = trim((string) ($_POST['nome']   ?? ''));
            $dtNasc = trim((string) ($_POST['dtNasc'] ?? ''));
            $cpf    = trim((string) ($_POST['cpf']    ?? ''));

            $idVal = recupera_validarCpfDtNasc($nome, $dtNasc, $cpf);
            if ($idVal === null) {
                $flash = ['tipo' => 'danger', 'texto' => 'Dados não conferem. Verifique nome completo, data de nascimento e CPF.'];
            } else {
                // Guarda o ID na sessão — o dialog só abre após validação
                $_SESSION['recupera_id_usuario'] = $idVal;
                $_SESSION['recupera_nome']       = $nome;
            }
        }

        // -------- Modo 2b: salvar nova senha --------
        if ($action === 'salvar_senha') {
            $idVal = $_SESSION['recupera_id_usuario'] ?? 0;
            if ($idVal <= 0) {
                $flash = ['tipo' => 'danger', 'texto' => 'Sessão de recuperação expirada. Recomece o processo.'];
            } else {
                $s1 = (string) ($_POST['senha']  ?? '');
                $s2 = (string) ($_POST['senha2'] ?? '');
                if (strlen($s1) < 6) {
                    $flash = ['tipo' => 'danger', 'texto' => 'A senha deve ter no mínimo 6 caracteres.'];
                } elseif ($s1 !== $s2) {
                    $flash = ['tipo' => 'danger', 'texto' => 'As senhas não conferem.'];
                } elseif (!recupera_salvarSenhaUsuario((int) $idVal, $s1)) {
                    $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar a senha. Tente novamente.'];
                } else {
                    @gravaLog((int) $idVal, null, 'RECUPERA_CPF', 'Senha redefinida via CPF+dtNasc');
                    unset($_SESSION['recupera_id_usuario'], $_SESSION['recupera_nome']);
                    header('Location: /cad/login.php?recuperado=1', true, 303);
                    exit;
                }
            }
        }
    }
}

// Usuário validado (para reabrir o dialog de nova senha em caso de erro de senha)
$idRecuperaValido = $_SESSION['recupera_id_usuario'] ?? 0;
$nomeRecupera     = $_SESSION['recupera_nome']       ?? '';

$pageTitle = 'Recuperar senha — FBAF';
$activeNav = '';
$layCssExtra = ['layout_cad'];
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($tokenConfirmado !== null): ?>
    <section class="card c-container c-container--sm">
        <h1 class="u-mb-4">Senha redefinida</h1>
        <p class="muted u-mt-0 u-mb-16">
            A confirmação foi concluída. Use a senha temporária recebida por e-mail
            para entrar no sistema — recomendamos alterá-la depois no perfil.
        </p>
        <p>
            <a href="/cad/login.php" class="btn">Ir para o login</a>
        </p>
    </section>

<?php else: ?>

<section class="card c-container c-container--sm">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Recuperar senha</h1>
            <p class="muted c-page-header__subtitle">Escolha uma das formas de recuperação.</p>
        </div>
        <a href="/cad/login.php" class="btn btn-secondary btn-sm">← Voltar</a>
    </header>

    <?php if ($flash !== null): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
            <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>
</section>

<!-- ============================ BLOCO 1: via E-MAIL ============================ -->
<section class="card c-container c-container--sm u-mt-16">
    <h2 class="rec-titulo">📧 Recuperar via e-mail</h2>
    <p class="rec-desc">
        Informe o e-mail cadastrado (usuário ou clube). Você receberá
        uma <strong>senha temporária de 8 dígitos</strong> e um link de
        confirmação para validar a troca.
    </p>

    <form method="post" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="enviar_email">

        <div class="form-field">
            <label for="email">E-mail cadastrado *</label>
            <input type="email" id="email" name="email" required maxlength="100"
                   autocomplete="email"
                   value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="u-mt-12">
            <button type="submit" class="btn">Enviar Senha Aleatória para Email</button>
        </div>
    </form>
</section>

<!-- ============================ BLOCO 2: via CPF + dtNasc ============================ -->
<section class="card c-container c-container--sm u-mt-16">
    <h2 class="rec-titulo">🪪 Recuperar via dados pessoais (somente usuário)</h2>
    <p class="rec-desc">
        Informe seu nome completo, data de nascimento e CPF.
        Se os dados conferirem, você poderá definir uma nova senha na hora.
        (Clubes <strong>não</strong> podem usar este método.)
    </p>

    <form method="post" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="validar_cpf">

        <div class="form-field">
            <label for="nome">Nome completo *</label>
            <input type="text" id="nome" name="nome" required maxlength="150"
                   value="<?= htmlspecialchars($_POST['nome'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="form-field">
            <label for="dtNasc">Data de nascimento *</label>
            <input type="date" id="dtNasc" name="dtNasc" required
                   value="<?= htmlspecialchars($_POST['dtNasc'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="form-field">
            <label for="cpf">CPF *</label>
            <input type="text" id="cpf" name="cpf" required maxlength="14"
                   placeholder="000.000.000-00"
                   value="<?= htmlspecialchars($_POST['cpf'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="u-mt-12">
            <button type="submit" class="btn btn-secondary">Validar dados</button>
        </div>
    </form>
</section>

<?php endif; ?>

<!-- ============================ DIALOG: NOVA SENHA ============================ -->
<dialog id="dialog-nova-senha" class="lay-dialogo lay-dialogo--sm"<?= $idRecuperaValido > 0 ? ' data-auto-open="1"' : '' ?>>
    <form method="post" id="form-nova-senha">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="salvar_senha">

        <h2>Definir nova senha</h2>
        <p class="muted u-mt-0 u-fs-md">
            Dados validados<strong><?= $nomeRecupera !== '' ? ' — ' . htmlspecialchars($nomeRecupera, ENT_QUOTES, 'UTF-8') : '' ?></strong>.
            Escolha a nova senha.
        </p>

        <div class="form-field">
            <label for="senha">Nova senha *</label>
            <input type="password" id="senha" name="senha" required minlength="6" autocomplete="new-password">
        </div>
        <div class="form-field">
            <label for="senha2">Confirmar nova senha *</label>
            <input type="password" id="senha2" name="senha2" required minlength="6" autocomplete="new-password">
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-nova-senha">Cancelar</button>
            <button type="submit" class="btn">Salvar nova senha</button>
        </div>
    </form>
</dialog>

<?php
require_once __DIR__ . '/../lay/rodape.php';