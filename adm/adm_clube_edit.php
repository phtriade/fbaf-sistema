<?php
// =========================================================================
// /adm/adm_clube_edit.php — Edição de clube (Master)
//
// Edita todos os campos de cad_clube, exceto ID.
// Senha tem tratamento especial (password_hash via setSenhaClube).
// Logo: upload/remoção com preview.
// Acesso: exigir_master()
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../cad/fn_clube.php';
require_once __DIR__ . '/../cad/fn_usuario.php';

inicia_sessao();
exigir_master();

// ---- ID ----
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
    header('Location: /adm/adm_clube.php', true, 303);
    exit;
}

$clube = getClube($id);
if ($clube === false) {
    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Clube ID $id não encontrado."];
    header('Location: /adm/adm_clube.php', true, 303);
    exit;
}

// ---- CSRF ----
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// =========================================================================
// Helpers locais de logo
// =========================================================================

function _sys_clb_edit_salvarLogo(array $files, int $idClube)
{
    if (!isset($files['tmp_name'], $files['error'], $files['size'], $files['name'])) {
        app_log('[sys_clube_edit::_salvarLogo] Estrutura de $_FILES inválida.', 'ERRO');
        return false;
    }
    if ($files['error'] !== UPLOAD_ERR_OK) {
        app_log('[sys_clube_edit::_salvarLogo] Erro no upload: código ' . $files['error'], 'ERRO');
        return false;
    }
    if ($files['size'] > 2 * 1024 * 1024) {
        app_log('[sys_clube_edit::_salvarLogo] Arquivo > 2MB.', 'ERRO');
        return false;
    }
    $ext = strtolower(pathinfo($files['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
        app_log('[sys_clube_edit::_salvarLogo] Extensão não permitida: ' . $ext, 'ERRO');
        return false;
    }
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $files['tmp_name']);
        finfo_close($finfo);
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
            app_log('[sys_clube_edit::_salvarLogo] MIME não permitido: ' . $mime, 'ERRO');
            return false;
        }
    }
    $baseDir = dirname(__DIR__) . '/cad/logo/';
    if (!is_dir($baseDir)) {
        if (!@mkdir($baseDir, 0755, true)) {
            app_log('[sys_clube_edit::_salvarLogo] Falha ao criar pasta de upload.', 'ERRO');
            return false;
        }
    }
    $nomeArquivo = 'clube_' . $idClube . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destino     = $baseDir . $nomeArquivo;
    if (!move_uploaded_file($files['tmp_name'], $destino)) {
        app_log('[sys_clube_edit::_salvarLogo] Falha ao mover arquivo.', 'ERRO');
        return false;
    }
    @chmod($destino, 0644);
    return '/cad/logo/' . $nomeArquivo;
}

function _sys_clb_edit_apagarLogo(?string $caminhoRelativo): void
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

// =========================================================================
// Dados iniciais (do banco)
// =========================================================================
$formData = [
    'cnpj'         => (string) ($clube['cnpj']         ?? ''),
    'nome'         => (string) ($clube['nome']         ?? ''),
    'curto'        => (string) ($clube['curto']        ?? ''),
    'email'        => (string) ($clube['email']        ?? ''),
    'dtFundacao'   => (string) ($clube['dtFundacao']   ?? ''),
    'regularidade' => (string) ($clube['regularidade'] ?? ''),
    'descricao'    => (string) ($clube['descricao']    ?? ''),
    'telefone'     => (string) ($clube['telefone']     ?? ''),
    'instagram'    => (string) ($clube['instagram']    ?? ''),
    'idMunicipio'  => (string) ($clube['idMunicipio']  ?? ''),
];
$municipios = listaMunicipios();
$logoAtual = (string) ($clube['logo'] ?? '');
$flash     = null;

// =========================================================================
// POST
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData = [
        'cnpj'         => trim($_POST['cnpj']         ?? ''),
        'nome'         => trim($_POST['nome']         ?? ''),
        'curto'        => trim($_POST['curto']        ?? ''),
        'email'        => trim($_POST['email']        ?? ''),
        'dtFundacao'   => trim($_POST['dtFundacao']   ?? ''),
        'regularidade' => trim($_POST['regularidade'] ?? ''),
    ] + clubeSiteDoPost($_POST);

    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $flash = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
    } else {
        $erros = [];

        // ---- Validações básicas ----
        if ($formData['nome'] === '') {
            $erros[] = 'Nome do clube é obrigatório.';
        } elseif (mb_strlen($formData['nome']) > 150) {
            $erros[] = 'Nome deve ter no máximo 150 caracteres.';
        }

        if ($formData['email'] === '' || !filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
            $erros[] = 'Email inválido.';
        } elseif (mb_strlen($formData['email']) > 100) {
            $erros[] = 'Email deve ter no máximo 100 caracteres.';
        }

        if ($formData['curto'] !== '' && mb_strlen($formData['curto']) > 10) {
            $erros[] = 'Sigla deve ter no máximo 10 caracteres.';
        }
        if ($formData['cnpj'] !== '' && mb_strlen($formData['cnpj']) > 18) {
            $erros[] = 'CNPJ deve ter no máximo 18 caracteres.';
        }

        // ---- Data de fundação ----
        if ($formData['dtFundacao'] !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $formData['dtFundacao']);
            if ($d === false || $d->format('Y-m-d') !== $formData['dtFundacao']) {
                $erros[] = 'Data de fundação inválida.';
            } elseif ($d > new DateTime('today')) {
                $erros[] = 'Data de fundação não pode ser no futuro.';
            }
        }

        // ---- Regularidade ----
        if ($formData['regularidade'] !== '' && !in_array($formData['regularidade'], ['Ativo', 'Inativo', 'Pendente'], true)) {
            $erros[] = 'Regularidade inválida.';
        }

        [$dadosSite, $errosSite] = clubeSiteValidar($formData);
        $erros = array_merge($erros, $errosSite);

        // ---- Unicidade dentro de cad_clube (excluindo self) ----
        if (empty($erros)) {
            if (!_clube_valorUnico('nome', $formData['nome'], $id)) {
                $erros[] = 'Já existe outro clube com este nome.';
            }
            if ($formData['curto'] !== '' && !_clube_valorUnico('curto', $formData['curto'], $id)) {
                $erros[] = 'Esta sigla já está em uso por outro clube.';
            }
            if ($formData['cnpj'] !== '' && !_clube_valorUnico('cnpj', $formData['cnpj'], $id)) {
                $erros[] = 'Este CNPJ já está cadastrado em outro clube.';
            }
        }

        // ---- Email único (clube + cross-check usuario) ----
        if (empty($erros)) {
            $emailEmUso = false;
            if (!_clube_valorUnico('email', $formData['email'], $id)) {
                $emailEmUso = true;
            }
            if (!$emailEmUso) {
                if (getUsuarioByEmail($formData['email']) !== false) {
                    $emailEmUso = true;
                }
            }
            if ($emailEmUso) {
                $erros[] = 'Este email já está cadastrado em outro cadastro.';
            }
        }

        // ---- Senha (opcional) ----
        $novaSenha    = $_POST['senha']  ?? '';
        $novaSenha2   = $_POST['senha2'] ?? '';
        $alterarSenha = false;

        if ($novaSenha !== '' || $novaSenha2 !== '') {
            if (strlen($novaSenha) < 6) {
                $erros[] = 'Nova senha deve ter no mínimo 6 caracteres.';
            } elseif ($novaSenha !== $novaSenha2) {
                $erros[] = 'Nova senha e confirmação não conferem.';
            } else {
                $alterarSenha = true;
            }
        }

        // ---- Persistência ----
        if (empty($erros)) {
            $novaLogoPath = null;
            $removerLogo  = !empty($_POST['remover_logo']);

            if (!empty($_FILES['logo']) && $_FILES['logo']['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($_FILES['logo']['error'] === UPLOAD_ERR_OK) {
                    $novaLogoPath = _sys_clb_edit_salvarLogo($_FILES['logo'], $id);
                    if ($novaLogoPath === false) {
                        $flash = ['tipo' => 'danger', 'texto' => 'Erro no upload da logo. Verifique formato (JPG/PNG) e tamanho (máx 2 MB).'];
                    }
                } else {
                    app_log('[sys_clube_edit] Erro de upload: código ' . $_FILES['logo']['error'], 'ERRO');
                    $flash = ['tipo' => 'danger', 'texto' => 'Erro no upload da logo (código ' . $_FILES['logo']['error'] . ').'];
                }
            }

            if ($flash === null) {
                $update = [
                    'cnpj'         => $formData['cnpj']         !== '' ? $formData['cnpj']         : null,
                    'nome'         => $formData['nome'],
                    'curto'        => $formData['curto']        !== '' ? $formData['curto']        : null,
                    'email'        => $formData['email'],
                    'dtFundacao'   => $formData['dtFundacao']   !== '' ? $formData['dtFundacao']   : null,
                    'regularidade' => $formData['regularidade'] !== '' ? $formData['regularidade'] : null,
                ] + $dadosSite;

                if ($novaLogoPath !== null) {
                    $update['logo'] = $novaLogoPath;
                } elseif ($removerLogo && $logoAtual !== '') {
                    $update['logo'] = null;
                }

                if (!atualizaClube($id, $update)) {
                    if ($novaLogoPath !== null) {
                        _sys_clb_edit_apagarLogo($novaLogoPath);
                    }
                    $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar as alterações. Tente novamente.'];
                } else {
                    if ($novaLogoPath !== null && $logoAtual !== '' && $logoAtual !== $novaLogoPath) {
                        _sys_clb_edit_apagarLogo($logoAtual);
                    } elseif ($removerLogo && $logoAtual !== '' && $novaLogoPath === null) {
                        _sys_clb_edit_apagarLogo($logoAtual);
                    }

                    $senhaOk = true;
                    if ($alterarSenha) {
                        if (!setSenhaClube($id, $novaSenha)) {
                            $senhaOk = false;
                        }
                    }

                    @gravaLog(usuario_id(), $id, 'EDIT_CLB', "Editou clube ID $id");

                    if ($senhaOk) {
                        $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Clube ID $id atualizado com sucesso."];
                    } else {
                        $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Dados salvos, mas não foi possível alterar a senha. Tente novamente.'];
                    }
                    header('Location: /adm/adm_clube.php', true, 303);
                    exit;
                }
            }
        } else {
            $flash = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
        }
    }
}

// =========================================================================
// Helper de unicidade (clube, excluindo o próprio ID)
// =========================================================================
function _clube_valorUnico(string $campo, string $valor, int $excluirId): bool
{
    if (!in_array($campo, ['nome', 'curto', 'cnpj', 'email'], true)) {
        return true;
    }
    try {
        $stmt = db()->prepare("SELECT ID FROM cad_clube WHERE $campo = :v AND ID <> :id LIMIT 1");
        $stmt->execute([':v' => $valor, ':id' => $excluirId]);
        return $stmt->fetch() === false;
    } catch (PDOException $e) {
        app_log("[sys_clube_edit::_valorUnico($campo)] " . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// Render
// =========================================================================
$pageTitle = 'Editar clube — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<style>
    .logo-preview,
    .logo-placeholder {
        width: 100px;
        height: 100px;
        border-radius: 8px;
        border: 1px solid #e2e5ea;
        box-sizing: border-box;
        flex-shrink: 0;
    }
    .logo-preview { object-fit: contain; background: #fff; }
    .logo-placeholder {
        background: #f1f5f9;
        color: #64748b;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: .78rem;
        text-align: center;
        padding: 8px;
    }
    .field-hint { font-size: .78rem; color: #64748b; margin: 4px 0 0; }
</style>

<section class="card" style="max-width:720px; margin:0 auto;">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; margin-bottom:8px;">
        <div>
            <h1 style="margin-bottom:4px;">Editar clube</h1>
            <p class="muted" style="margin:0;">
                ID: <strong><?= (int) $id ?></strong> —
                Nome atual: <strong><?= htmlspecialchars((string) $clube['nome'], ENT_QUOTES, 'UTF-8') ?></strong>
            </p>
        </div>
        <a href="/adm/adm_clube.php" class="btn btn-secondary btn-sm">← Voltar</a>
    </div>

    <?php if ($flash !== null): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
            <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

        <!-- ============== Identificação ============== -->
        <h2>Identificação</h2>

        <div class="form-field">
            <label for="nome">Nome do clube *</label>
            <input type="text" id="nome" name="nome" required maxlength="150"
                   value="<?= htmlspecialchars($formData['nome'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
            <div class="form-field">
                <label for="curto">Sigla (nome curto)</label>
                <input type="text" id="curto" name="curto" maxlength="10"
                       value="<?= htmlspecialchars($formData['curto'], ENT_QUOTES, 'UTF-8') ?>">
                <p class="field-hint">Ex.: CETA, ATIBAIA. Máx. 10 caracteres. Deve ser única.</p>
            </div>
            <div class="form-field">
                <label for="cnpj">CNPJ</label>
                <input type="text" id="cnpj" name="cnpj" maxlength="18" placeholder="00.000.000/0000-00"
                       value="<?= htmlspecialchars($formData['cnpj'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
        </div>

        <div class="form-field">
            <label for="email">Email *</label>
            <input type="email" id="email" name="email" required maxlength="100" autocomplete="off"
                   value="<?= htmlspecialchars($formData['email'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <!-- ============== Logo ============== -->
        <h2>Logo</h2>

        <div class="form-field">
            <div style="display:flex; gap:14px; align-items:center; flex-wrap:wrap; margin-top:6px;">
                <img id="logo-preview"
                     src="<?= $logoAtual !== '' ? htmlspecialchars($logoAtual, ENT_QUOTES, 'UTF-8') : '' ?>"
                     alt="Logo atual"
                     class="logo-preview"
                     <?= $logoAtual === '' ? 'style="display:none;"' : '' ?>>
                <div id="logo-placeholder"
                     class="logo-placeholder"
                     <?= $logoAtual !== '' ? 'style="display:none;"' : '' ?>>Sem logo</div>

                <div style="flex:1; min-width:220px;">
                    <input type="file" id="logo" name="logo" accept="image/jpeg,image/png"
                           onchange="previewLogo(this)">
                    <p class="field-hint">JPG ou PNG, máx 2 MB.</p>
                    <?php if ($logoAtual !== ''): ?>
                        <label style="display:flex; align-items:center; gap:6px; font-weight:normal; cursor:pointer; margin-top:8px;">
                            <input type="checkbox" name="remover_logo" value="1">
                            Remover logo atual
                        </label>
                        <p class="field-hint">Se você enviar um novo arquivo acima, esta opção é ignorada.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ============== Fundação e regularidade ============== -->
        <h2>Fundação e regularidade</h2>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
            <div class="form-field">
                <label for="dtFundacao">Data de fundação</label>
                <input type="date" id="dtFundacao" name="dtFundacao"
                       value="<?= htmlspecialchars($formData['dtFundacao'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-field">
                <label for="regularidade">Regularidade</label>
                <select id="regularidade" name="regularidade">
                    <option value="">— Não definido —</option>
                    <option value="Pendente" <?= $formData['regularidade'] === 'Pendente' ? 'selected' : '' ?>>Pendente</option>
                    <option value="Ativo"    <?= $formData['regularidade'] === 'Ativo'    ? 'selected' : '' ?>>Ativo</option>
                    <option value="Inativo"  <?= $formData['regularidade'] === 'Inativo'  ? 'selected' : '' ?>>Inativo</option>
                </select>
            </div>
        </div>

        <!-- ============== Página pública ============== -->
        <h2>Página pública</h2>
        <?php require __DIR__ . '/../cad/clube_campos_site.php'; ?>

        <!-- ============== Senha ============== -->
        <h2>Senha</h2>

        <p class="muted" style="font-size:.85rem; margin-bottom:10px;">
            Deixe em branco para manter a senha atual. Para alterar, preencha os dois campos
            com a mesma senha (mínimo 6 caracteres).
        </p>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
            <div class="form-field">
                <label for="senha">Nova senha</label>
                <input type="password" id="senha" name="senha" minlength="6" autocomplete="new-password">
            </div>
            <div class="form-field">
                <label for="senha2">Confirmar nova senha</label>
                <input type="password" id="senha2" name="senha2" minlength="6" autocomplete="new-password">
            </div>
        </div>

        <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:20px;">
            <button type="submit" class="btn">Salvar Alterações</button>
            <a href="/adm/adm_clube.php" class="btn btn-secondary">Cancelar</a>
        </div>
    </form>
</section>

<script>
function previewLogo(input) {
    var img = document.getElementById('logo-preview');
    var ph  = document.getElementById('logo-placeholder');
    if (input.files && input.files[0]) {
        var reader = new FileReader();
        reader.onload = function (e) {
            img.src = e.target.result;
            img.style.display = '';
            if (ph) ph.style.display = 'none';
        };
        reader.readAsDataURL(input.files[0]);
    }
}
</script>

<?php
require_once __DIR__ . '/../lay/rodape.php';
