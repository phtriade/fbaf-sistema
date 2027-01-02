<?php
// =========================================================================
// /adm/adm_usuario_edit.php — Edição de usuário (Master)
//
// Edita todos os campos de cad_usuario, exceto ID.
// Senha tem tratamento especial (password_hash via setSenhaUsuario).
// Foto: upload/remoção com preview.
// Clube: seleção por combo + preview (thumbnail do logo) para confirmar
//        visualmente qual clube foi escolhido.
// Acesso: exigir_master()
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../cad/fn_usuario.php';
require_once __DIR__ . '/../cad/fn_clube.php';
require_once __DIR__ . '/../sys/fn_cargo.php';

inicia_sessao();
exigir_master();

// ---- ID ----
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
    header('Location: /adm/adm_usuario.php', true, 303);
    exit;
}

$user = getUsuario($id);
if ($user === false) {
    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Usuário ID $id não encontrado."];
    header('Location: /adm/adm_usuario.php', true, 303);
    exit;
}

// ---- CSRF ----
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// ---- Lista completa de clubes (para o combo do campo idClube) ----
$todosClubes   = listaClube();               // array|false
$clubesPorIdJS = [];                         // mapa ID => {nome, curto, logo} para JS
$opcoesClube   = [];                         // array para popular o <select>

if ($todosClubes !== false) {
    foreach ($todosClubes as $c) {
        $cid = (int) $c['ID'];
        $clubesPorIdJS[$cid] = [
            'nome'  => (string) ($c['nome']  ?? ''),
            'curto' => (string) ($c['curto'] ?? ''),
            'logo'  => (string) ($c['logo']  ?? ''),
        ];
        $opcoesClube[] = [
            'id'    => $cid,
            'rotulo'=> !empty($c['curto'])
                ? $c['curto'] . ' — ' . $c['nome']
                : (string) $c['nome'],
        ];
    }
}

// =========================================================================
// Helpers locais de foto
// =========================================================================

function _sys_edit_salvarFoto(array $files, int $idUsuario)
{
    if (!isset($files['tmp_name'], $files['error'], $files['size'], $files['name'])) {
        app_log('[sys_usuario_edit::_salvarFoto] Estrutura de $_FILES inválida.', 'ERRO');
        return false;
    }
    if ($files['error'] !== UPLOAD_ERR_OK) {
        app_log('[sys_usuario_edit::_salvarFoto] Erro no upload: código ' . $files['error'], 'ERRO');
        return false;
    }
    if ($files['size'] > 2 * 1024 * 1024) {
        app_log('[sys_usuario_edit::_salvarFoto] Arquivo > 2MB.', 'ERRO');
        return false;
    }
    $ext = strtolower(pathinfo($files['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
        app_log('[sys_usuario_edit::_salvarFoto] Extensão não permitida: ' . $ext, 'ERRO');
        return false;
    }
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $files['tmp_name']);
        finfo_close($finfo);
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
            app_log('[sys_usuario_edit::_salvarFoto] MIME não permitido: ' . $mime, 'ERRO');
            return false;
        }
    }
    $baseDir = dirname(__DIR__) . '/cad/foto/';
    if (!is_dir($baseDir)) {
        if (!@mkdir($baseDir, 0755, true)) {
            app_log('[sys_usuario_edit::_salvarFoto] Falha ao criar pasta de upload.', 'ERRO');
            return false;
        }
    }
    $nomeArquivo = 'user_' . $idUsuario . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destino     = $baseDir . $nomeArquivo;
    if (!move_uploaded_file($files['tmp_name'], $destino)) {
        app_log('[sys_usuario_edit::_salvarFoto] Falha ao mover arquivo.', 'ERRO');
        return false;
    }
    @chmod($destino, 0644);
    return '/cad/foto/' . $nomeArquivo;
}

function _sys_edit_apagarFoto(?string $caminhoRelativo): void
{
    if ($caminhoRelativo === null || $caminhoRelativo === '') {
        return;
    }
    if (strpos($caminhoRelativo, '/cad/foto/') !== 0) {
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
    'acessFiliado'   => (string) ($user['acessFiliado']   ?? 'Visitante'),
    'acessClube'     => (string) ($user['acessClube']     ?? 'Integrante'),
    'acessDiretoria' => (string) ($user['acessDiretoria'] ?? 'Não'),
    'acessSistema'   => (string) ($user['acessSistema']   ?? 'Não'),
    'cpf'            => (string) ($user['cpf']            ?? ''),
    'nome'           => (string) ($user['nome']           ?? ''),
    'curto'          => (string) ($user['curto']          ?? ''),
    'email'          => (string) ($user['email']          ?? ''),
    'dtFiliado'      => (string) ($user['dtFiliado']      ?? ''),
    'dtNasc'         => (string) ($user['dtNasc']         ?? ''),
    'sexo'           => (string) ($user['sexo']           ?? ''),
    'divBare'        => (string) ($user['divBare']        ?? 'Não'),
    'divComp'        => (string) ($user['divComp']        ?? 'Não'),
    'divRec'         => (string) ($user['divRec']         ?? 'Não'),
    'classificacao'  => (string) ($user['classificacao']  ?? ''),
    'projeto'        => (string) ($user['projeto']        ?? ''),
    'regularidade'   => (string) ($user['regularidade']   ?? ''),
    'idClube'        => (string) ($user['idClube']        ?? ''),
    'matBRA'         => (string) ($user['matBRA']         ?? ''),
    'matAFB'         => (string) ($user['matAFB']         ?? ''),
    'cargo'          => (string) ($user['cargo']          ?? ''),
];
$nomeComite = '';
$fotoAtual = (string) ($user['foto'] ?? '');
$flash     = null;

// =========================================================================
// POST
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData = [
        'acessFiliado'   => trim($_POST['acessFiliado']   ?? ''),
        'acessClube'     => trim($_POST['acessClube']     ?? ''),
        'acessDiretoria' => trim($_POST['acessDiretoria'] ?? ''),
        'acessSistema'   => trim($_POST['acessSistema']   ?? ''),
        'cpf'            => trim($_POST['cpf']            ?? ''),
        'nome'           => trim($_POST['nome']           ?? ''),
        'curto'          => trim($_POST['curto']          ?? ''),
        'email'          => trim($_POST['email']          ?? ''),
        'dtFiliado'      => trim($_POST['dtFiliado']      ?? ''),
        'dtNasc'         => trim($_POST['dtNasc']         ?? ''),
        'sexo'           => trim($_POST['sexo']           ?? ''),
        'divBare'        => trim($_POST['divBare']        ?? 'Não'),
        'divComp'        => trim($_POST['divComp']        ?? 'Não'),
        'divRec'         => trim($_POST['divRec']         ?? 'Não'),
        'classificacao'  => trim($_POST['classificacao']  ?? ''),
        'projeto'        => trim($_POST['projeto']        ?? ''),
        'regularidade'   => trim($_POST['regularidade']   ?? ''),
        'idClube'        => trim($_POST['idClube']        ?? ''),
        'matBRA'         => trim($_POST['matBRA']         ?? ''),
        'matAFB'         => trim($_POST['matAFB']         ?? ''),
        'cargo'          => trim($_POST['cargo']          ?? ''),
    ];
    $nomeComite = trim($_POST['cargo_comite'] ?? '');

    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $flash = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
    } else {
        $erros = [];

        // ---- Validações básicas ----
        if ($formData['nome'] === '') {
            $erros[] = 'Nome é obrigatório.';
        } elseif (mb_strlen($formData['nome']) > 150) {
            $erros[] = 'Nome deve ter no máximo 150 caracteres.';
        }

        if ($formData['email'] === '' || !filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
            $erros[] = 'Email inválido.';
        } elseif (mb_strlen($formData['email']) > 100) {
            $erros[] = 'Email deve ter no máximo 100 caracteres.';
        }

        if ($formData['curto'] !== '' && mb_strlen($formData['curto']) > 20) {
            $erros[] = 'Nome curto deve ter no máximo 20 caracteres.';
        }
        if ($formData['cpf'] !== '' && mb_strlen($formData['cpf']) > 15) {
            $erros[] = 'CPF deve ter no máximo 15 caracteres.';
        }

        // ---- Datas ----
        foreach (['dtNasc' => 'Data de nascimento', 'dtFiliado' => 'Data de filiação'] as $field => $label) {
            if ($formData[$field] !== '') {
                $d = DateTime::createFromFormat('Y-m-d', $formData[$field]);
                if ($d === false || $d->format('Y-m-d') !== $formData[$field]) {
                    $erros[] = "$label inválida.";
                }
            }
        }
        if ($formData['dtNasc'] !== '') {
            try {
                if (new DateTime($formData['dtNasc']) > new DateTime('today')) {
                    $erros[] = 'Data de nascimento não pode ser no futuro.';
                }
            } catch (Exception $e) { /* já foi validada acima */ }
        }

        // ---- Sexo ----
        if (!in_array($formData['sexo'], ['', 'M', 'F'], true)) {
            $erros[] = 'Sexo inválido.';
        }

        // ---- Acessos ----
        if (!in_array($formData['acessFiliado'], ['Visitante', 'Filiado', 'Competidor'], true)) {
            $erros[] = 'acessFiliado inválido.';
        }
        if (!in_array($formData['acessClube'], ['Integrante', 'Gestor'], true)) {
            $erros[] = 'acessClube inválido.';
        }
        if (!in_array($formData['acessDiretoria'], ['Não', 'Presidencia', 'Conselho', 'Admin', 'Tecnica', 'Financa', 'Saude'], true)) {
            $erros[] = 'acessDiretoria inválido.';
        }
        if (!in_array($formData['acessSistema'], ['Não', 'Master'], true)) {
            $erros[] = 'acessSistema inválido.';
        }

        // ---- Cargo da diretoria ----
        [$cargo, $erroCargo] = cargoDoPost($_POST);
        if ($erroCargo !== null) {
            $erros[] = $erroCargo;
        }

        // ---- Regularidade ----
        if ($formData['regularidade'] !== '' && !in_array($formData['regularidade'], ['Ativo', 'Inativo', 'Pendente'], true)) {
            $erros[] = 'Regularidade inválida.';
        }

        // ---- Classificação / Projeto ----
        if ($formData['classificacao'] !== '' && !in_array($formData['classificacao'], ['ST', 'W1', 'W2', 'VI'], true)) {
            $erros[] = 'Classificação inválida.';
        }
        if ($formData['projeto'] !== '' && !in_array($formData['projeto'], ['S', 'N'], true)) {
            $erros[] = 'Projeto inválido.';
        }

        // ---- Divisões ----
        $divOpcoes = ['Não', 'SUB15', 'SUB18', 'SUB21', 'ADULTO', '50+', '65+'];
        foreach (['divBare', 'divComp', 'divRec'] as $campo) {
            if (!in_array($formData[$campo], $divOpcoes, true)) {
                $erros[] = "Divisão '$campo' inválida.";
            }
        }

        // ---- idClube (vem do combo; "" = sem clube) ----
        $idClube = null;
        if ($formData['idClube'] !== '') {
            if (!ctype_digit($formData['idClube'])) {
                $erros[] = 'Clube selecionado é inválido.';
            } else {
                $idClube = (int) $formData['idClube'];
                if (getClube($idClube) === false) {
                    $erros[] = "Clube ID $idClube não existe.";
                }
            }
        }

        // ---- matBRA / matAFB (int(11) → até 10 dígitos) ----
        foreach (['matBRA' => 'Matrícula Brasil Arco', 'matAFB' => 'Matrícula Field Brasil'] as $field => $label) {
            if ($formData[$field] !== '') {
                if (!ctype_digit($formData[$field])) {
                    $erros[] = "$label deve ser numérica.";
                } elseif (strlen($formData[$field]) > 10) {
                    $erros[] = "$label deve ter no máximo 10 dígitos.";
                }
            }
        }

        // ---- Email único em cad_usuario (excluindo self) e cad_clube ----
        if (empty($erros)) {
            $emailEmUso = false;

            try {
                $stmt = db()->prepare('SELECT ID FROM cad_usuario WHERE email = :e AND ID <> :id LIMIT 1');
                $stmt->execute([':e' => $formData['email'], ':id' => $id]);
                if ($stmt->fetch() !== false) {
                    $emailEmUso = true;
                }
            } catch (PDOException $e) {
                app_log('[sys_usuario_edit::email_check] ' . $e->getMessage(), 'ERRO');
                $erros[] = 'Erro ao verificar email.';
            }
            if (!$emailEmUso) {
                $outroClube = getClubeByEmail($formData['email']);
                if ($outroClube !== false) {
                    $emailEmUso = true;
                }
            }
            if ($emailEmUso) {
                $erros[] = 'Este email já está cadastrado em outro cadastro.';
            }
        }

        // ---- CPF único em cad_usuario (excluindo self) ----
        if (empty($erros) && $formData['cpf'] !== '') {
            try {
                $stmt = db()->prepare('SELECT ID FROM cad_usuario WHERE cpf = :c AND ID <> :id LIMIT 1');
                $stmt->execute([':c' => $formData['cpf'], ':id' => $id]);
                if ($stmt->fetch() !== false) {
                    $erros[] = 'Este CPF já está cadastrado em outro usuário.';
                }
            } catch (PDOException $e) {
                app_log('[sys_usuario_edit::cpf_check] ' . $e->getMessage(), 'ERRO');
                $erros[] = 'Erro ao verificar CPF.';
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
            // Upload de foto (se houver) — antes de salvar tudo (atômico)
            $novaFotoPath = null;
            $removerFoto  = !empty($_POST['remover_foto']);

            if (!empty($_FILES['foto']) && $_FILES['foto']['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($_FILES['foto']['error'] === UPLOAD_ERR_OK) {
                    $novaFotoPath = _sys_edit_salvarFoto($_FILES['foto'], $id);
                    if ($novaFotoPath === false) {
                        $flash = ['tipo' => 'danger', 'texto' => 'Erro no upload da foto. Verifique formato (JPG/PNG) e tamanho (máx 2 MB).'];
                    }
                } else {
                    app_log('[sys_usuario_edit] Erro de upload: código ' . $_FILES['foto']['error'], 'ERRO');
                    $flash = ['tipo' => 'danger', 'texto' => 'Erro no upload da foto (código ' . $_FILES['foto']['error'] . ').'];
                }
            }

            if ($flash === null) {
                $update = [
                    'acessFiliado'   => $formData['acessFiliado'],
                    'acessClube'     => $formData['acessClube'],
                    'acessDiretoria' => $formData['acessDiretoria'],
                    'acessSistema'   => $formData['acessSistema'],
                    'cpf'            => $formData['cpf']           !== '' ? $formData['cpf']           : null,
                    'nome'           => $formData['nome'],
                    'curto'          => $formData['curto']         !== '' ? $formData['curto']         : null,
                    'email'          => $formData['email'],
                    'dtFiliado'      => $formData['dtFiliado']     !== '' ? $formData['dtFiliado']     : null,
                    'dtNasc'         => $formData['dtNasc']        !== '' ? $formData['dtNasc']        : null,
                    'sexo'           => $formData['sexo']          !== '' ? $formData['sexo']          : null,
                    'divBare'        => $formData['divBare'],
                    'divComp'        => $formData['divComp'],
                    'divRec'         => $formData['divRec'],
                    'classificacao'  => $formData['classificacao'] !== '' ? $formData['classificacao'] : null,
                    'projeto'        => $formData['projeto']       !== '' ? $formData['projeto']       : null,
                    'regularidade'   => $formData['regularidade']  !== '' ? $formData['regularidade']  : null,
                    'idClube'        => $idClube,
                    'matBRA'         => $formData['matBRA']        !== '' ? (int) $formData['matBRA']  : null,
                    'matAFB'         => $formData['matAFB']        !== '' ? (int) $formData['matAFB']  : null,
                    'cargo'          => $cargo,
                ];

                // Foto: nova substitui; senão, se remover_foto marcado, remove; senão, mantém
                if ($novaFotoPath !== null) {
                    $update['foto'] = $novaFotoPath;
                } elseif ($removerFoto && $fotoAtual !== '') {
                    $update['foto'] = null;
                }

                if (!atualizaUsuario($id, $update)) {
                    // Rollback do arquivo
                    if ($novaFotoPath !== null) {
                        _sys_edit_apagarFoto($novaFotoPath);
                    }
                    $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar as alterações. Tente novamente.'];
                } else {
                    // Limpeza do arquivo antigo do disco (após sucesso)
                    if ($novaFotoPath !== null && $fotoAtual !== '' && $fotoAtual !== $novaFotoPath) {
                        _sys_edit_apagarFoto($fotoAtual);
                    } elseif ($removerFoto && $fotoAtual !== '' && $novaFotoPath === null) {
                        _sys_edit_apagarFoto($fotoAtual);
                    }

                    // Cargo único: o ocupante anterior perde o cargo
                    $anteriores = [];
                    try {
                        $anteriores = cargoLiberarOutros($cargo, $id);
                    } catch (PDOException $e) {
                        app_log('[sys_usuario_edit::cargo] ' . $e->getMessage(), 'ERRO');
                    }

                    // Senha (se solicitada) — em separado, pois usa password_hash
                    $senhaOk = true;
                    if ($alterarSenha) {
                        if (!setSenhaUsuario($id, $novaSenha)) {
                            $senhaOk = false;
                        }
                    }

                    @gravaLog(usuario_id(), null, 'EDIT_USR', "Editou usuário ID $id");

                    if ($senhaOk) {
                        $aviso = empty($anteriores) ? '' : " O cargo $cargo foi retirado de " . implode(', ', $anteriores) . '.';
                        $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Usuário ID $id atualizado com sucesso." . $aviso];
                    } else {
                        $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Dados salvos, mas não foi possível alterar a senha. Tente novamente.'];
                    }
                    header('Location: /adm/adm_usuario.php', true, 303);
                    exit;
                }
            }
        } else {
            $flash = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
        }
    }
}

// =========================================================================
// Render
// =========================================================================
$pageTitle = 'Editar usuário — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<style>
    .foto-preview,
    .foto-placeholder {
        width: 100px;
        height: 100px;
        border-radius: 8px;
        border: 1px solid #e2e5ea;
        box-sizing: border-box;
        flex-shrink: 0;
    }
    .foto-preview { object-fit: cover; }
    .foto-placeholder {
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

    .clube-preview-logo,
    .clube-preview-ph {
        width: 64px;
        height: 64px;
        border-radius: 6px;
        border: 1px solid #e2e5ea;
        box-sizing: border-box;
        flex-shrink: 0;
        background: #fff;
    }
    .clube-preview-logo { object-fit: contain; }
    .clube-preview-ph {
        display: none;
        align-items: center;
        justify-content: center;
        border-style: dashed;
        color: #94a3b8;
        font-size: .62rem;
        text-align: center;
        line-height: 1.1;
    }
</style>

<section class="card" style="max-width:720px; margin:0 auto;">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; margin-bottom:8px;">
        <div>
            <h1 style="margin-bottom:4px;">Editar usuário</h1>
            <p class="muted" style="margin:0;">
                ID: <strong><?= (int) $id ?></strong> —
                Nome atual: <strong><?= htmlspecialchars((string) $user['nome'], ENT_QUOTES, 'UTF-8') ?></strong>
            </p>
        </div>
        <a href="/adm/adm_usuario.php" class="btn btn-secondary btn-sm">← Voltar</a>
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
            <label for="nome">Nome *</label>
            <input type="text" id="nome" name="nome" required maxlength="150"
                   value="<?= htmlspecialchars($formData['nome'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
            <div class="form-field">
                <label for="curto">Nome curto</label>
                <input type="text" id="curto" name="curto" maxlength="20"
                       value="<?= htmlspecialchars($formData['curto'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-field">
                <label for="cpf">CPF</label>
                <input type="text" id="cpf" name="cpf" maxlength="15" placeholder="000.000.000-00"
                       value="<?= htmlspecialchars($formData['cpf'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
        </div>

        <div class="form-field">
            <label for="email">Email *</label>
            <input type="email" id="email" name="email" required maxlength="100" autocomplete="off"
                   value="<?= htmlspecialchars($formData['email'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <!-- ============== Dados pessoais ============== -->
        <h2>Dados pessoais</h2>

        <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:12px;">
            <div class="form-field">
                <label for="dtNasc">Nascimento</label>
                <input type="date" id="dtNasc" name="dtNasc"
                       value="<?= htmlspecialchars($formData['dtNasc'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-field">
                <label for="sexo">Sexo</label>
                <select id="sexo" name="sexo">
                    <option value="">—</option>
                    <option value="M" <?= $formData['sexo'] === 'M' ? 'selected' : '' ?>>Masculino</option>
                    <option value="F" <?= $formData['sexo'] === 'F' ? 'selected' : '' ?>>Feminino</option>
                </select>
            </div>
            <div class="form-field">
                <label for="dtFiliado">Data de filiação</label>
                <input type="date" id="dtFiliado" name="dtFiliado"
                       value="<?= htmlspecialchars($formData['dtFiliado'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
        </div>

        <!-- ============== Foto ============== -->
        <h2>Foto</h2>

        <div class="form-field">
            <div style="display:flex; gap:14px; align-items:center; flex-wrap:wrap; margin-top:6px;">
                <img id="foto-preview"
                     src="<?= $fotoAtual !== '' ? htmlspecialchars($fotoAtual, ENT_QUOTES, 'UTF-8') : '' ?>"
                     alt="Foto atual"
                     class="foto-preview"
                     <?= $fotoAtual === '' ? 'style="display:none;"' : '' ?>>
                <div id="foto-placeholder"
                     class="foto-placeholder"
                     <?= $fotoAtual !== '' ? 'style="display:none;"' : '' ?>>Sem foto</div>

                <div style="flex:1; min-width:220px;">
                    <input type="file" id="foto" name="foto" accept="image/jpeg,image/png"
                           onchange="previewFoto(this)">
                    <p class="field-hint">JPG ou PNG, máx 2 MB.</p>
                    <?php if ($fotoAtual !== ''): ?>
                        <label style="display:flex; align-items:center; gap:6px; font-weight:normal; cursor:pointer; margin-top:8px;">
                            <input type="checkbox" name="remover_foto" value="1">
                            Remover foto atual
                        </label>
                        <p class="field-hint">Se você enviar um novo arquivo acima, esta opção é ignorada.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ============== Clube (combo + preview) ============== -->
        <h2>Clube</h2>

        <?php if (empty($opcoesClube)): ?>
            <div class="alert alert-warning" role="alert">
                Nenhum clube cadastrado ainda. Cadastre um clube em
                <a href="/adm/adm_clube.php">Clubes</a> para poder vinculá-lo a este usuário.
            </div>
            <input type="hidden" name="idClube" value="">
        <?php else: ?>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; align-items:start;">
                <div class="form-field">
                    <label for="idClube">Clube vinculado</label>
                    <select id="idClube" name="idClube" onchange="atualizarClubePreview()">
                        <option value="">— Sem clube —</option>
                        <?php foreach ($opcoesClube as $op): ?>
                            <option value="<?= (int) $op['id'] ?>"
                                    <?= ((string) $op['id'] === (string) $formData['idClube']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($op['rotulo'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="field-hint">Selecione o clube ao qual o usuário pertence (opcional).</p>
                </div>

                <div id="clube-preview" style="display:none;">
                    <label style="display:block; font-size:.85rem; font-weight:600; color:var(--c-text); margin-bottom:5px;">
                        Clube selecionado
                    </label>
                    <div style="display:flex; gap:10px; align-items:center; padding:10px; border:1px solid #e2e5ea; border-radius:8px; background:#f8fafc;">
                        <img id="clube-preview-logo" src="" alt="Logo do clube" class="clube-preview-logo" style="display:none;">
                        <div id="clube-preview-ph" class="clube-preview-ph">sem<br>logo</div>
                        <div id="clube-preview-nome" style="font-weight:600; font-size:.92rem; line-height:1.3;"></div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- ============== Divisões ============== -->
        <h2>Divisões</h2>

        <div style="display:grid; grid-template-columns:repeat(3, 1fr); gap:12px;">
            <?php
            $divOpcoes = ['Não', 'SUB15', 'SUB18', 'SUB21', 'ADULTO', '50+', '65+'];
            foreach (['divBare' => 'Barebow', 'divComp' => 'Composto', 'divRec' => 'Recurvo'] as $campo => $rotulo):
            ?>
                <div class="form-field">
                    <label for="<?= $campo ?>"><?= $rotulo ?></label>
                    <select id="<?= $campo ?>" name="<?= $campo ?>">
                        <?php foreach ($divOpcoes as $op): ?>
                            <option value="<?= htmlspecialchars($op, ENT_QUOTES, 'UTF-8') ?>"
                                    <?= $formData[$campo] === $op ? 'selected' : '' ?>>
                                <?= htmlspecialchars($op, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- ============== Classificação / Projeto / Regularidade ============== -->
        <h2>Classificação técnica</h2>

        <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:12px;">
            <div class="form-field">
                <label for="classificacao">Classificação</label>
                <select id="classificacao" name="classificacao">
                    <option value="">—</option>
                    <option value="ST" <?= $formData['classificacao'] === 'ST' ? 'selected' : '' ?>>ST (Standing)</option>
                    <option value="W1" <?= $formData['classificacao'] === 'W1' ? 'selected' : '' ?>>W1 (Wheelchair 1)</option>
                    <option value="W2" <?= $formData['classificacao'] === 'W2' ? 'selected' : '' ?>>W2 (Wheelchair 2)</option>
                    <option value="VI" <?= $formData['classificacao'] === 'VI' ? 'selected' : '' ?>>VI (Visual Impairment)</option>
                </select>
            </div>
            <div class="form-field">
                <label for="projeto">Filiado Social</label>
                <select id="projeto" name="projeto">
                    <option value="">—</option>
                    <option value="S" <?= $formData['projeto'] === 'S' ? 'selected' : '' ?>>Sim</option>
                    <option value="N" <?= $formData['projeto'] === 'N' ? 'selected' : '' ?>>Não</option>
                </select>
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

        <!-- ============== Matrículas ============== -->
        <h2>Matrículas</h2>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
            <div class="form-field">
                <label for="matBRA">Matrícula Brasil Arco</label>
                <input type="text" id="matBRA" name="matBRA" inputmode="numeric" maxlength="10"
                       value="<?= htmlspecialchars($formData['matBRA'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-field">
                <label for="matAFB">Matrícula Field Brasil</label>
                <input type="text" id="matAFB" name="matAFB" inputmode="numeric" maxlength="10"
                       value="<?= htmlspecialchars($formData['matAFB'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
        </div>

        <!-- ============== Acessos ============== -->
        <h2>Acessos</h2>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
            <div class="form-field">
                <label for="acessFiliado">Acesso de filiado</label>
                <select id="acessFiliado" name="acessFiliado">
                    <option value="Visitante"  <?= $formData['acessFiliado'] === 'Visitante'  ? 'selected' : '' ?>>Visitante</option>
                    <option value="Filiado"    <?= $formData['acessFiliado'] === 'Filiado'    ? 'selected' : '' ?>>Filiado</option>
                    <option value="Competidor" <?= $formData['acessFiliado'] === 'Competidor' ? 'selected' : '' ?>>Competidor</option>
                </select>
                <p class="field-hint">Define valor da anuidade. Filiado/Competidor abre botões Federação e Votação.</p>
            </div>

            <div class="form-field">
                <label for="acessClube">Acesso de clube</label>
                <select id="acessClube" name="acessClube">
                    <option value="Integrante" <?= $formData['acessClube'] === 'Integrante' ? 'selected' : '' ?>>Integrante</option>
                    <option value="Gestor"     <?= $formData['acessClube'] === 'Gestor'     ? 'selected' : '' ?>>Gestor</option>
                </select>
                <p class="field-hint">Gestor mostra alertas do clube vinculado também na área do usuário.</p>
            </div>

            <div class="form-field">
                <label for="acessDiretoria">Acesso de diretoria</label>
                <select id="acessDiretoria" name="acessDiretoria">
                    <option value="Não"         <?= $formData['acessDiretoria'] === 'Não'         ? 'selected' : '' ?>>Não</option>
                    <option value="Presidencia" <?= $formData['acessDiretoria'] === 'Presidencia' ? 'selected' : '' ?>>Presidência</option>
                    <option value="Conselho"    <?= $formData['acessDiretoria'] === 'Conselho'    ? 'selected' : '' ?>>Conselho</option>
                    <option value="Admin"       <?= $formData['acessDiretoria'] === 'Admin'       ? 'selected' : '' ?>>Admin</option>
                    <option value="Tecnica"     <?= $formData['acessDiretoria'] === 'Tecnica'     ? 'selected' : '' ?>>Técnica</option>
                    <option value="Financa"     <?= $formData['acessDiretoria'] === 'Financa'     ? 'selected' : '' ?>>Finanças</option>
                    <option value="Saude"       <?= $formData['acessDiretoria'] === 'Saude'       ? 'selected' : '' ?>>Saúde</option>
                </select>
            </div>

            <div class="form-field">
                <label for="acessSistema">Acesso ao sistema</label>
                <select id="acessSistema" name="acessSistema">
                    <option value="Não"    <?= $formData['acessSistema'] === 'Não'    ? 'selected' : '' ?>>Não</option>
                    <option value="Master" <?= $formData['acessSistema'] === 'Master' ? 'selected' : '' ?>>Master</option>
                </select>
                <p class="field-hint">
                    Master acessa o painel administrativo do sistema.
                    <?php if ($id === usuario_id()): ?>
                        <br><strong style="color:#b45309;">⚠ Você está editando seu próprio usuário. Se remover Master de si, perderá acesso a este painel.</strong>
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
            <?= cargoCamposHtml($formData['cargo'], $nomeComite) ?>
        </div>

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
            <a href="/adm/adm_usuario.php" class="btn btn-secondary">Cancelar</a>
        </div>
    </form>
</section>

<script>
// Dados dos clubes disponíveis (ID => {nome, curto, logo}) para o preview
var CLUBES = <?= json_encode(
    $clubesPorIdJS,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_FORCE_OBJECT
) ?>;

function previewFoto(input) {
    var img = document.getElementById('foto-preview');
    var ph  = document.getElementById('foto-placeholder');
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

function atualizarClubePreview() {
    var sel   = document.getElementById('idClube');
    if (!sel) return;
    var wrap  = document.getElementById('clube-preview');
    var img   = document.getElementById('clube-preview-logo');
    var ph    = document.getElementById('clube-preview-ph');
    var nome  = document.getElementById('clube-preview-nome');

    if (!wrap) return;

    var id = sel.value;
    if (!id || !CLUBES[id]) {
        wrap.style.display = 'none';
        return;
    }

    var clube = CLUBES[id];

    // Nome exibido: "CURTO — Nome" quando curto existir; senão "Nome"
    nome.textContent = clube.curto ? (clube.curto + ' — ' + clube.nome) : clube.nome;

    // Logo: se houver, mostra img; senão, placeholder
    if (clube.logo) {
        img.src = clube.logo;
        img.alt = 'Logo de ' + clube.nome;
        img.style.display = '';
        ph.style.display = 'none';
    } else {
        img.style.display = 'none';
        ph.style.display = 'flex';
    }

    wrap.style.display = '';
}

// Executa uma vez ao carregar a página (para refletir o clube já vinculado)
document.addEventListener('DOMContentLoaded', function () {
    atualizarClubePreview();
});
</script>

<?php
require_once __DIR__ . '/../lay/rodape.php';
