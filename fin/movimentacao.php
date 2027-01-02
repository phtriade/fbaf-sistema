<?php
// =========================================================================
// /fin/movimentacao.php — Movimentação financeira
//
// CSV: idClass;dt;valor;descricao
//   - idClass   = ID em fin_classificacao (deve existir)
//   - dt        = aceita YYYY-MM-DD ou DD/MM/YYYY
//   - valor     = 1000.00 | 1000,00 | 1.000,00
//   - descricao = opcional (até 200 chars)
//
// CSS do módulo: /lay/layout_fin.css (auto-loaded)
// JS do módulo:  /lay/layout_fin.js  (finMovAbrirNovo / finMovAbrirEditar / finMovAbrirCsv)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_movimento.php';
require_once __DIR__ . '/fn_categoria.php';
require_once __DIR__ . '/../sys/fn_log.php';

fin_exigir('movimentacao', 'ver');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$podeEditar    = fin_pode('movimentacao', 'editar');
$podeContestar = (fin_opcao_dir_atual() === 'Conselho');

// =========================================================================
// Helpers CSV
// =========================================================================

function _fin_csv_ler(string $arquivo): array|false
{
    if (!is_file($arquivo) || !is_readable($arquivo)) return false;
    $content = file_get_contents($arquivo);
    if ($content === false) return false;
    if (substr($content, 0, 3) === "\xEF\xBB\xBF") $content = substr($content, 3);
    if (!mb_check_encoding($content, 'UTF-8')) $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    $lines   = explode("\n", $content);

    $header = null; $headerMap = []; $rows = [];
    foreach ($lines as $i => $line) {
        $lineNum = $i + 1;
        if (trim($line) === '') continue;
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
    if ($header === null) return false;

    foreach (['idclass', 'dt', 'valor'] as $obrig) {
        if (!isset($headerMap[$obrig])) return false;
    }

    return ['rows' => $rows, 'header_map' => $headerMap];
}

function _fin_csv_get(array $fields, array $headerMap, string $col): string
{
    $key = strtolower($col);
    if (!isset($headerMap[$key])) return '';
    $idx = $headerMap[$key];
    return isset($fields[$idx]) ? trim((string) $fields[$idx]) : '';
}

function _fin_csv_data(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') return null;
    foreach (['Y-m-d', 'd/m/Y'] as $fmt) {
        $d = DateTime::createFromFormat($fmt, $raw);
        if ($d !== false && $d->format($fmt) === $raw) return $d->format('Y-m-d');
    }
    return null;
}

function _fin_csv_valor(string $raw): ?float
{
    $raw = trim($raw);
    if ($raw === '') return null;
    $raw = preg_replace('/[^\d,.\-]/', '', $raw);
    if ($raw === '' || $raw === '-') return null;
    if (strpos($raw, ',') !== false && strpos($raw, '.') !== false) {
        $raw = str_replace('.', '', $raw);
        $raw = str_replace(',', '.', $raw);
    } elseif (strpos($raw, ',') !== false) {
        $raw = str_replace(',', '.', $raw);
    }
    if (!is_numeric($raw)) return null;
    return (float) $raw;
}

function _fin_csv_validar(array $fields, array $headerMap): array
{
    $idClassRaw = _fin_csv_get($fields, $headerMap, 'idClass');
    $dtRaw      = _fin_csv_get($fields, $headerMap, 'dt');
    $valorRaw   = _fin_csv_get($fields, $headerMap, 'valor');
    $descricao  = _fin_csv_get($fields, $headerMap, 'descricao');

    if ($idClassRaw === '' || !ctype_digit($idClassRaw)) {
        return ['ok' => false, 'motivo' => 'idClass inválido (deve ser numérico)'];
    }
    $idClass = (int) $idClassRaw;
    if (getCategoria($idClass) === false) {
        return ['ok' => false, 'motivo' => "idClass $idClass não existe em fin_classificacao"];
    }

    $dt = _fin_csv_data($dtRaw);
    if ($dt === null) {
        return ['ok' => false, 'motivo' => 'Data inválida (use YYYY-MM-DD ou DD/MM/YYYY)'];
    }

    $valor = _fin_csv_valor($valorRaw);
    if ($valor === null || $valor < 0) {
        return ['ok' => false, 'motivo' => 'Valor inválido (não negativo)'];
    }
    if ($valor > 9999999999.99) {
        return ['ok' => false, 'motivo' => 'Valor acima do limite'];
    }

    if (mb_strlen($descricao) > 200) {
        return ['ok' => false, 'motivo' => 'Descrição > 200 caracteres'];
    }

    return [
        'ok' => true,
        'dados' => [
            'idClass'   => $idClass,
            'dt'        => $dt,
            'valor'     => number_format($valor, 2, '.', ''),
            'descricao' => $descricao !== '' ? $descricao : null,
        ],
    ];
}

function _fin_url_atual(): string
{
    $qs = $_GET;
    return '/fin/movimentacao.php' . (!empty($qs) ? '?' . http_build_query($qs) : '');
}

function _fin_validar_mov(array $d): array
{
    $erros = [];
    $idClass = (int) ($d['idClass'] ?? 0);
    if ($idClass <= 0) {
        $erros[] = 'Classificação obrigatória.';
    } else {
        if (getCategoria($idClass) === false) {
            $erros[] = 'Classificação inválida.';
        }
    }
    if (empty($d['dt']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['dt'])) {
        $erros[] = 'Data inválida.';
    } else {
        $dt = DateTime::createFromFormat('Y-m-d', $d['dt']);
        if ($dt === false || $dt->format('Y-m-d') !== $d['dt']) {
            $erros[] = 'Data inválida.';
        }
    }
    $v = _fin_csv_valor((string) ($d['valor'] ?? ''));
    if ($v === null || $v < 0) {
        $erros[] = 'Valor inválido (não negativo).';
    } elseif ($v > 9999999999.99) {
        $erros[] = 'Valor acima do limite.';
    }
    if (mb_strlen((string) ($d['descricao'] ?? '')) > 200) {
        $erros[] = 'Descrição > 200 caracteres.';
    }
    return $erros;
}

// =========================================================================
// POST
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/movimentacao.php', true, 303);
        exit;
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'insert' && $podeEditar) {
        $dados = [
            'idClass'   => trim($_POST['idClass'] ?? ''),
            'dt'        => trim($_POST['dt'] ?? ''),
            'valor'     => trim($_POST['valor'] ?? ''),
            'descricao' => trim($_POST['descricao'] ?? ''),
        ];
        $erros = _fin_validar_mov($dados);
        if (!empty($erros)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
            $_SESSION['mov_dialog_open'] = 'insert';
            $_SESSION['mov_dialog_data'] = $dados;
        } else {
            $v = _fin_csv_valor($dados['valor']);
            $dados['valor'] = number_format($v, 2, '.', '');
            if ($dados['descricao'] === '') $dados['descricao'] = null;
            $id = gravaMovimento($dados);
            if ($id !== false) {
                @gravaLog(usuario_id(), null, 'MOV_INS', "Inseriu movimentação ID $id");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Movimentação incluída (ID $id)."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível incluir.'];
                $_SESSION['mov_dialog_open'] = 'insert';
                $_SESSION['mov_dialog_data'] = $dados;
            }
        }
        header('Location: ' . _fin_url_atual(), true, 303);
        exit;
    }

    if ($action === 'update' && $podeEditar) {
        $id = (int) ($_POST['id'] ?? 0);
        $dados = [
            'idClass'   => trim($_POST['idClass'] ?? ''),
            'dt'        => trim($_POST['dt'] ?? ''),
            'valor'     => trim($_POST['valor'] ?? ''),
            'descricao' => trim($_POST['descricao'] ?? ''),
        ];
        $erros = _fin_validar_mov($dados);
        if ($id <= 0) $erros[] = 'ID inválido.';
        if (!empty($erros)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
            $_SESSION['mov_dialog_open'] = 'update';
            $_SESSION['mov_dialog_data'] = $dados + ['id' => $id];
        } else {
            $v = _fin_csv_valor($dados['valor']);
            $dados['valor'] = number_format($v, 2, '.', '');
            if ($dados['descricao'] === '') $dados['descricao'] = null;
            if (atualizaMovimento($id, $dados)) {
                @gravaLog(usuario_id(), null, 'MOV_UPD', "Editou movimentação ID $id");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Movimentação ID $id atualizada."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível atualizar ID $id."];
                $_SESSION['mov_dialog_open'] = 'update';
                $_SESSION['mov_dialog_data'] = $dados + ['id' => $id];
            }
        }
        header('Location: ' . _fin_url_atual(), true, 303);
        exit;
    }

    if ($action === 'delete' && $podeEditar) {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } elseif (apagaMovimento($id)) {
            @gravaLog(usuario_id(), null, 'MOV_DEL', "Removeu movimentação ID $id");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Movimentação ID $id removida."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível remover ID $id."];
        }
        header('Location: ' . _fin_url_atual(), true, 303);
        exit;
    }

    if ($action === 'preview_csv' && $podeEditar) {
        if (empty($_FILES['csv_file']) || $_FILES['csv_file']['error'] === UPLOAD_ERR_NO_FILE) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Selecione um arquivo CSV.'];
        } elseif ($_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Erro no upload (código ' . $_FILES['csv_file']['error'] . ').'];
        } elseif ($_FILES['csv_file']['size'] > 10 * 1024 * 1024) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Arquivo > 10 MB.'];
        } else {
            $parsed = _fin_csv_ler($_FILES['csv_file']['tmp_name']);
            if ($parsed === false) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'CSV inválido. Cabeçalho obrigatório: "idClass", "dt", "valor". Opcional: "descricao".'];
            } elseif (count($parsed['rows']) > 5000) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'CSV com mais de 5000 linhas. Divida em partes.'];
            } else {
                $valid = []; $invalid = [];
                foreach ($parsed['rows'] as $row) {
                    $res = _fin_csv_validar($row['fields'], $parsed['header_map']);
                    if ($res['ok']) {
                        $valid[] = [
                            'linha' => $row['linha'],
                            'dados' => $res['dados'],
                        ];
                    } else {
                        $invalid[] = [
                            'linha'  => $row['linha'],
                            'idclass'=> _fin_csv_get($row['fields'], $parsed['header_map'], 'idClass'),
                            'dt'     => _fin_csv_get($row['fields'], $parsed['header_map'], 'dt'),
                            'valor'  => _fin_csv_get($row['fields'], $parsed['header_map'], 'valor'),
                            'desc'   => _fin_csv_get($row['fields'], $parsed['header_map'], 'descricao'),
                            'motivo' => $res['motivo'],
                        ];
                    }
                }
                $_SESSION['fin_csv_preview'] = [
                    'filename' => $_FILES['csv_file']['name'] ?? 'arquivo.csv',
                    'valid'    => $valid,
                    'invalid'  => $invalid,
                ];
                $_SESSION['flash'] = [
                    'tipo'  => 'success',
                    'texto' => sprintf('%d linha(s) válida(s), %d com problema.', count($valid), count($invalid)),
                ];
            }
        }
        header('Location: /fin/movimentacao.php', true, 303);
        exit;
    }

    if ($action === 'confirm_csv' && $podeEditar) {
        $preview = $_SESSION['fin_csv_preview'] ?? null;
        if ($preview === null || empty($preview['valid'])) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Nada para confirmar.'];
            unset($_SESSION['fin_csv_preview']);
            header('Location: /fin/movimentacao.php', true, 303);
            exit;
        }

        $okCount = 0; $failCount = 0;
        try {
            $pdo = db();
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                'INSERT INTO fin_movimento (idClass, dt, valor, descricao)
                 VALUES (:idClass, :dt, :valor, :descricao)'
            );
            foreach ($preview['valid'] as $row) {
                $d = $row['dados'];
                try {
                    $stmt->execute([
                        ':idClass'   => $d['idClass'],
                        ':dt'        => $d['dt'],
                        ':valor'     => $d['valor'],
                        ':descricao' => $d['descricao'],
                    ]);
                    $okCount++;
                } catch (PDOException $e) {
                    $failCount++;
                    app_log('[movimentacao::confirm_csv] Linha ' . $row['linha'] . ': ' . $e->getMessage(), 'ERRO');
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            app_log('[movimentacao::confirm_csv] ' . $e->getMessage(), 'ERRO');
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Erro ao importar CSV.'];
            unset($_SESSION['fin_csv_preview']);
            header('Location: /fin/movimentacao.php', true, 303);
            exit;
        }

        unset($_SESSION['fin_csv_preview']);
        $msg = "$okCount movimentação(ões) incluída(s).";
        if ($failCount > 0) $msg .= " $failCount falha(s) — verifique /log/app.log.";
        $_SESSION['flash'] = ['tipo' => $failCount > 0 ? 'warning' : 'success', 'texto' => $msg];
        @gravaLog(usuario_id(), null, 'MOV_CSV', "Importou $okCount movimentações via CSV");
        header('Location: /fin/movimentacao.php', true, 303);
        exit;
    }

    if ($action === 'cancel_csv' && $podeEditar) {
        unset($_SESSION['fin_csv_preview']);
        $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Importação cancelada.'];
        header('Location: /fin/movimentacao.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/movimentacao.php', true, 303);
    exit;
}

// =========================================================================
// GET: filtros
// =========================================================================
$fAno     = $_GET['ano']     ?? (string) date('Y');
$fMes     = $_GET['mes']     ?? 'all';
$fNome    = $_GET['nome']    ?? '';
$fSentido = $_GET['sentido'] ?? 'todos';
$fItem    = $_GET['item']    ?? 'todos';

$fAnoInt = ctype_digit((string) $fAno) ? (int) $fAno : (int) date('Y');
if ($fAnoInt < 2000 || $fAnoInt > 2100) $fAnoInt = (int) date('Y');

$fMesInt = null;
if ($fMes !== 'all' && ctype_digit((string) $fMes)) {
    $m = (int) $fMes;
    if ($m >= 1 && $m <= 12) $fMesInt = $m;
}
$fSentidoReal = in_array($fSentido, ['entrada', 'despesa'], true) ? $fSentido : null;
$fItemReal    = ($fItem !== '' && $fItem !== 'todos') ? $fItem : null;
$fNomeReal    = trim($fNome) !== '' ? trim($fNome) : null;

$lista = listaMovimento($fAnoInt, $fMesInt, $fNomeReal, $fSentidoReal, $fItemReal);
$total = listaMovimentoTotal($fAnoInt, $fMesInt, $fNomeReal, $fSentidoReal, $fItemReal);

$anos       = anosMovimentoDisponiveis();
$itens      = itensMovimentoDisponiveis();
$categorias = listaCategoriaParaCombo() ?: [];

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$csvPreview = $_SESSION['fin_csv_preview'] ?? null;

$dialogOpen = $_SESSION['mov_dialog_open'] ?? null;
$dialogData = $_SESSION['mov_dialog_data'] ?? [];
unset($_SESSION['mov_dialog_open'], $_SESSION['mov_dialog_data']);

$totalClass = 'fin-total-0';
if ($total > 0)     $totalClass = 'fin-total-pos';
elseif ($total < 0) $totalClass = 'fin-total-neg';
$totalDisplay = ($total < 0 ? '-R$ ' : 'R$ ') . number_format(abs($total), 2, ',', '.');

$meses = ['1'=>'Janeiro','2'=>'Fevereiro','3'=>'Março','4'=>'Abril','5'=>'Maio','6'=>'Junho',
          '7'=>'Julho','8'=>'Agosto','9'=>'Setembro','10'=>'Outubro','11'=>'Novembro','12'=>'Dezembro'];

$catPorSentido = ['entrada' => [], 'despesa' => []];
foreach ($categorias as $c) {
    $s = $c['sentido'] ?? '';
    if ($s === 'entrada' || $s === 'despesa') {
        $catPorSentido[$s][] = $c;
    }
}

// Estado do dialog (usado para pré-preencher inputs e auto-abrir via layout.js)
$dialogAutoOpen = !empty($dialogOpen);
$dialogAction   = $dialogOpen === 'update' ? 'update' : 'insert';
$dialogId       = (int) ($dialogData['id'] ?? 0);
$dialogTitle    = $dialogOpen === 'update'
    ? 'Editar movimentação #' . $dialogId
    : 'Incluir movimentação';
$dIdClass   = (int) ($dialogData['idClass'] ?? 0);
$dDt        = (string) ($dialogData['dt'] ?? '');
$dValor     = (string) ($dialogData['valor'] ?? '');
$dDescricao = (string) ($dialogData['descricao'] ?? '');

// =========================================================================
// Render
// =========================================================================
$pageTitle = 'Movimentação — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
require_once __DIR__ . '/../lay/topo_federacao.php';
fed_topo('financas', '/fin/movimentacao.php', '/fin/financas.php');
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<?php if ($podeEditar): ?>
<section class="card">
        <div class="u-flex u-gap-10 u-flex-wrap">
            <button type="button" class="btn" onclick="finMovAbrirNovo()">➕ Incluir Movimentação</button>
            <button type="button" class="btn btn-secondary" onclick="finMovAbrirCsv()">📤 Subir .csv</button>
            <a href="/fin/conferencia.php" class="btn btn-secondary">🔎 Conferência</a>
            <a href="/fin/categoria.php" class="btn btn-secondary">🏷 Gerir Categorias</a>
        </div>
</section>
<?php endif; ?>

<?php if ($csvPreview !== null): ?>
    <?php $v = $csvPreview['valid'] ?? []; $i = $csvPreview['invalid'] ?? []; ?>
    <section class="card">
        <h2 class="u-mt-0">Pré-visualização do CSV</h2>
        <p class="muted">
            Arquivo: <strong><?= htmlspecialchars((string) ($csvPreview['filename'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong> —
            nada foi gravado ainda.
        </p>

        <div class="csv-preview-wrap">
            <div class="csv-preview-box valid">
                <header>✅ <?= count($v) ?> linha(s) válida(s)</header>
                <div class="csv-preview-scroll">
                    <?php if (empty($v)): ?>
                        <p class="muted u-p-12">Nenhuma linha válida.</p>
                    <?php else: ?>
                        <table class="csv-preview-table">
                            <thead>
                                <tr><th>#</th><th>idClass</th><th>Data</th><th>Valor</th><th>Descrição</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($v as $r): ?>
                                    <tr>
                                        <td><?= (int) $r['linha'] ?></td>
                                        <td><?= (int) $r['dados']['idClass'] ?></td>
                                        <td><?= htmlspecialchars((string) $r['dados']['dt'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td>R$ <?= htmlspecialchars(number_format((float) $r['dados']['valor'], 2, ',', '.'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['dados']['descricao'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>

            <div class="csv-preview-box invalid">
                <header>❌ <?= count($i) ?> linha(s) com problema</header>
                <div class="csv-preview-scroll">
                    <?php if (empty($i)): ?>
                        <p class="muted u-p-12">Nenhuma linha com problema. 🎉</p>
                    <?php else: ?>
                        <table class="csv-preview-table">
                            <thead>
                                <tr><th>#</th><th>idClass</th><th>Data</th><th>Descrição</th><th>Motivo</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($i as $r): ?>
                                    <tr>
                                        <td><?= (int) $r['linha'] ?></td>
                                        <td><?= htmlspecialchars((string) ($r['idclass'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['dt'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['desc'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['motivo'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="u-flex u-gap-10 u-flex-wrap u-mt-16">
            <form method="post" class="u-inline">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="confirm_csv">
                <button type="submit" class="btn" <?= empty($v) ? 'disabled' : '' ?>>
                    ✅ Confirmar e incluir <?= count($v) ?> linha(s)
                </button>
            </form>
            <form method="post" class="u-inline">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="cancel_csv">
                <button type="submit" class="btn btn-secondary">Cancelar</button>
            </form>
        </div>
    </section>
<?php endif; ?>

<section class="card">
    <h2 class="u-mt-0">Filtros</h2>

    <form method="get" action="/fin/movimentacao.php">
        <div class="fin-filtros-campos">
            <div class="form-field">
                <label for="f-ano">Ano</label>
                <select id="f-ano" name="ano">
                    <?php foreach ($anos as $a): ?>
                        <option value="<?= $a ?>" <?= $a === $fAnoInt ? 'selected' : '' ?>><?= $a ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label for="f-mes">Mês</label>
                <select id="f-mes" name="mes">
                    <option value="all" <?= $fMes === 'all' ? 'selected' : '' ?>>Todos</option>
                    <?php foreach ($meses as $num => $nome): ?>
                        <option value="<?= $num ?>" <?= ($fMesInt === (int)$num) ? 'selected' : '' ?>><?= $nome ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label for="f-nome">Nome</label>
                <input type="text" id="f-nome" name="nome"
                       value="<?= htmlspecialchars($fNome, ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="Buscar em descrição/item...">
            </div>

            <div class="form-field">
                <label for="f-sentido">Sentido</label>
                <select id="f-sentido" name="sentido">
                    <option value="todos"   <?= $fSentido === 'todos'   ? 'selected' : '' ?>>Todas</option>
                    <option value="entrada" <?= $fSentido === 'entrada' ? 'selected' : '' ?>>Entrada</option>
                    <option value="despesa" <?= $fSentido === 'despesa' ? 'selected' : '' ?>>Despesa</option>
                </select>
            </div>

            <div class="form-field">
                <label for="f-item">Item</label>
                <select id="f-item" name="item">
                    <option value="todos" <?= $fItem === 'todos' ? 'selected' : '' ?>>Todos</option>
                    <?php foreach ($itens as $it): ?>
                        <option value="<?= htmlspecialchars($it, ENT_QUOTES, 'UTF-8') ?>"
                                <?= $fItem === $it ? 'selected' : '' ?>>
                            <?= htmlspecialchars($it, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="fin-filtros-acoes">
            <button type="submit" class="btn">Filtrar</button>
            <a href="/fin/movimentacao.php" class="btn btn-secondary">Limpar</a>
        </div>
    </form>
</section>

<section class="card">
    <div class="fin-total-bar">
        <div>
            <div class="fin-total-label">Saldo do filtro (entradas − despesas)</div>
            <div class="fin-total-value <?= $totalClass ?>"><?= htmlspecialchars($totalDisplay, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <div class="muted u-fs-md">
            <?= is_array($lista) ? count($lista) : 0 ?> lançamento(s)
        </div>
    </div>

    <?php if ($lista === false): ?>
        <div class="alert alert-danger">Erro ao carregar a lista. Verifique /log/app.log.</div>
    <?php elseif (empty($lista)): ?>
        <p class="muted">Nenhuma movimentação encontrada para os filtros atuais.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Data</th>
                    <th>Descrição</th>
                    <th>Item</th>
                    <th>Sentido</th>
                    <th class="u-text-right">Valor</th>
                    <th class="u-text-right">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lista as $m): ?>
                    <?php
                    $dtBr = date('d/m/Y', strtotime((string) $m['dt']));
                    $sent = (string) $m['sentido'];
                    $sentClass = $sent === 'entrada' ? 'fin-badge-entrada' : 'fin-badge-despesa';
                    $valorNum = (float) $m['valor'];
                    $valorDisplay = ($sent === 'despesa' ? '-R$ ' : 'R$ ') . number_format($valorNum, 2, ',', '.');
                    $valorClass = $sent === 'entrada' ? 'fin-valor-pos' : 'fin-valor-neg';
                    ?>
                    <tr>
                        <td class="u-nowrap"><?= htmlspecialchars($dtBr, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($m['descricao'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($m['item'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <span class="lay-badge <?= $sentClass ?>">
                                <?= htmlspecialchars(ucfirst($sent), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td class="u-text-right u-nowrap <?= $valorClass ?>">
                            <?= htmlspecialchars($valorDisplay, ENT_QUOTES, 'UTF-8') ?>
                        </td>
                        <td class="u-text-right u-nowrap">
                            <div class="fin-acoes-btns">
                                <?php if ($podeContestar): ?>
                                    <a href="/fin/contestacao.php?movimento=<?= (int) $m['ID'] ?>"
                                       class="fin-btn-icon warn"
                                       title="Contestar esta movimentação">⚠ Contestar</a>
                                <?php endif; ?>
                                <?php if ($podeEditar): ?>
                                    <button type="button" class="fin-btn-icon"
                                            data-id="<?= (int) $m['ID'] ?>"
                                            data-idclass="<?= (int) $m['idClass'] ?>"
                                            data-dt="<?= htmlspecialchars((string) $m['dt'], ENT_QUOTES, 'UTF-8') ?>"
                                            data-valor="<?= htmlspecialchars(number_format($valorNum, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-descricao="<?= htmlspecialchars((string) ($m['descricao'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            onclick="finMovAbrirEditar(this)">✏ Editar</button>
                                    <?php
                                    $msgDel = 'Apagar a movimentação ID ' . (int) $m['ID'] . "?\n\nEsta ação não pode ser desfeita.";
                                    ?>
                                    <form method="post" class="u-inline"
                                          data-confirm="<?= htmlspecialchars($msgDel, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $m['ID'] ?>">
                                        <button type="submit" class="fin-btn-icon danger">🗑 Apagar</button>
                                    </form>
                                <?php endif; ?>
                                <?php if (!$podeContestar && !$podeEditar): ?>
                                    <span class="muted u-fs-xs">—</span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php if ($podeEditar): ?>
<dialog id="dialog-mov" class="lay-dialogo"<?= $dialogAutoOpen ? ' data-auto-open="1"' : '' ?>>
    <form method="post" id="form-mov">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" id="form-mov-action" value="<?= htmlspecialchars($dialogAction, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="id" id="form-mov-id" value="<?= $dialogId ?>">

        <h2 id="form-mov-title"><?= htmlspecialchars($dialogTitle, ENT_QUOTES, 'UTF-8') ?></h2>

        <div class="form-field">
            <label for="mov-idClass">Classificação *</label>
            <select id="mov-idClass" name="idClass" required>
                <option value="">— Selecione —</option>
                <optgroup label="Entradas">
                    <?php foreach ($catPorSentido['entrada'] as $c): ?>
                        <option value="<?= (int) $c['ID'] ?>"<?= $dIdClass === (int) $c['ID'] ? ' selected' : '' ?>>
                            [<?= (int) $c['ID'] ?>] <?= htmlspecialchars($c['item'], ENT_QUOTES, 'UTF-8') ?><?= !empty($c['categoria']) ? ' — ' . htmlspecialchars($c['categoria'], ENT_QUOTES, 'UTF-8') : '' ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
                <optgroup label="Despesas">
                    <?php foreach ($catPorSentido['despesa'] as $c): ?>
                        <option value="<?= (int) $c['ID'] ?>"<?= $dIdClass === (int) $c['ID'] ? ' selected' : '' ?>>
                            [<?= (int) $c['ID'] ?>] <?= htmlspecialchars($c['item'], ENT_QUOTES, 'UTF-8') ?><?= !empty($c['categoria']) ? ' — ' . htmlspecialchars($c['categoria'], ENT_QUOTES, 'UTF-8') : '' ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            </select>
            <p class="muted u-fs-xs u-mt-4 u-mb-0">
                Faltando classificação? Use <a href="/fin/categoria.php">Gerir Categorias</a>.
            </p>
        </div>

        <div class="c-form-grid c-form-grid--2 c-form-grid--gap-10">
            <div class="form-field">
                <label for="mov-dt">Data *</label>
                <input type="date" id="mov-dt" name="dt" required value="<?= htmlspecialchars($dDt, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-field">
                <label for="mov-valor">Valor (R$) *</label>
                <input type="text" id="mov-valor" name="valor" required inputmode="decimal"
                       placeholder="0,00" value="<?= htmlspecialchars($dValor, ENT_QUOTES, 'UTF-8') ?>">
            </div>
        </div>

        <div class="form-field">
            <label for="mov-descricao">Descrição</label>
            <input type="text" id="mov-descricao" name="descricao" maxlength="200"
                   placeholder="Ex.: Anuidade 2024 — João da Silva"
                   value="<?= htmlspecialchars($dDescricao, ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-mov">Cancelar</button>
            <button type="submit" class="btn">Salvar</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php if ($podeEditar): ?>
<dialog id="dialog-csv" class="lay-dialogo">
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="preview_csv">

        <h2>Subir CSV de movimentações</h2>
        <p class="muted u-fs-md">
            Arquivo separado por <code>;</code>, com cabeçalho na primeira linha:
            <code>idClass;dt;valor;descricao</code>.
            <br>• <code>idClass</code> = ID numérico da classificação em <a href="/fin/categoria.php">Gerir Categorias</a>.<br>
            • <code>dt</code> aceita <code>YYYY-MM-DD</code> ou <code>DD/MM/YYYY</code>.<br>
            • <code>valor</code> aceita <code>1000.00</code>, <code>1000,00</code> ou <code>1.000,00</code>.<br>
            • <code>descricao</code> é opcional (até 200 caracteres).
        </p>

        <div class="form-field">
            <label for="csv-file">Arquivo CSV</label>
            <input type="file" id="csv-file" name="csv_file" accept=".csv,text/csv" required>
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-csv">Cancelar</button>
            <button type="submit" class="btn">Enviar</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php
require_once __DIR__ . '/../lay/rodape.php';