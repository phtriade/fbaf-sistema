<?php
// =========================================================================
// /cad/login.php — Tela de login (usuário ou clube, por email)
//
// Após login bem-sucedido:
//   - usuário → /cad/usuario_index.php
//   - clube   → /cad/clube_index.php
//
// CSS específico: /lay/layout_cad.css (via $layCssExtra = ['layout_cad'])
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/fn_usuario.php';
require_once __DIR__ . '/fn_clube.php';

inicia_sessao();

// Se já logado, redireciona para a página do respectivo tipo
if (usuario_logado()) {
    header('Location: ' . (usuario_tipo() === 'usuario'
        ? '/cad/usuario_index.php'
        : '/cad/clube_index.php'), true, 303);
    exit;
}

// CSRF
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$flash = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $flash = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página e tente novamente.'];
    } else {
        $email = trim($_POST['email'] ?? '');
        $senha = $_POST['senha'] ?? '';

        if ($email === '' || $senha === '') {
            $flash = ['tipo' => 'danger', 'texto' => 'Informe email e senha.'];
        } else {
            // 1) Tenta como usuário
            $user = getUsuarioByEmail($email);
            if ($user !== false && verificaSenhaUsuario((int) $user['ID'], $senha)) {
                sessao_iniciar_login_usuario($user);
                gravaLog((int) $user['ID'], $user['idClube'] ?? null, 'LOGIN', 'Login usuário: ' . $email);
                header('Location: /cad/usuario_index.php', true, 303);
                exit;
            }

            // 2) Tenta como clube
            $clube = getClubeByEmail($email);
            if ($clube !== false && verificaSenhaClube((int) $clube['ID'], $senha)) {
                sessao_iniciar_login_clube($clube);
                gravaLog(null, (int) $clube['ID'], 'LOGIN', 'Login clube: ' . $email);
                header('Location: /cad/clube_index.php', true, 303);
                exit;
            }

            // 3) Nada funcionou — mensagem genérica (evita enumeração de contas)
            $flash = ['tipo' => 'danger', 'texto' => 'Email ou senha inválidos.'];
        }
    }
}

// Flash vindo de cadastro.php (?registrado=1) — só mostra se não há erro de POST
if ($flash === null && isset($_GET['registrado'])) {
    $flash = ['tipo' => 'success', 'texto' => 'Cadastro realizado. Faça login.'];
}

// Flash vindo de recupera.php (?recuperado=1)
if ($flash === null && isset($_GET['recuperado'])) {
    $flash = ['tipo' => 'success', 'texto' => 'Senha redefinida. Faça login com a nova senha.'];
}

$pageTitle = 'Entrar — FBAF';
$activeNav = 'cad';
$layCssExtra = ['layout_cad'];
require_once __DIR__ . '/../lay/cabecalho_pub.php';
?>

<section class="card c-container c-container--xs">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Entrar</h1>
            <p class="muted c-page-header__subtitle">Acesse com o email cadastrado na federação.</p>
        </div>
        <a href="/" class="btn btn-secondary btn-sm">← Voltar</a>
    </header>

    <?php if ($flash !== null): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
            <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <form method="post" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

        <div class="form-field">
            <label for="email">Email</label>
            <input type="email" id="email" name="email" required autocomplete="username"
                   value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="form-field">
            <label for="senha">Senha</label>
            <input type="password" id="senha" name="senha" required autocomplete="current-password">
        </div>

        <!-- Botões em 2 linhas: [Entrar | Sair] / [Novo Cadastro | Esqueci Senha] -->
        <div class="login-botoes">
            <div class="login-linha">
                <button type="submit" class="btn">Entrar</button>
                <a href="/cad/logout.php" class="btn btn-danger">Sair</a>
            </div>
            <div class="login-linha">
                <a href="/cad/cadastro.php" class="btn btn-secondary">Novo Cadastro</a>
                <a href="/cad/recupera.php" class="btn btn-secondary">Esqueci a Senha</a>
            </div>
        </div>
    </form>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';