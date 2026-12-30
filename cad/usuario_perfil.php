<?php
// =========================================================================
// /cad/usuario_perfil.php — Edição do perfil do filiado
//
// Editáveis: cpf, nome, curto, email, foto, dtNasc, sexo e divisões
// (divBare, divComp, divRec — opções dependem da idade).
// Email é validado como único em cad_usuario E cad_clube.
// Foto: upload + thumbnail com preview via JS.
// dtFiliado: data do cadastro (definida em cadastro.php) — NÃO editável.
// Clube: exibe o clube atual (logo + nome) e permite solicitar mudança
// via diálogo — o pedido é salvo em cad_clube_transfer.
//   - Se pedir "sem clube" (NULL), aprovação é imediata.
//   - Se pedir outro clube, aguarda aprovação do clube destino.
//   - Só permite 1 pedido pendente por vez.
// Nada é salvo automaticamente — só no clique de "Salvar Alterações".
// Sucesso → redireciona para /cad/usuario_index.php
//
// CSS específico: /lay/layout_cad.css (via $layCssExtra = ['layout_cad'])
// JS específico:  /lay/layout_cad_usuario_perfil.js (via $js)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/fn_usuario.php';
require_once __DIR__ . '/fn_clube.php';

inicia_sessao();
exigir_usuario();

$id   = usuario_id();
$user = $id !== null ? getUsuario($id) : false;

// Sessão quebrada (usuário foi removido do banco, mas session ainda ativa)
if ($user === false) {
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
// Helpers de foto (locais)
// -------------------------------------------------------------------------

function _perfil_salvarFoto(array $files, int $idUsuario)
{
    if (!isset($files['tmp_name'], $files['error'], $files['size'], $files['name'])) {
        app_log('[perfil::_salvarFoto] Estrutura de $_FILES inválida.', 'ERRO');
        return false;
    }
    if ($files['error'] !== UPLOAD_ERR_OK) {
        app_log('[perfil::_salvarFoto] Erro no upload: código ' . $files['error'], 'ERRO');
        return false;
    }
    if ($files['size'] > 2 * 1024 * 1024) {
        app_log('[perfil::_salvarFoto] Arquivo > 2MB.', 'ERRO');
        return false;
    }
    $ext = strtolower(pathinfo($files['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
        app_log('[perfil::_salvarFoto] Extensão não permitida: ' . $ext, 'ERRO');
        return false;
    }
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $files['tmp_name']);
        finfo_close($finfo);
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
            app_log('[perfil::_salvarFoto] MIME não permitido: ' . $mime, 'ERRO');
            return false;
        }
    }
    $baseDir = __DIR__ . '/foto/';
    if (!is_dir($baseDir)) {
        if (!@mkdir($baseDir, 0755, true)) {
            app_log('[perfil::_salvarFoto] Falha ao criar pasta de upload.', 'ERRO');
            return false;
        }
    }
    $nomeArquivo = 'user_' . $idUsuario . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destino     = $baseDir . $nomeArquivo;
    if (!move_uploaded_file($files['tmp_name'], $destino)) {
        app_log('[perfil::_salvarFoto] Falha ao mover arquivo.', 'ERRO');
        return false;
    }
    @chmod($destino, 0644);
    return '/cad/foto/' . $nomeArquivo;
}

function _perfil_apagarFoto(?string $caminhoRelativo): void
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

function _perfil_idade(?string $dtNasc): ?int
{
    if (empty($dtNasc)) {
        return null;
    }
    try {
        $birth = new DateTime($dtNasc);
        $today = new DateTime('today');
        if ($birth > $today) {
            return null;
        }
        return $birth->diff($today)->y;
    } catch (Exception $e) {
        return null;
    }
}

function _perfil_opcoesDivisao(?int $idade): array
{
    $base = ['Não'];
    if ($idade === null) {
        return $base;
    }
    if ($idade <= 14) {
        return array_merge($base, ['SUB15', 'SUB18', 'SUB21', 'ADULTO']);
    }
    if ($idade <= 17) {
        return array_merge($base, ['SUB18', 'SUB21', 'ADULTO']);
    }
    if ($idade <= 20) {
        return array_merge($base, ['SUB21', 'ADULTO']);
    }
    if ($idade <= 49) {
        return array_merge($base, ['ADULTO']);
    }
    if ($idade <= 64) {
        return array_merge($base, ['50+', 'ADULTO']);
    }
    return array_merge($base, ['65+', '50+', 'ADULTO']);
}

// -------------------------------------------------------------------------
// Dados iniciais do formulário (a partir do banco)
// -------------------------------------------------------------------------
$formData = [
    'cpf'     => (string) ($user['cpf']     ?? ''),
    'nome'    => (string) ($user['nome']    ?? ''),
    'curto'   => (string) ($user['curto']   ?? ''),
    'email'   => (string) ($user['email']   ?? ''),
    'dtNasc'  => (string) ($user['dtNasc']  ?? ''),
    'sexo'    => (string) ($user['sexo']    ?? ''),
    'divBare' => (string) ($user['divBare'] ?? 'Não'),
    'divComp' => (string) ($user['divComp'] ?? 'Não'),
    'divRec'  => (string) ($user['divRec']  ?? 'Não'),
];
$fotoAtual = (string) ($user['foto'] ?? '');

// Clube atual (para exibir logo + nome)
$clubeAtual = null;
if (!empty($user['idClube'])) {
    $c = getClube((int) $user['idClube']);
    if ($c !== false) $clubeAtual = $c;
}

// Pedido de transferência pendente (bloqueia novo pedido)
$pedidoPendente = null;
try {
    $stmt = db()->prepare(
        'SELECT t.ID, t.idClubePedido,
                c.nome  AS clubeNome,
                c.curto AS clubeCurto
           FROM cad_clube_transfer t
           LEFT JOIN cad_clube c ON c.ID = t.idClubePedido
          WHERE t.idUsuario = :u AND t.aprovacao = :p
          ORDER BY t.ID DESC
          LIMIT 1'
    );
    $stmt->execute([':u' => $id, ':p' => 'Pendente']);
    $r = $stmt->fetch();
    if ($r !== false) $pedidoPendente = $r;
} catch (PDOException $e) {
    app_log('[usuario_perfil::transfer_pendente] ' . $e->getMessage(), 'ERRO');
}

// Clubes disponíveis para transferência (todos menos o atual)
$clubesDisponiveis = [];
try {
    $stmt = db()->query('SELECT ID, nome, curto, logo FROM cad_clube ORDER BY nome ASC');
    $idClubeAtualInt = !empty($user['idClube']) ? (int) $user['idClube'] : 0;
    while ($r = $stmt->fetch()) {
        if ((int) $r['ID'] === $idClubeAtualInt) continue;
        $clubesDisponiveis[] = $r;
    }
} catch (PDOException $e) {
    app_log('[usuario_perfil::clubes_lista] ' . $e->getMessage(), 'ERRO');
}

// Carrega flash de sessão (vindo de redirect do fluxo de transferência)
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// -------------------------------------------------------------------------
// POST
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // =====================================================================
    // Solicitar transferência de clube
    // =====================================================================
    if ($action === 'solicitar_transferencia') {
        if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada.'];
            header('Location: /cad/usuario_perfil.php', true, 303);
            exit;
        }

        $idClubePedidoRaw = trim((string) ($_POST['idClubePedido'] ?? ''));
        $idClubePedido    = ($idClubePedidoRaw === '') ? null : (int) $idClubePedidoRaw;
        $idClubeAntigo    = !empty($user['idClube']) ? (int) $user['idClube'] : null;

        $erros = [];

        if ($idClubePedido !== null) {
            if ($idClubePedido <= 0) {
                $erros[] = 'Clube inválido.';
            } elseif ($idClubePedido === $idClubeAntigo) {
                $erros[] = 'Você já está neste clube.';
            } else {
                $cl = getClube($idClubePedido);
                if ($cl === false) $erros[] = 'Clube não encontrado.';
            }
        } else {
            if ($idClubeAntigo === null) {
                $erros[] = 'Você já não pertence a nenhum clube.';
            }
        }

        // Só permite 1 pedido pendente por vez
        if (empty($erros)) {
            try {
                $stmt = db()->prepare(
                    'SELECT ID FROM cad_clube_transfer WHERE idUsuario = :u AND aprovacao = :p LIMIT 1'
                );
                $stmt->execute([':u' => $id, ':p' => 'Pendente']);
                if ($stmt->fetch() !== false) {
                    $erros[] = 'Você já tem um pedido de transferência pendente.';
                }
            } catch (PDOException $e) {
                app_log('[usuario_perfil::transfer_pendente_check] ' . $e->getMessage(), 'ERRO');
                $erros[] = 'Erro ao verificar pedidos existentes.';
            }
        }

        if (!empty($erros)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
            header('Location: /cad/usuario_perfil.php', true, 303);
            exit;
        }

        // Insere o pedido
        $aprovacao   = ($idClubePedido === null) ? 'Aprovado' : 'Pendente';
        $dtAprovacao = ($aprovacao === 'Aprovado') ? date('Y-m-d H:i:s') : null;

        try {
            $stmt = db()->prepare(
                'INSERT INTO cad_clube_transfer
                    (idUsuario, dtPedido, dtAprovacao, idClubeAntigo, idClubePedido, aprovacao)
                 VALUES (:u, :dp, :da, :ca, :cp, :a)'
            );
            $stmt->execute([
                ':u'  => $id,
                ':dp' => date('Y-m-d H:i:s'),
                ':da' => $dtAprovacao,
                ':ca' => $idClubeAntigo,
                ':cp' => $idClubePedido,
                ':a'  => $aprovacao,
            ]);
            $transferId = (int) db()->lastInsertId();
        } catch (PDOException $e) {
            app_log('[usuario_perfil::transfer_insert] ' . $e->getMessage(), 'ERRO');
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível registrar o pedido. Tente novamente.'];
            header('Location: /cad/usuario_perfil.php', true, 303);
            exit;
        }

        // "Sem clube" → aprovação imediata
        if ($idClubePedido === null) {
            if (!atualizaUsuario($id, ['idClube' => null])) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Pedido criado, mas falhou atualizar o clube. Contate a administração.'];
                header('Location: /cad/usuario_perfil.php', true, 303);
                exit;
            }
            @gravaLog($id, null, 'TRANSF_SAIU', "Saiu do clube $idClubeAntigo (transfer $transferId)");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Você não pertence mais a nenhum clube.'];
        } else {
            @gravaLog($id, null, 'TRANSF_PED', "Pediu transferência para clube $idClubePedido (transfer $transferId)");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Pedido enviado. Aguarde aprovação do clube destino.'];
        }

        header('Location: /cad/usuario_perfil.php', true, 303);
        exit;
    }

    // =====================================================================
    // Edição do perfil (fluxo existente)
    // =====================================================================
    $formData = [
        'cpf'     => trim($_POST['cpf']     ?? ''),
        'nome'    => trim($_POST['nome']    ?? ''),
        'curto'   => trim($_POST['curto']   ?? ''),
        'email'   => trim($_POST['email']   ?? ''),
        'dtNasc'  => trim($_POST['dtNasc']  ?? ''),
        'sexo'    => trim($_POST['sexo']    ?? ''),
        'divBare' => trim($_POST['divBare'] ?? 'Não'),
        'divComp' => trim($_POST['divComp'] ?? 'Não'),
        'divRec'  => trim($_POST['divRec']  ?? 'Não'),
    ];

    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $flash = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
    } else {
        $erros = [];

        if ($formData['nome'] === '') {
            $erros[] = 'Informe o nome.';
        }
        if ($formData['email'] === '' || !filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
            $erros[] = 'Informe um email válido.';
        }
        if ($formData['curto'] !== '' && strlen($formData['curto']) > 20) {
            $erros[] = 'O nome curto deve ter no máximo 20 caracteres.';
        }
        if (!in_array($formData['sexo'], ['', 'M', 'F'], true)) {
            $erros[] = 'Sexo inválido.';
        }
        if ($formData['dtNasc'] !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $formData['dtNasc']);
            if ($d === false || $d->format('Y-m-d') !== $formData['dtNasc']) {
                $erros[] = 'Data de nascimento inválida.';
            } elseif ($d > new DateTime('today')) {
                $erros[] = 'Data de nascimento não pode ser no futuro.';
            }
        }

        // Email único em cad_usuario (excluindo o próprio) e cad_clube
        if (empty($erros)) {
            $emailEmUso = false;

            $outroUsuario = getUsuarioByEmail($formData['email']);
            if ($outroUsuario !== false && (int) $outroUsuario['ID'] !== $id) {
                $emailEmUso = true;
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

        // Valida divisões conforme a idade
        if (empty($erros)) {
            $novaIdade     = _perfil_idade($formData['dtNasc']);
            $opcoesValidas = _perfil_opcoesDivisao($novaIdade);

            foreach (['divBare', 'divComp', 'divRec'] as $campo) {
                if (!in_array($formData[$campo], $opcoesValidas, true)) {
                    app_log(
                        "[perfil] Divisão '$campo' inválida ('{$formData[$campo]}') para idade " .
                        ($novaIdade === null ? 'N/D' : $novaIdade) . ". Resetando para 'Não'.",
                        'AVISO'
                    );
                    $formData[$campo] = 'Não';
                }
            }
        }

        if (empty($erros)) {
            $novaFotoPath = null;
            if (!empty($_FILES['foto']) && $_FILES['foto']['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($_FILES['foto']['error'] === UPLOAD_ERR_OK) {
                    $novaFotoPath = _perfil_salvarFoto($_FILES['foto'], $id);
                    if ($novaFotoPath === false) {
                        $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar. Tente novamente.'];
                    }
                } else {
                    app_log('[perfil] Erro de upload de foto: código ' . $_FILES['foto']['error'], 'ERRO');
                    $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar. Tente novamente.'];
                }
            }

            if ($flash === null) {
                $update = [
                    'cpf'     => $formData['cpf']    !== '' ? $formData['cpf']    : null,
                    'nome'    => $formData['nome'],
                    'curto'   => $formData['curto']  !== '' ? $formData['curto']  : null,
                    'email'   => $formData['email'],
                    'dtNasc'  => $formData['dtNasc'] !== '' ? $formData['dtNasc'] : null,
                    'sexo'    => $formData['sexo']   !== '' ? $formData['sexo']   : null,
                    'divBare' => $formData['divBare'],
                    'divComp' => $formData['divComp'],
                    'divRec'  => $formData['divRec'],
                ];
                if ($novaFotoPath !== null) {
                    $update['foto'] = $novaFotoPath;
                }

                if (empty($user['dtFiliado'])) {
                    $update['dtFiliado'] = date('Y-m-d');
                }

                if (!atualizaUsuario($id, $update)) {
                    if ($novaFotoPath !== null) {
                        _perfil_apagarFoto($novaFotoPath);
                    }
                    $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar. Tente novamente.'];
                } else {
                    if ($novaFotoPath !== null && $fotoAtual !== '' && $fotoAtual !== $novaFotoPath) {
                        _perfil_apagarFoto($fotoAtual);
                    }
                    @gravaLog($id, $user['idClube'] ?? null, 'PERFIL', 'Perfil atualizado');
                    header('Location: /cad/usuario_index.php', true, 303);
                    exit;
                }
            }
        } else {
            $flash = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
        }
    }
}

// -------------------------------------------------------------------------
// Idade atual para renderizar as divisões
// -------------------------------------------------------------------------
$idadeRender  = _perfil_idade($formData['dtNasc']);
$opcoesRender = _perfil_opcoesDivisao($idadeRender);

$pageTitle = 'Perfil — FBAF';
$activeNav = 'config';
$layCssExtra = ['layout_cad'];
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card c-container c-container--lg">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Perfil</h1>
            <p class="muted c-page-header__subtitle">
                Edite seus dados. As alterações só são gravadas ao clicar em <strong>Salvar Alterações</strong>.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </header>

    <?php if ($flash !== null): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
            <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

        <!-- Foto -->
        <div class="form-field">
            <label>Foto</label>
            <div class="c-upload-row">
                <img id="foto-preview"
                     src="<?= $fotoAtual !== '' ? htmlspecialchars($fotoAtual, ENT_QUOTES, 'UTF-8') : '' ?>"
                     alt="Foto atual"
                     class="foto-preview<?= $fotoAtual === '' ? ' u-hidden' : '' ?>">
                <div id="foto-placeholder"
                     class="foto-placeholder<?= $fotoAtual !== '' ? ' u-hidden' : '' ?>">Sem foto</div>

                <div class="u-flex-1 u-min-w-200">
                    <input type="file" id="foto" name="foto" accept="image/jpeg,image/png"
                           data-preview-img="foto-preview"
                           data-preview-placeholder="foto-placeholder">
                    <p class="c-hint">
                        JPG ou PNG, máx. 2 MB. Selecione uma nova foto e clique em <strong>Salvar Alterações</strong>.
                    </p>
                </div>
            </div>
        </div>

        <!-- Nome -->
        <div class="form-field">
            <label for="nome">Nome *</label>
            <input type="text" id="nome" name="nome" required maxlength="150"
                   value="<?= htmlspecialchars($formData['nome'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <!-- Nome curto -->
        <div class="form-field">
            <label for="curto">Nome curto</label>
            <input type="text" id="curto" name="curto" maxlength="20"
                   value="<?= htmlspecialchars($formData['curto'], ENT_QUOTES, 'UTF-8') ?>">
            <p class="c-hint">Como você quer ser chamado. Máx. 20 caracteres.</p>
        </div>

        <!-- Email -->
        <div class="form-field">
            <label for="email">Email *</label>
            <input type="email" id="email" name="email" required maxlength="100" autocomplete="email"
                   value="<?= htmlspecialchars($formData['email'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <!-- CPF -->
        <div class="form-field">
            <label for="cpf">CPF</label>
            <input type="text" id="cpf" name="cpf" maxlength="15" placeholder="000.000.000-00"
                   value="<?= htmlspecialchars($formData['cpf'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <!-- Nascimento + Sexo -->
        <div class="c-form-grid c-form-grid--2">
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
        </div>

        <!-- ============== CLUBE ============== -->
        <div class="form-field u-mt-16">
            <label>Clube</label>
            <div class="clube-box">
                <?php if ($clubeAtual !== null): ?>
                    <?php if (!empty($clubeAtual['logo'])): ?>
                        <img src="<?= htmlspecialchars((string) $clubeAtual['logo'], ENT_QUOTES, 'UTF-8') ?>"
                             alt="Logo do clube" class="clube-logo">
                    <?php else: ?>
                        <div class="clube-placeholder">sem<br>logo</div>
                    <?php endif; ?>
                    <div class="clube-info">
                        <div class="clube-nome">
                            <?= htmlspecialchars((string) ($clubeAtual['nome'] ?? '—'), ENT_QUOTES, 'UTF-8') ?>
                        </div>
                        <?php if (!empty($clubeAtual['curto'])): ?>
                            <div class="clube-sub">
                                <?= htmlspecialchars((string) $clubeAtual['curto'], ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($pedidoPendente !== null): ?>
                            <div class="clube-sub u-color-warn">
                                ⏳ Pedido pendente para
                                <strong><?= htmlspecialchars(
                                    !empty($pedidoPendente['clubeCurto'])
                                        ? $pedidoPendente['clubeCurto'] . ' — ' . $pedidoPendente['clubeNome']
                                        : (string) ($pedidoPendente['clubeNome'] ?? 'clube destino'),
                                    ENT_QUOTES, 'UTF-8'
                                ) ?></strong>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="clube-placeholder">sem<br>clube</div>
                    <div class="clube-info">
                        <div class="clube-nome u-color-muted">Sem clube</div>
                        <?php if ($pedidoPendente !== null): ?>
                            <div class="clube-sub u-color-warn">
                                ⏳ Pedido pendente para
                                <strong><?= htmlspecialchars(
                                    !empty($pedidoPendente['clubeCurto'])
                                        ? $pedidoPendente['clubeCurto'] . ' — ' . $pedidoPendente['clubeNome']
                                        : (string) ($pedidoPendente['clubeNome'] ?? 'clube destino'),
                                    ENT_QUOTES, 'UTF-8'
                                ) ?></strong>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <button type="button"
                        class="btn btn-secondary btn-sm"
                        data-abrir-clube
                        <?= ($pedidoPendente !== null) ? 'disabled title="Você já tem um pedido pendente"' : '' ?>>
                    Solicitar Mudança de Clube
                </button>
            </div>
        </div>

        <!-- Classes -->
        <h2 class="u-mt-20">Classes de Idade</h2>
        <p class="muted u-fs-md u-mb-10">
            <?php if ($idadeRender !== null): ?>
                Idade atual: <strong><?= $idadeRender ?></strong> ano(s).
            <?php else: ?>
                Informe a data de nascimento para habilitar as opções de classes favoritas.
            <?php endif; ?>
            Escolha a classe de idade favorita para ranqueamento nas divisões abaixo.
        </p>

        <div class="c-form-grid c-form-grid--3">
            <div class="form-field">
                <label for="divBare">Barebow</label>
                <select id="divBare" name="divBare">
                    <?php foreach ($opcoesRender as $op): ?>
                        <option value="<?= htmlspecialchars($op, ENT_QUOTES, 'UTF-8') ?>"
                                <?= $formData['divBare'] === $op ? 'selected' : '' ?>>
                            <?= htmlspecialchars($op, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label for="divComp">Composto</label>
                <select id="divComp" name="divComp">
                    <?php foreach ($opcoesRender as $op): ?>
                        <option value="<?= htmlspecialchars($op, ENT_QUOTES, 'UTF-8') ?>"
                                <?= $formData['divComp'] === $op ? 'selected' : '' ?>>
                            <?= htmlspecialchars($op, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label for="divRec">Recurvo</label>
                <select id="divRec" name="divRec">
                    <?php foreach ($opcoesRender as $op): ?>
                        <option value="<?= htmlspecialchars($op, ENT_QUOTES, 'UTF-8') ?>"
                                <?= $formData['divRec'] === $op ? 'selected' : '' ?>>
                            <?= htmlspecialchars($op, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="c-form-actions">
            <button type="submit" class="btn">Salvar Alterações</button>
        </div>
    </form>
</section>

<!-- ============================ DIÁLOGO: MUDANÇA DE CLUBE ============================ -->
<dialog id="dialog-clube" class="lay-dialogo">
    <form method="post" id="form-clube">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="solicitar_transferencia">

        <h2>Solicitar Mudança de Clube</h2>

        <p class="muted c-hint c-hint--md">
            Selecione o clube destino. O pedido será aprovado pelo clube escolhido.
            <?php if ($clubeAtual !== null): ?>
                <br>Selecionar <strong>Sem clube</strong> desvincula você imediatamente.
            <?php endif; ?>
        </p>

        <?php if (empty($clubesDisponiveis) && $clubeAtual === null): ?>
            <p class="muted">Nenhum clube cadastrado ainda.</p>
        <?php else: ?>
            <div class="clube-list">
                <?php foreach ($clubesDisponiveis as $c): ?>
                    <label class="clube-opt">
                        <input type="radio" name="idClubePedido" value="<?= (int) $c['ID'] ?>">
                        <?php if (!empty($c['logo'])): ?>
                            <img src="<?= htmlspecialchars((string) $c['logo'], ENT_QUOTES, 'UTF-8') ?>"
                                 alt="Logo" class="clube-opt-logo">
                        <?php else: ?>
                            <div class="clube-opt-ph">sem<br>logo</div>
                        <?php endif; ?>
                        <div>
                            <div class="clube-opt-nome">
                                <?= htmlspecialchars((string) ($c['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                            </div>
                            <?php if (!empty($c['curto'])): ?>
                                <div class="clube-opt-sub">
                                    <?= htmlspecialchars((string) $c['curto'], ENT_QUOTES, 'UTF-8') ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </label>
                <?php endforeach; ?>

                <?php if ($clubeAtual !== null): ?>
                    <label class="clube-opt">
                        <input type="radio" name="idClubePedido" value="">
                        <div class="clube-opt-ph">sem<br>clube</div>
                        <div>
                            <div class="clube-opt-nome u-color-muted">
                                Sem clube
                            </div>
                            <div class="clube-opt-sub">
                                Desvincula do clube atual imediatamente
                            </div>
                        </div>
                    </label>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-clube">Cancelar</button>
            <button type="submit" class="btn"
                    <?= empty($clubesDisponiveis) && $clubeAtual === null ? 'disabled' : '' ?>>
                Confirmar Pedido de Transferência de Clube
            </button>
        </div>
    </form>
</dialog>

<?php
$layJsExtra = ['layout_cad_usuario_perfil'];
require_once __DIR__ . '/../lay/rodape.php';