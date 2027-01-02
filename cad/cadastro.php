<?php
// =========================================================================
// /cad/cadastro.php — Cadastro de novo usuário ou clube (versão simplificada)
//
// Campos: tipo (usuário/clube), nome, email, senha, confirmar senha.
// CPF, CNPJ e sigla ("curto") ficam NULL no banco — admin preenche depois.
// dtFiliado (usuário) e dtFundacao (clube) recebem a data do cadastro.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/fn_usuario.php';
require_once __DIR__ . '/fn_clube.php';

inicia_sessao();

// Se já logado, redireciona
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
$formData = [
    'tipo'  => 'usuario',
    'nome'  => '',
    'email' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Preserva dados digitados para re-render em caso de erro
    $formData = [
        'tipo'  => $_POST['tipo'] ?? 'usuario',
        'nome'  => trim($_POST['nome'] ?? ''),
        'email' => trim($_POST['email'] ?? ''),
    ];

    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $flash = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
    } else {
        $senha  = $_POST['senha'] ?? '';
        $senha2 = $_POST['senha2'] ?? '';

        $erros = [];

        if (!in_array($formData['tipo'], ['usuario', 'clube'], true)) {
            $erros[] = 'Tipo de cadastro inválido.';
        }
        if ($formData['nome'] === '') {
            $erros[] = 'Informe o nome.';
        }
        if ($formData['email'] === '' || !filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
            $erros[] = 'Informe um email válido.';
        }
        if (strlen($senha) < 6) {
            $erros[] = 'A senha deve ter no mínimo 6 caracteres.';
        }
        if ($senha !== $senha2) {
            $erros[] = 'As senhas não conferem.';
        }

        // Email já cadastrado em qualquer tabela (evita ambiguidade no login)
        if (
            $formData['email'] !== ''
            && filter_var($formData['email'], FILTER_VALIDATE_EMAIL)
        ) {
            if (
                getUsuarioByEmail($formData['email']) !== false
                || getClubeByEmail($formData['email']) !== false
            ) {
                $erros[] = 'Este email já está cadastrado.';
            }
        }

        if (empty($erros)) {
            $dadosComuns = [
                'nome'  => $formData['nome'],
                'email' => $formData['email'],
            ];

            $id = false;

            if ($formData['tipo'] === 'usuario') {
                $dados = $dadosComuns + [
                    'regularidade' => 'Pendente',
                    'acessFiliado' => 'Visitante',
					'acessClube' => 'Integrante',
					'acessDiretoria' => 'Não',
					'acessSistema' => 'Não',
                    'dtFiliado'    => date('Y-m-d'),   // data do cadastro
                ];
                $id = gravaUsuario($dados);
                if ($id !== false) {
                    if (!setSenhaUsuario((int) $id, $senha)) {
                        apagaUsuario((int) $id);
                        $id = false;
                    } else {
                        gravaLog((int) $id, null, 'NOVO_USR', 'Cadastro de usuário: ' . $formData['email']);
                    }
                }
            } else { // clube
                $dados = $dadosComuns + [
                    'regularidade' => 'Pendente',
                    'dtFundacao'   => date('Y-m-d'),   // data do cadastro
                ];
                $id = gravaClube($dados);
                if ($id !== false) {
                    if (!setSenhaClube((int) $id, $senha)) {
                        apagaClube((int) $id);
                        $id = false;
                    } else {
                        gravaLog(null, (int) $id, 'NOVO_CLB', 'Cadastro de clube: ' . $formData['email']);
                    }
                }
            }

            if ($id === false) {
                $flash = [
                    'tipo'  => 'danger',
                    'texto' => 'Não foi possível concluir o cadastro. Se for clube, verifique se o nome já existe. Caso contrário, tente novamente.',
                ];
            } else {
                header('Location: /cad/login.php?registrado=1', true, 303);
                exit;
            }
        } else {
            $flash = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
        }
    }
}

$pageTitle = 'Novo cadastro — FBAF';
$activeNav = 'cad';
require_once __DIR__ . '/../lay/cabecalho_pub.php';
?>

<section class="card c-container c-container--sm">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Novo cadastro</h1>
            <p class="muted c-page-header__subtitle">Cadastre-se como atleta/filiado (pessoa física) ou como clube.</p>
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
            <label>Tipo de cadastro</label>
            <div class="u-flex u-flex-wrap u-gap-16 u-mt-6">
                <label class="c-checkbox-row">
                    <input type="radio" name="tipo" value="usuario"
                           <?= $formData['tipo'] === 'usuario' ? 'checked' : '' ?>>
                    Usuário (pessoa física)
                </label>
                <label class="c-checkbox-row">
                    <input type="radio" name="tipo" value="clube"
                           <?= $formData['tipo'] === 'clube' ? 'checked' : '' ?>>
                    Clube
                </label>
            </div>
        </div>

        <div class="form-field">
            <label for="nome">Nome</label>
            <input type="text" id="nome" name="nome" required maxlength="150"
                   value="<?= htmlspecialchars($formData['nome'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="form-field">
            <label for="email">Email</label>
            <input type="email" id="email" name="email" required maxlength="100" autocomplete="email"
                   value="<?= htmlspecialchars($formData['email'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="form-field">
            <label for="senha">Senha</label>
            <input type="password" id="senha" name="senha" required minlength="6" autocomplete="new-password">
        </div>

        <div class="form-field">
            <label for="senha2">Confirmar senha</label>
            <input type="password" id="senha2" name="senha2" required minlength="6" autocomplete="new-password">
        </div>

        <div class="u-flex u-flex-wrap u-gap-10 u-mt-14">
            <button type="submit" class="btn">Cadastrar</button>
            <a href="/cad/login.php" class="btn btn-secondary">Voltar ao login</a>
        </div>
    </form>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';