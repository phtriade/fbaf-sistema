<?php
// =========================================================================
// /adm/adm_clube.php — Administração de clubes (Master)
//
// Funcionalidades:
//   - Importação em massa via CSV (;), com preview: válidos à esquerda,
//     inválidos com motivo à direita. Só insere após confirmação.
//   - Filtro: apenas por nome
//   - Listagem alfabética por nome: logo (thumb), curto, nome,
//     regularidade, ações (Editar / Apagar)
//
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
    header('Content-Disposition: attachment; filename="modelo_clubes.csv"');
    echo "\xEF\xBB\xBF"; // BOM UTF-8
    echo "nome;email;cnpj;senha;curto;dtFundacao;regularidade\n";
    echo "Clube Teste de Arco;clube.teste@exemplo.com;12.345.678/0001-90;senha123;CETA;2010-05-15;Ativo\n";
    echo "Associacao Arqueiros do Sul;arq.sul@exemplo.com;;senha123;;;Pendente\n";
    exit;
}

// =========================================================================
// Helpers de CSV (prefixo _sys_clubes_ para não colidir com _sys_usuarios_)
// =========================================================================

function _sys_clubes_csv_ler(string $arquivo): array|false
{
    if (!is_file($arquivo) || !is_readable($arquivo)) {
        return false;
    }
    $content = file_get_contents($arquivo);
    if ($content === false) {
        return false;
    }
    if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
        $content = substr($content, 3);
    }
    if (!mb_check_encoding($content, 'UTF-8')) {
        $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }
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
    if (!isset($headerMap['nome']) || !isset($headerMap['email'])) {
        return false;
    }

    return ['rows' => $rows, 'header_map' => $headerMap];
}

function _sys_clubes_csv_get(array $fields, array $headerMap, string $col): string
{
    $key = strtolower($col);
    if (!isset($headerMap[$key])) {
        return '';
    }
    $idx = $headerMap[$key];
    return isset($fields[$idx]) ? trim((string) $fields[$idx]) : '';
}

/**
 * Valida uma linha do CSV de clubes.
 * @return array ['ok'=>true,'dados'=>[...],'senha'=>...] ou ['ok'=>false,'motivo'=>...]
 */
function _sys_clubes_csv_validar(
    array $fields,
    array $headerMap,
    array &$seenEmails,
    array &$seenNomes,
    array &$seenCnpjs,
    array &$seenCurtos
): array {
    $nome         = _sys_clubes_csv_get($fields, $headerMap, 'nome');
    $email        = _sys_clubes_csv_get($fields, $headerMap, 'email');
    $cnpj         = _sys_clubes_csv_get($fields, $headerMap, 'cnpj');
    $senha        = _sys_clubes_csv_get($fields, $headerMap, 'senha');
    $curto        = _sys_clubes_csv_get($fields, $headerMap, 'curto');
    $dtFundacao   = _sys_clubes_csv_get($fields, $headerMap, 'dtFundacao');
    $regularidade = _sys_clubes_csv_get($fields, $headerMap, 'regularidade');

    // Nome
    if ($nome === '') {
        return ['ok' => false, 'motivo' => 'Nome vazio'];
    }
    if (mb_strlen($nome) > 150) {
        return ['ok' => false, 'motivo' => 'Nome > 150 caracteres'];
    }
    $nomeLower = mb_strtolower($nome);
    if (isset($seenNomes[$nomeLower])) {
        return ['ok' => false, 'motivo' => 'Nome duplicado no CSV'];
    }
    try {
        $stmt = db()->prepare('SELECT ID FROM cad_clube WHERE nome = :n LIMIT 1');
        $stmt->execute([':n' => $nome]);
        if ($stmt->fetch() !== false) {
            return ['ok' => false, 'motivo' => 'Nome já cadastrado'];
        }
    } catch (PDOException $e) {
        app_log('[sys_clube::csv_validar] ' . $e->getMessage(), 'ERRO');
        return ['ok' => false, 'motivo' => 'Erro ao verificar nome'];
    }

    // Email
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
    if (getClubeByEmail($email) !== false || getUsuarioByEmail($email) !== false) {
        return ['ok' => false, 'motivo' => 'Email já cadastrado'];
    }

    // Senha
    if ($senha === '') {
        return ['ok' => false, 'motivo' => 'Senha obrigatória'];
    }
    if (mb_strlen($senha) < 6) {
        return ['ok' => false, 'motivo' => 'Senha < 6 caracteres'];
    }

    // CNPJ (opcional, único)
    if ($cnpj !== '') {
        if (mb_strlen($cnpj) > 18) {
            return ['ok' => false, 'motivo' => 'CNPJ > 18 caracteres'];
        }
        if (isset($seenCnpjs[$cnpj])) {
            return ['ok' => false, 'motivo' => 'CNPJ duplicado no CSV'];
        }
        if (getClubeByCnpj($cnpj) !== false) {
            return ['ok' => false, 'motivo' => 'CNPJ já cadastrado'];
        }
    }

    // Curto (opcional, único)
    if ($curto !== '') {
        if (mb_strlen($curto) > 10) {
            return ['ok' => false, 'motivo' => 'Sigla > 10 caracteres'];
        }
        $curtoLower = mb_strtolower($curto);
        if (isset($seenCurtos[$curtoLower])) {
            return ['ok' => false, 'motivo' => 'Sigla duplicada no CSV'];
        }
        if (getClubeByCurto($curto) !== false) {
            return ['ok' => false, 'motivo' => 'Sigla já cadastrada'];
        }
    }

    // dtFundacao
    if ($dtFundacao !== '') {
        $d = DateTime::createFromFormat('Y-m-d', $dtFundacao);
        if ($d === false || $d->format('Y-m-d') !== $dtFundacao) {
            return ['ok' => false, 'motivo' => 'Data de fundação inválida'];
        }
        if ($d > new DateTime('today')) {
            return ['ok' => false, 'motivo' => 'Data de fundação futura'];
        }
    }

    // Regularidade
    if ($regularidade !== '' && !in_array($regularidade, ['Ativo', 'Inativo', 'Pendente'], true)) {
        return ['ok' => false, 'motivo' => 'Regularidade inválida'];
    }

    // Marca vistos
    $seenEmails[$emailLower]  = true;
    $seenNomes[$nomeLower]    = true;
    if ($cnpj  !== '') $seenCnpjs[$cnpj] = true;
    if ($curto !== '') $seenCurtos[mb_strtolower($curto)] = true;

    $dados = [
        'nome'         => $nome,
        'email'        => $email,
        'cnpj'         => $cnpj !== '' ? $cnpj : null,
        'curto'        => $curto !== '' ? $curto : null,
        'dtFundacao'   => $dtFundacao !== '' ? $dtFundacao : date('Y-m-d'),
        'regularidade' => $regularidade !== '' ? $regularidade : 'Pendente',
    ];

    return ['ok' => true, 'dados' => $dados, 'senha' => $senha];
}

// =========================================================================
// POST handlers
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /adm/adm_clube.php', true, 303);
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
            $parsed = _sys_clubes_csv_ler($_FILES['csv_file']['tmp_name']);
            if ($parsed === false) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível ler o CSV. Verifique se tem cabeçalho com "nome" e "email".'];
            } elseif (count($parsed['rows']) > 5000) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'CSV com mais de 5000 linhas. Divida em partes menores.'];
            } else {
                $valid      = [];
                $invalid    = [];
                $seenEmails = [];
                $seenNomes  = [];
                $seenCnpjs  = [];
                $seenCurtos = [];

                foreach ($parsed['rows'] as $row) {
                    $linha  = $row['linha'];
                    $fields = $row['fields'];

                    $res = _sys_clubes_csv_validar(
                        $fields, $parsed['header_map'],
                        $seenEmails, $seenNomes, $seenCnpjs, $seenCurtos
                    );

                    if ($res['ok']) {
                        $valid[] = [
                            'linha' => $linha,
                            'dados' => $res['dados'],
                            'senha' => $res['senha'],
                        ];
                    } else {
                        $invalid[] = [
                            'linha'  => $linha,
                            'nome'   => _sys_clubes_csv_get($fields, $parsed['header_map'], 'nome'),
                            'email'  => _sys_clubes_csv_get($fields, $parsed['header_map'], 'email'),
                            'motivo' => $res['motivo'],
                        ];
                    }
                }

                $_SESSION['csv_preview_clube'] = [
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
        header('Location: /adm/adm_clube.php', true, 303);
        exit;
    }

    // -------- Confirmar CSV --------
    if ($action === 'confirm_csv') {
        $preview = $_SESSION['csv_preview_clube'] ?? null;
        if ($preview === null || empty($preview['valid'])) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Nada para confirmar (sessão expirada ou lista vazia).'];
            unset($_SESSION['csv_preview_clube']);
            header('Location: /adm/adm_clube.php', true, 303);
            exit;
        }

        $okCount     = 0;
        $failCount   = 0;
        $failReasons = [];

        foreach ($preview['valid'] as $item) {
            $dados = $item['dados'];
            $senha = $item['senha'] ?? '';

            $id = gravaClube($dados);
            if ($id === false) {
                $failCount++;
                $failReasons[] = 'Linha ' . $item['linha'] . ' (' . ($dados['nome'] ?? '?') . ')';
                continue;
            }

            if (!setSenhaClube((int) $id, $senha)) {
                apagaClube((int) $id);
                $failCount++;
                $failReasons[] = 'Linha ' . $item['linha'] . ' (falha ao definir senha)';
                continue;
            }

            $okCount++;
        }

        unset($_SESSION['csv_preview_clube']);

        if ($failCount === 0) {
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "$okCount clube(s) incluído(s) com sucesso."];
        } else {
            $detalhe = count($failReasons) > 5
                ? implode(', ', array_slice($failReasons, 0, 5)) . '...'
                : implode(', ', $failReasons);
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => "$okCount incluído(s), $failCount falha(s): $detalhe"];
        }
        @gravaLog(usuario_id(), null, 'CSV_CLB', "Importou $okCount clube(s) via CSV");
        header('Location: /adm/adm_clube.php', true, 303);
        exit;
    }

    // -------- Cancelar CSV --------
    if ($action === 'cancel_csv') {
        unset($_SESSION['csv_preview_clube']);
        $_SESSION['flash'] = ['tipo' => 'info', 'texto' => 'Importação cancelada.'];
        header('Location: /adm/adm_clube.php', true, 303);
        exit;
    }

    // -------- Apagar clube --------
    if ($action === 'delete') {
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } else {
            if (apagaClube($id)) {
                @gravaLog(usuario_id(), null, 'DEL_CLB', "Removeu clube ID $id");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Clube ID $id removido."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível remover o clube ID $id."];
            }
        }
        header('Location: /adm/adm_clube.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /adm/adm_clube.php', true, 303);
    exit;
}

// =========================================================================
// GET: filtro (só nome), flash, preview
// =========================================================================
$fNome = isset($_GET['nome']) ? trim($_GET['nome']) : '';

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$csvPreview = $_SESSION['csv_preview_clube'] ?? null;

$clubes = listaClube($fNome !== '' ? $fNome : null);

// =========================================================================
// Render
// =========================================================================
$pageTitle = 'Clubes — Sistema — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<style>
.badge { display:inline-block; padding:2px 7px; border-radius:10px; font-size:.72rem; font-weight:600; margin:1px 3px 1px 0; white-space:nowrap; }
.badge-default { background:#e5e7eb; color:#374151; }
.badge-info    { background:#dbeafe; color:#1e40af; }
.badge-warn    { background:#fef3c7; color:#92400e; }

.logo-thumb {
    width: 44px;
    height: 44px;
    object-fit: contain;
    border: 1px solid #e2e5ea;
    border-radius: 4px;
    background: #fff;
    vertical-align: middle;
}
.logo-thumb-empty {
    width: 44px;
    height: 44px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 1px dashed #cbd5e1;
    border-radius: 4px;
    background: #f8fafc;
    color: #94a3b8;
    font-size: .62rem;
    text-align: center;
    line-height: 1.1;
    vertical-align: middle;
}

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
            <h1 style="margin-bottom:4px;">Clubes</h1>
            <p class="muted" style="margin:0;">Administração de clubes do sistema (Master).</p>
        </div>
        <div style="display:flex; gap:8px;">
            <a href="/adm/adm_municipio.php" class="btn btn-secondary btn-sm">📍 Municípios</a>
            <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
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
        <a href="/adm/adm_clube.php?download_template=1" class="btn btn-secondary btn-sm">
            ⬇️ Baixar modelo CSV
        </a>
        <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">
            ← Voltar ao painel Master
        </a>
    </div>
    <p class="muted" style="font-size:.8rem; margin-top:8px;">
        CSV separado por ponto e vírgula (<code>;</code>), com cabeçalho na primeira linha.
        Colunas aceitas (ordem livre): <code>nome</code>, <code>email</code>, <code>cnpj</code>,
        <code>senha</code>, <code>curto</code>, <code>dtFundacao</code>, <code>regularidade</code>.
        Obrigatórios: <code>nome</code>, <code>email</code>, <code>senha</code>.
        Logo não é importável via CSV — cadastre após a criação.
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
                                    <th>Curto</th>
                                    <th>Regularidade</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($valid as $v): ?>
                                    <tr>
                                        <td><?= (int) $v['linha'] ?></td>
                                        <td><?= htmlspecialchars((string) ($v['dados']['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($v['dados']['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($v['dados']['curto'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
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
                    ✅ Confirmar e incluir <?= count($valid) ?> clube(s)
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
    <h2>Filtro</h2>
    <form method="get" action="/adm/adm_clube.php" style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end;">
        <div style="flex:1; min-width:220px;">
            <label for="f-nome" style="display:block; font-size:.82rem; margin-bottom:4px;">Nome</label>
            <input type="text" id="f-nome" name="nome"
                   value="<?= htmlspecialchars($fNome, ENT_QUOTES, 'UTF-8') ?>"
                   placeholder="Buscar por nome...">
        </div>
        <div>
            <button type="submit" class="btn">Filtrar</button>
            <a href="/adm/adm_clube.php" class="btn btn-secondary">Limpar</a>
        </div>
    </form>
</section>

<section class="card">
    <h2>Clubes cadastrados</h2>

    <?php if ($clubes === false): ?>
        <div class="alert alert-danger">Erro ao carregar a lista. Verifique /log/app.log.</div>
    <?php elseif (empty($clubes)): ?>
        <p class="muted">
            Nenhum clube encontrado<?= ($fNome !== '') ? ' com o filtro atual.' : '.' ?>
        </p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th style="width:60px;">Logo</th>
                    <th>Nome curto</th>
                    <th>Nome completo</th>
                    <th>Regularidade</th>
                    <th style="text-align:right;">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($clubes as $c): ?>
                    <?php
                    $curtoDisplay = !empty($c['curto']) ? $c['curto'] : '—';
                    $regRaw       = (string) ($c['regularidade'] ?? '');
                    $regDisplay   = $regRaw !== '' ? $regRaw : '—';
                    $regClass     = 'badge-default';
                    if ($regRaw === 'Ativo')   $regClass = 'badge-info';
                    if ($regRaw === 'Pendente') $regClass = 'badge-warn';
                    ?>
                    <tr>
                        <td>
                            <?php if (!empty($c['logo'])): ?>
                                <img src="<?= htmlspecialchars($c['logo'], ENT_QUOTES, 'UTF-8') ?>"
                                     alt="Logo de <?= htmlspecialchars((string) $c['nome'], ENT_QUOTES, 'UTF-8') ?>"
                                     class="logo-thumb">
                            <?php else: ?>
                                <span class="logo-thumb-empty">sem<br>logo</span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($curtoDisplay, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($c['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <span class="badge <?= $regClass ?>">
                                <?= htmlspecialchars($regDisplay, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
                            <a href="/adm/adm_clube_edit.php?id=<?= (int) $c['ID'] ?>" class="btn btn-sm btn-secondary">Editar</a>
                            <form method="post" style="display:inline;"
                                  onsubmit="return confirm('Apagar o clube ID <?= (int) $c['ID'] ?> (<?= htmlspecialchars((string) $c['nome'], ENT_QUOTES, 'UTF-8') ?>)?\n\nUsuários vinculados serão desvinculados (idClube = NULL).\nDocumentos, logs e pagamentos serão ajustados conforme as regras de FK.\n\nEsta ação não pode ser desfeita.');">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $c['ID'] ?>">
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
