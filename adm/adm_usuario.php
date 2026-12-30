<?php
// =========================================================================
// /adm/adm_usuario.php — Administração de usuários (Master)
//
// Funcionalidades:
//   - Importação em massa via CSV (;), com preview: válidos à esquerda,
//     inválidos com motivo à direita. Só insere após confirmação.
//   - Filtros: matrícula (ID), nome, regularidade
//   - Listagem com Editar (futura página) e Apagar
//
// Acesso: exigir_master()
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../cad/fn_usuario.php';
require_once __DIR__ . '/../cad/fn_clube.php';

inicia_sessao();
exigir_master();

// CSRF
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// =========================================================================
// Download do modelo CSV
// =========================================================================
if (isset($_GET['download_template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="modelo_usuarios.csv"');
    echo "\xEF\xBB\xBF"; // BOM UTF-8 (para Excel)
    echo "nome;email;cpf;senha;dtNasc;sexo;idClube;regularidade;acessFiliado;acessClube;acessDiretoria;acessSistema;curto;dtFiliado\n";
    echo "João da Silva;joao@exemplo.com;123.456.789-00;senha123;1990-05-15;M;;Pendente;Visitante;Integrante;Não;Não;João;\n";
    echo "Maria Oliveira;maria@exemplo.com;;;;F;;Ativo;Filiado;Integrante;Não;Não;;\n";
    exit;
}

// =========================================================================
// Helpers de CSV
// =========================================================================

/**
 * Lê um arquivo CSV (separado por ;) com cabeçalho na primeira linha.
 * Retorna ['rows' => [{linha, fields}], 'header_map' => [colLower => idx]]
 * ou false se o arquivo for inválido (sem cabeçalho válido).
 */
function _sys_usuarios_csv_ler(string $arquivo): array|false
{
    if (!is_file($arquivo) || !is_readable($arquivo)) {
        return false;
    }
    $content = file_get_contents($arquivo);
    if ($content === false) {
        return false;
    }
    // Remove BOM UTF-8
    if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
        $content = substr($content, 3);
    }
    // Converte Windows-1252 → UTF-8 se necessário
    if (!mb_check_encoding($content, 'UTF-8')) {
        $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }
    // Normaliza quebras de linha
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    $lines   = explode("\n", $content);

    $header    = null;
    $headerMap = [];
    $rows      = [];

    foreach ($lines as $i => $line) {
        $lineNum = $i + 1;
        if (trim($line) === '') {
            continue;
        }
        $fields = str_getcsv($line, ';', '"', '\\');

        if ($header === null) {
            $header = array_map('trim', $fields);
            foreach ($header as $idx => $nomeCol) {
                $headerMap[strtolower(trim($nomeCol))] = $idx;
            }
            continue;
        }

        $rows[] = ['linha' => $lineNum, 'fields' => $fields];
    }

    if ($header === null) {
        return false;
    }
    // Cabeçalho mínimo exigido
    if (!isset($headerMap['nome']) || !isset($headerMap['email'])) {
        return false;
    }

    return ['rows' => $rows, 'header_map' => $headerMap];
}

/**
 * Extrai um valor do array $fields usando o mapa do header.
 */
function _sys_usuarios_csv_get(array $fields, array $headerMap, string $col): string
{
    $key = strtolower($col);
    if (!isset($headerMap[$key])) {
        return '';
    }
    $idx = $headerMap[$key];
    return isset($fields[$idx]) ? trim((string) $fields[$idx]) : '';
}

/**
 * Valida uma linha do CSV.
 * Retorna ['ok' => true, 'dados' => [...], 'senha' => '...'] ou
 *         ['ok' => false, 'motivo' => '...'].
 */
function _sys_usuarios_csv_validar(array $fields, array $headerMap, array &$seenEmails, array &$seenCpfs): array
{
    $nome          = _sys_usuarios_csv_get($fields, $headerMap, 'nome');
    $email         = _sys_usuarios_csv_get($fields, $headerMap, 'email');
    $cpf           = _sys_usuarios_csv_get($fields, $headerMap, 'cpf');
    $senha         = _sys_usuarios_csv_get($fields, $headerMap, 'senha');
    $dtNasc        = _sys_usuarios_csv_get($fields, $headerMap, 'dtNasc');
    $sexo          = _sys_usuarios_csv_get($fields, $headerMap, 'sexo');
    $idClubeRaw    = _sys_usuarios_csv_get($fields, $headerMap, 'idClube');
    $regularidade  = _sys_usuarios_csv_get($fields, $headerMap, 'regularidade');
    $acessFiliado  = _sys_usuarios_csv_get($fields, $headerMap, 'acessFiliado');
    $acessClube    = _sys_usuarios_csv_get($fields, $headerMap, 'acessClube');
    $acessDiretoria= _sys_usuarios_csv_get($fields, $headerMap, 'acessDiretoria');
    $acessSistema  = _sys_usuarios_csv_get($fields, $headerMap, 'acessSistema');
    $curto         = _sys_usuarios_csv_get($fields, $headerMap, 'curto');
    $dtFiliado     = _sys_usuarios_csv_get($fields, $headerMap, 'dtFiliado');

    // Nome (obrigatório)
    if ($nome === '') {
        return ['ok' => false, 'motivo' => 'Nome vazio'];
    }
    if (mb_strlen($nome) > 150) {
        return ['ok' => false, 'motivo' => 'Nome > 150 caracteres'];
    }

    // Email (obrigatório, válido, único)
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'motivo' => 'Email inválido'];
    }
    if (mb_strlen($email) > 100) {
        return ['ok' => false, 'motivo' => 'Email > 100 caracteres'];
    }
    $emailLower = strtolower($email);
    if (isset($seenEmails[$emailLower])) {
        return ['ok' => false, 'motivo' => 'Email duplicado no CSV'];
    }
    if (getUsuarioByEmail($email) !== false || getClubeByEmail($email) !== false) {
        return ['ok' => false, 'motivo' => 'Email já cadastrado'];
    }

    // Senha (obrigatória)
    if ($senha === '') {
        return ['ok' => false, 'motivo' => 'Senha obrigatória'];
    }
    if (mb_strlen($senha) < 6) {
        return ['ok' => false, 'motivo' => 'Senha < 6 caracteres'];
    }

    // CPF (opcional, único)
    if ($cpf !== '') {
        if (mb_strlen($cpf) > 15) {
            return ['ok' => false, 'motivo' => 'CPF > 15 caracteres'];
        }
        if (isset($seenCpfs[$cpf])) {
            return ['ok' => false, 'motivo' => 'CPF duplicado no CSV'];
        }
        try {
            $stmt = db()->prepare('SELECT ID FROM cad_usuario WHERE cpf = :c LIMIT 1');
            $stmt->execute([':c' => $cpf]);
            if ($stmt->fetch() !== false) {
                return ['ok' => false, 'motivo' => 'CPF já cadastrado'];
            }
        } catch (PDOException $e) {
            app_log('[sys_usuario::csv_validar] ' . $e->getMessage(), 'ERRO');
            return ['ok' => false, 'motivo' => 'Erro ao verificar CPF'];
        }
    }

    // dtNasc
    if ($dtNasc !== '') {
        $d = DateTime::createFromFormat('Y-m-d', $dtNasc);
        if ($d === false || $d->format('Y-m-d') !== $dtNasc) {
            return ['ok' => false, 'motivo' => 'Data de nascimento inválida'];
        }
        if ($d > new DateTime('today')) {
            return ['ok' => false, 'motivo' => 'Data de nascimento futura'];
        }
    }

    // dtFiliado
    if ($dtFiliado !== '') {
        $d = DateTime::createFromFormat('Y-m-d', $dtFiliado);
        if ($d === false || $d->format('Y-m-d') !== $dtFiliado) {
            return ['ok' => false, 'motivo' => 'Data de filiação inválida'];
        }
    }

    // Sexo
    if ($sexo !== '' && !in_array($sexo, ['M', 'F'], true)) {
        return ['ok' => false, 'motivo' => 'Sexo inválido (M/F)'];
    }

    // idClube
    $idClube = null;
    if ($idClubeRaw !== '') {
        if (!ctype_digit($idClubeRaw)) {
            return ['ok' => false, 'motivo' => 'idClube não numérico'];
        }
        $idClube = (int) $idClubeRaw;
        if (getClube($idClube) === false) {
            return ['ok' => false, 'motivo' => 'Clube inexistente (id=' . $idClube . ')'];
        }
    }

    // Regularidade
    if ($regularidade !== '' && !in_array($regularidade, ['Ativo', 'Inativo', 'Pendente'], true)) {
        return ['ok' => false, 'motivo' => 'Regularidade inválida'];
    }

    // Acessos
    if ($acessFiliado !== '' && !in_array($acessFiliado, ['Visitante', 'Filiado', 'Competidor'], true)) {
        return ['ok' => false, 'motivo' => 'acessFiliado inválido'];
    }
    if ($acessClube !== '' && !in_array($acessClube, ['Integrante', 'Gestor'], true)) {
        return ['ok' => false, 'motivo' => 'acessClube inválido'];
    }
    if ($acessDiretoria !== '' && !in_array($acessDiretoria, ['Não', 'Presidencia', 'Conselho', 'Admin', 'Tecnica', 'Financa', 'Saude'], true)) {
        return ['ok' => false, 'motivo' => 'acessDiretoria inválido'];
    }
    if ($acessSistema !== '' && !in_array($acessSistema, ['Não', 'Master'], true)) {
        return ['ok' => false, 'motivo' => 'acessSistema inválido'];
    }

    // Curto
    if ($curto !== '' && mb_strlen($curto) > 20) {
        return ['ok' => false, 'motivo' => 'Curto > 20 caracteres'];
    }

    // Marca como visto (para detectar duplicidade dentro do próprio CSV)
    $seenEmails[$emailLower] = true;
    if ($cpf !== '') {
        $seenCpfs[$cpf] = true;
    }

    // Array pronto para gravaUsuario (sem senha — password vem separado)
    $dados = [
        'nome'           => $nome,
        'email'          => $email,
        'cpf'            => $cpf !== '' ? $cpf : null,
        'dtNasc'         => $dtNasc !== '' ? $dtNasc : null,
        'sexo'           => $sexo !== '' ? $sexo : null,
        'idClube'        => $idClube,
        'regularidade'   => $regularidade   !== '' ? $regularidade   : 'Pendente',
        'acessFiliado'   => $acessFiliado   !== '' ? $acessFiliado   : 'Visitante',
        'acessClube'     => $acessClube     !== '' ? $acessClube     : 'Integrante',
        'acessDiretoria' => $acessDiretoria !== '' ? $acessDiretoria : 'Não',
        'acessSistema'   => $acessSistema   !== '' ? $acessSistema   : 'Não',
        'curto'          => $curto !== '' ? $curto : null,
        'dtFiliado'      => $dtFiliado !== '' ? $dtFiliado : date('Y-m-d'),
    ];

    return ['ok' => true, 'dados' => $dados, 'senha' => $senha];
}

// =========================================================================
// POST handlers
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /adm/adm_usuario.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    // -------- Preview CSV --------
    if ($action === 'preview_csv') {
        if (empty($_FILES['csv_file']) || $_FILES['csv_file']['error'] === UPLOAD_ERR_NO_FILE) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Selecione um arquivo CSV.'];
        } elseif ($_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Erro ao receber o arquivo (código ' . $_FILES['csv_file']['error'] . ').'];
        } elseif ($_FILES['csv_file']['size'] > 5 * 1024 * 1024) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Arquivo > 5 MB.'];
        } else {
            $parsed = _sys_usuarios_csv_ler($_FILES['csv_file']['tmp_name']);
            if ($parsed === false) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível ler o CSV. Verifique se tem cabeçalho com "nome" e "email".'];
            } elseif (count($parsed['rows']) > 5000) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'CSV com mais de 5000 linhas. Divida em partes menores.'];
            } else {
                $valid      = [];
                $invalid    = [];
                $seenEmails = [];
                $seenCpfs   = [];

                foreach ($parsed['rows'] as $row) {
                    $linha  = $row['linha'];
                    $fields = $row['fields'];

                    $res = _sys_usuarios_csv_validar($fields, $parsed['header_map'], $seenEmails, $seenCpfs);

                    if ($res['ok']) {
                        $valid[] = [
                            'linha' => $linha,
                            'dados' => $res['dados'],
                            'senha' => $res['senha'],
                        ];
                    } else {
                        $invalid[] = [
                            'linha'  => $linha,
                            'nome'   => _sys_usuarios_csv_get($fields, $parsed['header_map'], 'nome'),
                            'email'  => _sys_usuarios_csv_get($fields, $parsed['header_map'], 'email'),
                            'motivo' => $res['motivo'],
                        ];
                    }
                }

                $_SESSION['csv_preview'] = [
                    'filename'   => $_FILES['csv_file']['name'] ?? 'arquivo.csv',
                    'valid'      => $valid,
                    'invalid'    => $invalid,
                    'created_at' => time(),
                ];
                $_SESSION['flash'] = [
                    'tipo'  => 'success',
                    'texto' => sprintf('%d linha(s) válida(s) e %d com problema(s). Revise abaixo e confirme.', count($valid), count($invalid)),
                ];
            }
        }
        header('Location: /adm/adm_usuario.php', true, 303);
        exit;
    }

    // -------- Confirmar CSV --------
    if ($action === 'confirm_csv') {
        $preview = $_SESSION['csv_preview'] ?? null;
        if ($preview === null || empty($preview['valid'])) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Nada para confirmar (sessão expirada ou lista vazia).'];
            unset($_SESSION['csv_preview']);
            header('Location: /adm/adm_usuario.php', true, 303);
            exit;
        }

        $okCount     = 0;
        $failCount   = 0;
        $failReasons = [];

        foreach ($preview['valid'] as $item) {
            $dados = $item['dados'];
            $senha = $item['senha'] ?? '';

            $id = gravaUsuario($dados);
            if ($id === false) {
                $failCount++;
                $failReasons[] = 'Linha ' . $item['linha'] . ' (' . ($dados['email'] ?? '?') . ')';
                continue;
            }

            if (!setSenhaUsuario((int) $id, $senha)) {
                apagaUsuario((int) $id);
                $failCount++;
                $failReasons[] = 'Linha ' . $item['linha'] . ' (falha ao definir senha)';
                continue;
            }

            $okCount++;
        }

        unset($_SESSION['csv_preview']);

        if ($failCount === 0) {
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "$okCount usuário(s) incluído(s) com sucesso."];
        } else {
            $detalhe = count($failReasons) > 5
                ? implode(', ', array_slice($failReasons, 0, 5)) . '...'
                : implode(', ', $failReasons);
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => "$okCount incluído(s), $failCount falha(s): $detalhe"];
        }
        @gravaLog(usuario_id(), null, 'CSV_USR', "Importou $okCount usuário(s) via CSV");
        header('Location: /adm/adm_usuario.php', true, 303);
        exit;
    }

    // -------- Cancelar CSV --------
    if ($action === 'cancel_csv') {
        unset($_SESSION['csv_preview']);
        $_SESSION['flash'] = ['tipo' => 'info', 'texto' => 'Importação cancelada.'];
        header('Location: /adm/adm_usuario.php', true, 303);
        exit;
    }

    // -------- Apagar usuário --------
    if ($action === 'delete') {
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } elseif ($id === usuario_id()) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Você não pode apagar a si mesmo por aqui.'];
        } else {
            if (apagaUsuario($id)) {
                @gravaLog(usuario_id(), null, 'DEL_USR', "Removeu usuário ID $id");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Usuário ID $id removido."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível remover o usuário ID $id."];
            }
        }
        header('Location: /adm/adm_usuario.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /adm/adm_usuario.php', true, 303);
    exit;
}

// =========================================================================
// GET: filtros, flash, preview
// =========================================================================
$fMatricula = '';
if (isset($_GET['matricula']) && $_GET['matricula'] !== '' && ctype_digit(trim($_GET['matricula']))) {
    $fMatricula = trim($_GET['matricula']);
}
$fNome         = isset($_GET['nome'])         ? trim($_GET['nome'])         : '';
$fRegularidade = isset($_GET['regularidade']) ? trim($_GET['regularidade']) : '';

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$csvPreview = $_SESSION['csv_preview'] ?? null;

$users = listaUsuarioAdmin(
    $fMatricula !== '' ? (int) $fMatricula : null,
    $fNome !== '' ? $fNome : null,
    $fRegularidade !== '' ? $fRegularidade : null
);

// =========================================================================
// Render
// =========================================================================
$pageTitle = 'Usuários — Sistema — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<style>
.badge { display:inline-block; padding:2px 7px; border-radius:10px; font-size:.72rem; font-weight:600; margin:1px 3px 1px 0; white-space:nowrap; }
.badge-default { background:#e5e7eb; color:#374151; }
.badge-info    { background:#dbeafe; color:#1e40af; }
.badge-warn    { background:#fef3c7; color:#92400e; }
.badge-danger  { background:#fee2e2; color:#991b1b; }

.csv-preview-wrap { display:grid; grid-template-columns:1fr 1fr; gap:16px; }
@media (max-width: 900px) { .csv-preview-wrap { grid-template-columns:1fr; } }
.csv-preview-box { border:1px solid #e2e5ea; border-radius:8px; overflow:hidden; }
.csv-preview-box header { padding:10px 14px; font-weight:600; font-size:.92rem; }
.csv-preview-box.valid header { background:#f0fdf4; color:#166534; }
.csv-preview-box.invalid header { background:#fef2f2; color:#991b1b; }
.csv-preview-scroll { max-height:360px; overflow-y:auto; }
.csv-preview-table { width:100%; border-collapse:collapse; font-size:.82rem; }
.csv-preview-table th, .csv-preview-table td { padding:6px 8px; text-align:left; border-bottom:1px solid #f1f5f9; }
.csv-preview-table th { background:#f8fafc; font-weight:600; position:sticky; top:0; }
</style>

<section class="card">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; margin-bottom:8px;">
        <div>
            <h1 style="margin-bottom:4px;">Usuários</h1>
            <p class="muted" style="margin:0;">Administração de usuários do sistema (Master).</p>
        </div>
        <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
    </div>

    <?php if ($flash !== null): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
            <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
        <form method="post" enctype="multipart/form-data" id="csv-form" style="display:inline;">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="preview_csv">
            <input type="file" id="csv-file" name="csv_file" accept=".csv,text/csv"
                   style="display:none"
                   onchange="document.getElementById('csv-form').submit()">
            <button type="button" class="btn" onclick="document.getElementById('csv-file').click()">
                📤 Importar CSV
            </button>
        </form>
        <a href="/adm/adm_usuario.php?download_template=1" class="btn btn-secondary btn-sm">
            ⬇️ Baixar modelo CSV
        </a>
        <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">
            ← Voltar ao painel Master
        </a>
    </div>
    <p class="muted" style="font-size:.8rem; margin-top:8px;">
        CSV separado por ponto e vírgula (<code>;</code>), com cabeçalho na primeira linha.
        Colunas aceitas (ordem livre): <code>nome</code>, <code>email</code>, <code>cpf</code>,
        <code>senha</code>, <code>dtNasc</code>, <code>sexo</code>, <code>idClube</code>,
        <code>regularidade</code>, <code>acessFiliado</code>, <code>acessClube</code>,
        <code>acessDiretoria</code>, <code>acessSistema</code>, <code>curto</code>,
        <code>dtFiliado</code>. Obrigatórios: <code>nome</code>, <code>email</code>, <code>senha</code>.
    </p>
</section>

<?php if ($csvPreview !== null): ?>
    <?php
    $valid   = $csvPreview['valid']   ?? [];
    $invalid = $csvPreview['invalid'] ?? [];
    ?>
    <section class="card">
        <h2>Pré-visualização do CSV</h2>
        <p class="muted">
            Arquivo: <strong><?= htmlspecialchars((string) ($csvPreview['filename'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong> —
            nada foi gravado ainda. Confira e confirme.
        </p>

        <div class="csv-preview-wrap">
            <div class="csv-preview-box valid">
                <header>✅ <?= count($valid) ?> linha(s) válida(s)</header>
                <div class="csv-preview-scroll">
                    <?php if (empty($valid)): ?>
                        <p style="padding:12px;" class="muted">Nenhuma linha válida.</p>
                    <?php else: ?>
                        <table class="csv-preview-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Nome</th>
                                    <th>Email</th>
                                    <th>CPF</th>
                                    <th>Clube</th>
                                    <th>Reg.</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($valid as $v): ?>
                                    <tr>
                                        <td><?= (int) $v['linha'] ?></td>
                                        <td><?= htmlspecialchars((string) ($v['dados']['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($v['dados']['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($v['dados']['cpf'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($v['dados']['idClube'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($v['dados']['regularidade'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>

            <div class="csv-preview-box invalid">
                <header>❌ <?= count($invalid) ?> linha(s) com problema</header>
                <div class="csv-preview-scroll">
                    <?php if (empty($invalid)): ?>
                        <p style="padding:12px;" class="muted">Nenhuma linha com problema. 🎉</p>
                    <?php else: ?>
                        <table class="csv-preview-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Nome</th>
                                    <th>Email</th>
                                    <th>Motivo</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($invalid as $v): ?>
                                    <tr>
                                        <td><?= (int) $v['linha'] ?></td>
                                        <td><?= htmlspecialchars((string) ($v['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($v['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($v['motivo'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:16px;">
            <form method="post" style="display:inline;">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="confirm_csv">
                <button type="submit" class="btn" <?= empty($valid) ? 'disabled' : '' ?>>
                    ✅ Confirmar e incluir <?= count($valid) ?> usuário(s)
                </button>
            </form>
            <form method="post" style="display:inline;">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="cancel_csv">
                <button type="submit" class="btn btn-secondary">Cancelar</button>
            </form>
        </div>
    </section>
<?php endif; ?>

<section class="card">
    <h2>Filtros</h2>
    <form method="get" action="/adm/adm_usuario.php" style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end;">
        <div style="flex:1; min-width:130px;">
            <label for="f-matricula" style="display:block; font-size:.82rem; margin-bottom:4px;">Matrícula (ID)</label>
            <input type="text" id="f-matricula" name="matricula"
                   value="<?= htmlspecialchars($fMatricula, ENT_QUOTES, 'UTF-8') ?>"
                   inputmode="numeric" placeholder="Ex.: 1001">
        </div>
        <div style="flex:2; min-width:200px;">
            <label for="f-nome" style="display:block; font-size:.82rem; margin-bottom:4px;">Nome</label>
            <input type="text" id="f-nome" name="nome"
                   value="<?= htmlspecialchars($fNome, ENT_QUOTES, 'UTF-8') ?>"
                   placeholder="Buscar por nome...">
        </div>
        <div style="flex:1; min-width:140px;">
            <label for="f-reg" style="display:block; font-size:.82rem; margin-bottom:4px;">Regularidade</label>
            <select id="f-reg" name="regularidade">
                <option value="">— Todos —</option>
                <option value="Ativo"    <?= $fRegularidade === 'Ativo'    ? 'selected' : '' ?>>Ativo</option>
                <option value="Inativo"  <?= $fRegularidade === 'Inativo'  ? 'selected' : '' ?>>Inativo</option>
                <option value="Pendente" <?= $fRegularidade === 'Pendente' ? 'selected' : '' ?>>Pendente</option>
            </select>
        </div>
        <div>
            <button type="submit" class="btn">Filtrar</button>
            <a href="/adm/adm_usuario.php" class="btn btn-secondary">Limpar</a>
        </div>
    </form>
</section>

<section class="card">
    <h2>Usuários cadastrados</h2>

    <?php if ($users === false): ?>
        <div class="alert alert-danger">Erro ao carregar a lista. Verifique /log/app.log.</div>
    <?php elseif (empty($users)): ?>
        <p class="muted">
            Nenhum usuário encontrado<?= ($fMatricula !== '' || $fNome !== '' || $fRegularidade !== '') ? ' com os filtros atuais.' : '.' ?>
        </p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Matrícula</th>
                    <th>Nome curto</th>
                    <th>Acessos</th>
                    <th>Email</th>
                    <th>Clube</th>
                    <th style="text-align:right;">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                    <?php
                    // Nome curto: usa "curto" ou primeira palavra do nome completo
                    $curtoDisplay = !empty($u['curto'])
                        ? $u['curto']
                        : (preg_split('/\s+/', trim((string) $u['nome']))[0] ?? '');
                    // Clube: sigla se houver, senão nome, senão traço
                    $clubeDisplay = !empty($u['clubeCurto'])
                        ? $u['clubeCurto']
                        : (!empty($u['clubeNome']) ? $u['clubeNome'] : '—');

                    $aF = ($u['acessFiliado']   ?? '') !== '' ? $u['acessFiliado']   : 'Visitante';
                    $aC = ($u['acessClube']     ?? '') !== '' ? $u['acessClube']     : 'Integrante';
                    $aD = ($u['acessDiretoria'] ?? '') !== '' ? $u['acessDiretoria'] : 'Não';
                    $aS = ($u['acessSistema']   ?? '') !== '' ? $u['acessSistema']   : 'Não';
                    ?>
                    <tr>
                        <td><?= (int) $u['ID'] ?></td>
                        <td><?= htmlspecialchars($curtoDisplay, ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <span class="badge <?= $aF === 'Visitante' ? 'badge-default' : 'badge-info' ?>"
                                  title="Filiado: <?= htmlspecialchars($aF, ENT_QUOTES, 'UTF-8') ?>">
                                F: <?= htmlspecialchars($aF, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <span class="badge <?= $aC === 'Integrante' ? 'badge-default' : 'badge-info' ?>"
                                  title="Clube: <?= htmlspecialchars($aC, ENT_QUOTES, 'UTF-8') ?>">
                                C: <?= htmlspecialchars($aC, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <?php if ($aD !== 'Não'): ?>
                                <span class="badge badge-warn"
                                      title="Diretoria: <?= htmlspecialchars($aD, ENT_QUOTES, 'UTF-8') ?>">
                                    D: <?= htmlspecialchars($aD, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($aS !== 'Não'): ?>
                                <span class="badge badge-danger"
                                      title="Sistema: <?= htmlspecialchars($aS, ENT_QUOTES, 'UTF-8') ?>">
                                    S: <?= htmlspecialchars($aS, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars((string) ($u['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($clubeDisplay, ENT_QUOTES, 'UTF-8') ?></td>
                        <td style="text-align:right; white-space:nowrap;">
                            <a href="/adm/adm_usuario_edit.php?id=<?= (int) $u['ID'] ?>" class="btn btn-sm btn-secondary">Editar</a>
                            <form method="post" style="display:inline;"
                                  onsubmit="return confirm('Apagar o usuário ID <?= (int) $u['ID'] ?>?\n\nEsta ação não pode ser desfeita.');">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $u['ID'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Apagar</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';
