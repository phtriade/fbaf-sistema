<?php
// =========================================================================
// /cad/clube_perfil.php — Edição do perfil do clube
//
// Editáveis: cnpj, nome, curto, email, logo.
// NÃO editável: dtFundacao (data do cadastro — preenchido em cadastro.php,
//               preservado em toda edição de perfil).
// Email, nome, curto e cnpj são validados como únicos (excluindo o próprio ID).
// Logo: upload + thumbnail com preview via JS (layout.js data-preview-img).
// Nada é salvo automaticamente — só no clique de "Salvar Alterações".
// Sucesso → redireciona para /cad/clube_index.php
//
// CSS específico: /lay/layout_cad.css (via $layCssExtra = ['layout_cad'])
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/fn_clube.php';
require_once __DIR__ . '/fn_usuario.php';

inicia_sessao();
exigir_clube();

$id    = usuario_id();
$clube = $id !== null ? getClube($id) : false;

// Sessão quebrada (clube removido do banco, mas sessão ativa)
if ($clube === false) {
    sessao_encerrar();
    header('Location: /cad/login.php', true, 303);
    exit;
}

// CSRF
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// -------------------------------------------------------------------------
// Helpers de logo (locais)
// -------------------------------------------------------------------------

function _clube_perfil_salvarLogo(array $files, int $idClube)
{
    if (!isset($files['tmp_name'], $files['error'], $files['size'], $files['name'])) {
        app_log('[clube_perfil::_salvarLogo] Estrutura de $_FILES inválida.', 'ERRO');
        return false;
    }
    if ($files['error'] !== UPLOAD_ERR_OK) {
        app_log('[clube_perfil::_salvarLogo] Erro no upload: código ' . $files['error'], 'ERRO');
        return false;
    }
    if ($files['size'] > 2 * 1024 * 1024) {
        app_log('[clube_perfil::_salvarLogo] Arquivo > 2MB.', 'ERRO');
        return false;
    }
    $ext = strtolower(pathinfo($files['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
        app_log('[clube_perfil::_salvarLogo] Extensão não permitida: ' . $ext, 'ERRO');
        return false;
    }
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $files['tmp_name']);
        finfo_close($finfo);
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
            app_log('[clube_perfil::_salvarLogo] MIME não permitido: ' . $mime, 'ERRO');
            return false;
        }
    }
    $baseDir = __DIR__ . '/logo/';
    if (!is_dir($baseDir)) {
        if (!@mkdir($baseDir, 0755, true)) {
            app_log('[clube_perfil::_salvarLogo] Falha ao criar pasta de upload.', 'ERRO');
            return false;
        }
    }
    $nomeArquivo = 'clube_' . $idClube . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destino     = $baseDir . $nomeArquivo;
    if (!move_uploaded_file($files['tmp_name'], $destino)) {
        app_log('[clube_perfil::_salvarLogo] Falha ao mover arquivo.', 'ERRO');
        return false;
    }
    @chmod($destino, 0644);
    return '/cad/logo/' . $nomeArquivo;
}

function _clube_perfil_apagarLogo(?string $caminhoRelativo): void
{
    if ($caminhoRelativo === null || $caminhoRelativo === '') {
        return;
    }
    if (strpos($caminhoRelativo, '/cad/logo/') !== 0) {
        return;
    }
    $absoluto = dirname(__DIR__) . $caminhoRelativo;
    if (is_file($absoluto)) {
        @unlink($absoluto);
    }
}

function _clube_perfil_valorUnico(string $campo, string $valor, int $excluirId): bool
{
    if (!in_array($campo, ['nome', 'curto', 'cnpj', 'email'], true)) {
        return true;
    }
    try {
        $stmt = db()->prepare("SELECT ID FROM cad_clube WHERE $campo = :v AND ID <> :id LIMIT 1");
        $stmt->execute([':v' => $valor, ':id' => $excluirId]);
        return $stmt->fetch() === false;
    } catch (PDOException $e) {
        app_log("[clube_perfil::_valorUnico($campo)] " . $e->getMessage(), 'ERRO');
        return false;
    }
}

// -------------------------------------------------------------------------
// Dados iniciais do formulário (a partir do banco)
// -------------------------------------------------------------------------
$formData = [
    'cnpj'  => (string) ($clube['cnpj']  ?? ''),
    'nome'  => (string) ($clube['nome']  ?? ''),
    'curto' => (string) ($clube['curto'] ?? ''),
    'email' => (string) ($clube['email'] ?? ''),
    'descricao'   => (string) ($clube['descricao']   ?? ''),
    'telefone'    => (string) ($clube['telefone']    ?? ''),
    'instagram'   => (string) ($clube['instagram']   ?? ''),
    'idMunicipio' => (string) ($clube['idMunicipio'] ?? ''),
];
$municipios = listaMunicipios();
$logoAtual = (string) ($clube['logo'] ?? '');

$flash = null;

// -------------------------------------------------------------------------
// POST
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData = [
        'cnpj'  => trim($_POST['cnpj']  ?? ''),
        'nome'  => trim($_POST['nome']  ?? ''),
        'curto' => trim($_POST['curto'] ?? ''),
        'email' => trim($_POST['email'] ?? ''),
    ] + clubeSiteDoPost($_POST);

    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $flash = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
    } else {
        $erros = [];

        // Validações básicas
        if ($formData['nome'] === '') {
            $erros[] = 'Informe o nome do clube.';
        }
        if ($formData['email'] === '' || !filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
            $erros[] = 'Informe um email válido.';
        }
        if ($formData['curto'] !== '' && strlen($formData['curto']) > 10) {
            $erros[] = 'A sigla deve ter no máximo 10 caracteres.';
        }
        if ($formData['cnpj'] !== '' && strlen($formData['cnpj']) > 18) {
            $erros[] = 'O CNPJ deve ter no máximo 18 caracteres.';
        }

        [$dadosSite, $errosSite] = clubeSiteValidar($formData);
        $erros = array_merge($erros, $errosSite);

        // Unicidade: nome / curto / cnpj (em cad_clube, excluindo o próprio ID)
        if (empty($erros)) {
            if ($formData['nome'] !== '' && !_clube_perfil_valorUnico('nome', $formData['nome'], $id)) {
                $erros[] = 'Já existe outro clube com este nome.';
            }
            if ($formData['curto'] !== '' && !_clube_perfil_valorUnico('curto', $formData['curto'], $id)) {
                $erros[] = 'Esta sigla já está em uso por outro clube.';
            }
            if ($formData['cnpj'] !== '' && !_clube_perfil_valorUnico('cnpj', $formData['cnpj'], $id)) {
                $erros[] = 'Este CNPJ já está cadastrado em outro clube.';
            }
        }

        // Unicidade do email: não pode existir em cad_usuario nem em outro clube
        if (empty($erros)) {
            $emailEmUso = false;

            if (!_clube_perfil_valorUnico('email', $formData['email'], $id)) {
                $emailEmUso = true;
            }
            if (!$emailEmUso) {
                $outroUsuario = getUsuarioByEmail($formData['email']);
                if ($outroUsuario !== false) {
                    $emailEmUso = true;
                }
            }
            if ($emailEmUso) {
                $erros[] = 'Este email já está cadastrado em outro cadastro.';
            }
        }

        // Se não houve erro, tenta salvar
        if (empty($erros)) {
            // 1) Upload da logo (se houver)
            $novaLogoPath = null;
            if (!empty($_FILES['logo']) && $_FILES['logo']['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($_FILES['logo']['error'] === UPLOAD_ERR_OK) {
                    $novaLogoPath = _clube_perfil_salvarLogo($_FILES['logo'], $id);
                    if ($novaLogoPath === false) {
                        $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar. Tente novamente.'];
                    }
                } else {
                    app_log('[clube_perfil] Erro de upload de logo: código ' . $_FILES['logo']['error'], 'ERRO');
                    $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar. Tente novamente.'];
                }
            }

            // 2) Monta o array de atualização
            if ($flash === null) {
                $update = [
                    'cnpj'  => $formData['cnpj']  !== '' ? $formData['cnpj']  : null,
                    'nome'  => $formData['nome'],
                    'curto' => $formData['curto'] !== '' ? $formData['curto'] : null,
                    'email' => $formData['email'],
                ] + $dadosSite;
                if ($novaLogoPath !== null) {
                    $update['logo'] = $novaLogoPath;
                }

                // dtFundacao = data do cadastro. Já vem preenchido pelo cadastro.php;
                // se ainda estiver vazio (clube legado), define como hoje.
                // Uma vez definido, nunca é alterado via perfil.
                if (empty($clube['dtFundacao'])) {
                    $update['dtFundacao'] = date('Y-m-d');
                }

                if (!atualizaClube($id, $update)) {
                    if ($novaLogoPath !== null) {
                        _clube_perfil_apagarLogo($novaLogoPath);
                    }
                    $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar. Tente novamente.'];
                } else {
                    if ($novaLogoPath !== null && $logoAtual !== '' && $logoAtual !== $novaLogoPath) {
                        _clube_perfil_apagarLogo($logoAtual);
                    }
                    $_SESSION['user_nome'] = $formData['nome'];
                    @gravaLog(null, $id, 'PERFIL', 'Perfil do clube atualizado');
                    header('Location: /cad/clube_index.php', true, 303);
                    exit;
                }
            }
        } else {
            $flash = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
        }
    }
}

$pageTitle = 'Perfil do clube — FBAF';
$activeNav = 'config';
$layCssExtra = ['layout_cad'];
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card c-container c-container--lg">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Perfil do clube</h1>
            <p class="muted c-page-header__subtitle">
                Edite os dados do clube. As alterações só são gravadas ao clicar em <strong>Salvar Alterações</strong>.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/clube_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </header>

    <?php if ($flash !== null): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
            <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

        <!-- Logo -->
        <div class="form-field">
            <label>Logo</label>
            <div class="c-upload-row">
                <img id="logo-preview"
                     src="<?= $logoAtual !== '' ? htmlspecialchars($logoAtual, ENT_QUOTES, 'UTF-8') : '' ?>"
                     alt="Logo atual"
                     class="logo-preview<?= $logoAtual === '' ? ' u-hidden' : '' ?>">
                <div id="logo-placeholder"
                     class="logo-placeholder<?= $logoAtual !== '' ? ' u-hidden' : '' ?>">Sem logo</div>

                <div class="u-flex-1 u-min-w-200">
                    <input type="file" id="logo" name="logo" accept="image/jpeg,image/png"
                           data-preview-img="logo-preview"
                           data-preview-placeholder="logo-placeholder">
                    <p class="c-hint">
                        JPG ou PNG, máx. 2 MB. Selecione uma nova logo e clique em <strong>Salvar Alterações</strong>.
                    </p>
                </div>
            </div>
        </div>

        <!-- Nome -->
        <div class="form-field">
            <label for="nome">Nome do clube *</label>
            <input type="text" id="nome" name="nome" required maxlength="150"
                   value="<?= htmlspecialchars($formData['nome'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <!-- Sigla -->
        <div class="form-field">
            <label for="curto">Sigla (abreviação)</label>
            <input type="text" id="curto" name="curto" maxlength="10"
                   value="<?= htmlspecialchars($formData['curto'], ENT_QUOTES, 'UTF-8') ?>">
            <p class="c-hint">Ex.: CETA, ATIBAIA. Máx. 10 caracteres. Deve ser única.</p>
        </div>

        <!-- Email -->
        <div class="form-field">
            <label for="email">Email *</label>
            <input type="email" id="email" name="email" required maxlength="100" autocomplete="email"
                   value="<?= htmlspecialchars($formData['email'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <!-- CNPJ -->
        <div class="form-field">
            <label for="cnpj">CNPJ</label>
            <input type="text" id="cnpj" name="cnpj" maxlength="18" placeholder="00.000.000/0000-00"
                   value="<?= htmlspecialchars($formData['cnpj'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <?php require __DIR__ . '/clube_campos_site.php'; ?>

        <div class="c-form-actions">
            <button type="submit" class="btn">Salvar Alterações</button>
        </div>
    </form>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';