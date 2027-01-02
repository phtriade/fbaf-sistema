<?php
// =========================================================================
// /fin/patrimonio.php — Patrimônio (tabela fin_patrimonio)
//
// Acesso: Conselho ou Financa (fin_exigir('patrimonio','ver'))
//
// Sub-menu:
//   - Incluir Patrimônio (dialog) — categoria, tipo, modo, unit, nome,
//     responsável, dtIni, qtdIni, valorIni; situacao='Ativo' fixo
//   - Subir .csv           — importação em massa com preview
//   - Depreciação          → /fin/fin_pat_depre.php
//   - Auditoria            → /fin/fin_pat_auditoria.php
//
// Filtros: nome, categoria, situação
//
// Lista em 3 blocos:
//   1) Ativos    — categoria | nome | responsável | modo | qtd atual + unit | valor total atual | editar | excluir
//   2) Avariados — mesmas colunas
//   3) Outros    — Inativo/Baixado/Perdido/Sem Estoque → categoria | nome | dt última depreciação
//
// qtd atual = qtdIni − Σ(dpQtd)
// valor total atual = (qtdIni × valorIni) − Σ(dpValor)
//
// Limite do campo nome: 150 (espelha fin_patrimonio.nome VARCHAR(150))
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_patrimonio.php';
require_once __DIR__ . '/../sys/fn_log.php';

fin_exigir('patrimonio', 'ver');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$podeEditar = fin_pode('patrimonio', 'editar');

// Limite do campo nome (espelha o varchar(150) no banco)
const PAT_NOME_MAX = 150;

// =========================================================================
// Helpers
// =========================================================================

function _pat_num(string $v): ?float
{
    $v = trim($v);
    if ($v === '') return 0.0;
    $v = preg_replace('/[^\d,.\-]/', '', $v);
    if ($v === '' || $v === '-') return 0.0;
    if (strpos($v, ',') !== false && strpos($v, '.') !== false) {
        $v = str_replace('.', '', $v);
        $v = str_replace(',', '.', $v);
    } elseif (strpos($v, ',') !== false) {
        $v = str_replace(',', '.', $v);
    }
    if (!is_numeric($v)) return null;
    $f = (float) $v;
    if ($f < 0) return null;
    return round($f, 2);
}

function _pat_tipoNorm(string $t): string
{
    $t = strtolower(trim($t));
    if ($t === 'consumo') return 'consumo';
    if ($t === 'duravel' || $t === 'durável') return 'duravel';
    return '';
}

function _pat_modoNorm(string $m): string
{
    $m = strtolower(trim($m));
    if ($m === 'doacao' || $m === 'doação') return 'doacao';
    if ($m === 'compra') return 'compra';
    return '';
}

function _pat_dataYmd(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') return null;
    foreach (['Y-m-d', 'd/m/Y'] as $fmt) {
        $d = DateTime::createFromFormat($fmt, $raw);
        if ($d !== false && $d->format($fmt) === $raw) return $d->format('Y-m-d');
    }
    return null;
}

function _pat_calcularAtual(array $pat, array $deps): array
{
    $qtdIni   = (int) ($pat['qtdIni'] ?? 0);
    $valorIni = (float) ($pat['valorIni'] ?? 0);
    $totalOriginal = $qtdIni * $valorIni;

    $somaDpQtd   = 0;
    $somaDpValor = 0.0;
    foreach ($deps as $d) {
        $somaDpQtd   += (int) ($d['dpQtd'] ?? 0);
        $somaDpValor += (float) ($d['dpValor'] ?? 0);
    }

    return [
        'qtdAtual'        => $qtdIni - $somaDpQtd,
        'valorTotalAtual' => round($totalOriginal - $somaDpValor, 2),
    ];
}

// =========================================================================
// CSV
// =========================================================================

function _pat_csv_ler(string $arquivo): array|false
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

    foreach (['nome', 'dtini'] as $obrig) {
        if (!isset($headerMap[$obrig])) return false;
    }
    return ['rows' => $rows, 'header_map' => $headerMap];
}

function _pat_csv_get(array $fields, array $headerMap, string $col): string
{
    $key = strtolower($col);
    if (!isset($headerMap[$key])) return '';
    $idx = $headerMap[$key];
    return isset($fields[$idx]) ? trim((string) $fields[$idx]) : '';
}

function _pat_csv_validar(array $fields, array $headerMap): array
{
    $nome       = _pat_csv_get($fields, $headerMap, 'nome');
    $categoria  = _pat_csv_get($fields, $headerMap, 'categoria');
    $tipoRaw    = _pat_csv_get($fields, $headerMap, 'tipo');
    $modoRaw    = _pat_csv_get($fields, $headerMap, 'modo');
    $unit       = _pat_csv_get($fields, $headerMap, 'unit');
    $idUsuarioR = _pat_csv_get($fields, $headerMap, 'idUsuario');
    $dtIniRaw   = _pat_csv_get($fields, $headerMap, 'dtIni');
    $qtdIniR    = _pat_csv_get($fields, $headerMap, 'qtdIni');
    $valorIniR  = _pat_csv_get($fields, $headerMap, 'valorIni');
    $situacao   = _pat_csv_get($fields, $headerMap, 'situacao');

    if ($nome === '') {
        return ['ok' => false, 'motivo' => 'Nome vazio'];
    }
    if (mb_strlen($nome) > PAT_NOME_MAX) {
        return ['ok' => false, 'motivo' => 'Nome > ' . PAT_NOME_MAX . ' caracteres'];
    }

    $tipo = _pat_tipoNorm($tipoRaw);
    if ($tipoRaw !== '' && $tipo === '') {
        return ['ok' => false, 'motivo' => "Tipo inválido: '$tipoRaw' (use consumo ou duravel)"];
    }

    $modo = _pat_modoNorm($modoRaw);
    if ($modoRaw !== '' && $modo === '') {
        return ['ok' => false, 'motivo' => "Modo inválido: '$modoRaw' (use compra ou doacao)"];
    }

    if ($unit !== '' && mb_strlen($unit) > 15) {
        return ['ok' => false, 'motivo' => 'Unit > 15 caracteres'];
    }

    $idUsuario = PATRIMONIO_RESPONSAVEL_FEDERACAO;
    if ($idUsuarioR !== '') {
        if (!ctype_digit($idUsuarioR)) {
            return ['ok' => false, 'motivo' => 'idUsuario não numérico'];
        }
        $idUsuario = (int) $idUsuarioR;
        try {
            $stmt = db()->prepare('SELECT ID FROM cad_usuario WHERE ID = :id LIMIT 1');
            $stmt->execute([':id' => $idUsuario]);
            if ($stmt->fetch() === false) {
                return ['ok' => false, 'motivo' => "Usuário $idUsuario não existe"];
            }
        } catch (PDOException $e) {
            app_log('[patrimonio::csv_validar] ' . $e->getMessage(), 'ERRO');
            return ['ok' => false, 'motivo' => 'Erro ao verificar usuário'];
        }
    }

    $dtIni = _pat_dataYmd($dtIniRaw);
    if ($dtIni === null) {
        return ['ok' => false, 'motivo' => 'dtIni inválida (use YYYY-MM-DD ou DD/MM/YYYY)'];
    }

    if ($qtdIniR === '') {
        $qtdIni = 1;
    } elseif (ctype_digit($qtdIniR)) {
        $qtdIni = (int) $qtdIniR;
        if ($qtdIni < 1) return ['ok' => false, 'motivo' => 'qtdIni deve ser >= 1'];
    } else {
        return ['ok' => false, 'motivo' => 'qtdIni inválido'];
    }

    $valorIni = _pat_num($valorIniR);
    if ($valorIni === null) {
        return ['ok' => false, 'motivo' => 'valorIni inválido'];
    }

    if ($situacao === '') $situacao = 'Ativo';
    if (!in_array($situacao, PATRIMONIO_SITUACOES, true)) {
        return ['ok' => false, 'motivo' => "Situação inválida: '$situacao'"];
    }

    return [
        'ok' => true,
        'dados' => [
            'idUsuario' => $idUsuario,
            'categoria' => $categoria !== '' ? $categoria : null,
            'tipo'      => $tipo !== '' ? $tipo : null,
            'modo'      => $modo !== '' ? $modo : null,
            'unit'      => $unit !== '' ? $unit : null,
            'nome'      => $nome,
            'dtIni'     => $dtIni,
            'qtdIni'    => $qtdIni,
            'valorIni'  => number_format($valorIni, 2, '.', ''),
            'situacao'  => $situacao,
        ],
    ];
}

// =========================================================================
// POST
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/patrimonio.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    // -------- Incluir --------
    if ($action === 'insert' && $podeEditar) {
        $dados = [
            'idUsuario' => (int) ($_POST['idUsuario'] ?? 0),
            'categoria' => trim((string) ($_POST['categoria'] ?? '')),
            'tipo'      => trim((string) ($_POST['tipo'] ?? '')),
            'modo'      => trim((string) ($_POST['modo'] ?? '')),
            'unit'      => trim((string) ($_POST['unit'] ?? '')),
            'nome'      => trim((string) ($_POST['nome'] ?? '')),
            'dtIni'     => trim((string) ($_POST['dtIni'] ?? '')),
            'qtdIni'    => trim((string) ($_POST['qtdIni'] ?? '1')),
            'valorIni'  => trim((string) ($_POST['valorIni'] ?? '0')),
            'situacao'  => 'Ativo',
        ];

        $erros = [];

        if ($dados['nome'] === '') $erros[] = 'Nome obrigatório.';
        elseif (mb_strlen($dados['nome']) > PAT_NOME_MAX) $erros[] = 'Nome > ' . PAT_NOME_MAX . ' caracteres.';

        if ($dados['categoria'] !== '' && mb_strlen($dados['categoria']) > 30) $erros[] = 'Categoria > 30 caracteres.';
        if ($dados['unit'] !== '' && mb_strlen($dados['unit']) > 15) $erros[] = 'Unidade > 15 caracteres.';

        $tipoNorm = _pat_tipoNorm($dados['tipo']);
        if ($dados['tipo'] !== '' && $tipoNorm === '') $erros[] = 'Tipo inválido.';
        $dados['tipo'] = $tipoNorm !== '' ? $tipoNorm : null;

        $modoNorm = _pat_modoNorm($dados['modo']);
        if ($dados['modo'] !== '' && $modoNorm === '') $erros[] = 'Modo inválido (use compra ou doacao).';
        $dados['modo'] = $modoNorm !== '' ? $modoNorm : null;

        $dtIni = _pat_dataYmd($dados['dtIni']);
        if ($dtIni === null) $erros[] = 'Data de aquisição inválida.';
        $dados['dtIni'] = $dtIni;

        if (!ctype_digit((string) $dados['qtdIni']) || (int) $dados['qtdIni'] < 1) {
            $erros[] = 'Quantidade inicial deve ser >= 1.';
        }
        $dados['qtdIni'] = (int) $dados['qtdIni'];

        $valor = _pat_num($dados['valorIni']);
        if ($valor === null) $erros[] = 'Valor inicial inválido.';
        $dados['valorIni'] = number_format((float) $valor, 2, '.', '');

        if ($dados['idUsuario'] <= 0) {
            $dados['idUsuario'] = PATRIMONIO_RESPONSAVEL_FEDERACAO;
        } else {
            try {
                $stmt = db()->prepare('SELECT ID FROM cad_usuario WHERE ID = :id LIMIT 1');
                $stmt->execute([':id' => $dados['idUsuario']]);
                if ($stmt->fetch() === false) $erros[] = 'Responsável não existe.';
            } catch (PDOException $e) {
                app_log('[patrimonio::insert/user] ' . $e->getMessage(), 'ERRO');
                $erros[] = 'Erro ao verificar responsável.';
            }
        }

        if (!empty($erros)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
            $_SESSION['pat_dialog_open'] = 'insert';
            $_SESSION['pat_dialog_data'] = [
                'idUsuario' => $dados['idUsuario'],
                'categoria' => $dados['categoria'],
                'tipo'      => $dados['tipo'] ?? '',
                'modo'      => $dados['modo'] ?? '',
                'unit'      => $dados['unit'],
                'nome'      => $dados['nome'],
                'dtIni'     => $dados['dtIni'] ?? '',
                'qtdIni'    => $dados['qtdIni'],
                'valorIni'  => $dados['valorIni'],
            ];
        } else {
            $dados['situacao'] = 'Ativo';
            $id = gravaPatrimonio($dados);
            if ($id !== false) {
                @gravaLog(usuario_id(), null, 'PAT_INS', "Incluiu patrimônio ID $id");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Patrimônio incluído (ID $id)."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível incluir. Verifique os dados.'];
                $_SESSION['pat_dialog_open'] = 'insert';
                $_SESSION['pat_dialog_data'] = [
                    'idUsuario' => $dados['idUsuario'],
                    'categoria' => $dados['categoria'],
                    'tipo'      => $dados['tipo'] ?? '',
                    'modo'      => $dados['modo'] ?? '',
                    'unit'      => $dados['unit'],
                    'nome'      => $dados['nome'],
                    'dtIni'     => $dados['dtIni'] ?? '',
                    'qtdIni'    => $dados['qtdIni'],
                    'valorIni'  => $dados['valorIni'],
                ];
            }
        }
        header('Location: /fin/patrimonio.php', true, 303);
        exit;
    }

    // -------- Update --------
    if ($action === 'update' && $podeEditar) {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
            header('Location: /fin/patrimonio.php', true, 303);
            exit;
        }
        $dados = [
            'idUsuario' => (int) ($_POST['idUsuario'] ?? 0),
            'categoria' => trim((string) ($_POST['categoria'] ?? '')),
            'tipo'      => trim((string) ($_POST['tipo'] ?? '')),
            'modo'      => trim((string) ($_POST['modo'] ?? '')),
            'unit'      => trim((string) ($_POST['unit'] ?? '')),
            'nome'      => trim((string) ($_POST['nome'] ?? '')),
            'dtIni'     => trim((string) ($_POST['dtIni'] ?? '')),
            'qtdIni'    => trim((string) ($_POST['qtdIni'] ?? '1')),
            'valorIni'  => trim((string) ($_POST['valorIni'] ?? '0')),
        ];
        $erros = [];
        if ($dados['nome'] === '') $erros[] = 'Nome obrigatório.';
        elseif (mb_strlen($dados['nome']) > PAT_NOME_MAX) $erros[] = 'Nome > ' . PAT_NOME_MAX . ' caracteres.';
        if ($dados['categoria'] !== '' && mb_strlen($dados['categoria']) > 30) $erros[] = 'Categoria > 30 caracteres.';
        if ($dados['unit'] !== '' && mb_strlen($dados['unit']) > 15) $erros[] = 'Unidade > 15 caracteres.';

        $tipoNorm = _pat_tipoNorm($dados['tipo']);
        if ($dados['tipo'] !== '' && $tipoNorm === '') $erros[] = 'Tipo inválido.';
        $dados['tipo'] = $tipoNorm !== '' ? $tipoNorm : null;

        $modoNorm = _pat_modoNorm($dados['modo']);
        if ($dados['modo'] !== '' && $modoNorm === '') $erros[] = 'Modo inválido.';
        $dados['modo'] = $modoNorm !== '' ? $modoNorm : null;

        $dtIni = _pat_dataYmd($dados['dtIni']);
        if ($dtIni === null) $erros[] = 'Data de aquisição inválida.';
        $dados['dtIni'] = $dtIni;

        if (!ctype_digit((string) $dados['qtdIni']) || (int) $dados['qtdIni'] < 1) {
            $erros[] = 'Quantidade inicial deve ser >= 1.';
        }
        $dados['qtdIni'] = (int) $dados['qtdIni'];

        $valor = _pat_num($dados['valorIni']);
        if ($valor === null) $erros[] = 'Valor inicial inválido.';
        $dados['valorIni'] = number_format((float) $valor, 2, '.', '');

        if ($dados['idUsuario'] <= 0) $dados['idUsuario'] = PATRIMONIO_RESPONSAVEL_FEDERACAO;

        if (!empty($erros)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
            $_SESSION['pat_dialog_open'] = 'update';
            $_SESSION['pat_dialog_data'] = $dados + ['id' => $id];
        } else {
            if (atualizaPatrimonio($id, $dados)) {
                @gravaLog(usuario_id(), null, 'PAT_UPD', "Editou patrimônio ID $id");
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Patrimônio ID $id atualizado."];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível atualizar ID $id."];
                $_SESSION['pat_dialog_open'] = 'update';
                $_SESSION['pat_dialog_data'] = $dados + ['id' => $id];
            }
        }
        header('Location: /fin/patrimonio.php', true, 303);
        exit;
    }

    // -------- Delete --------
    if ($action === 'delete' && $podeEditar) {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } elseif (apagaPatrimonio($id)) {
            @gravaLog(usuario_id(), null, 'PAT_DEL', "Removeu patrimônio ID $id");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Patrimônio ID $id removido."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível remover ID $id."];
        }
        header('Location: /fin/patrimonio.php', true, 303);
        exit;
    }

    // -------- Preview CSV --------
    if ($action === 'preview_csv' && $podeEditar) {
        if (empty($_FILES['csv_file']) || $_FILES['csv_file']['error'] === UPLOAD_ERR_NO_FILE) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Selecione um arquivo CSV.'];
        } elseif ($_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Erro no upload (código ' . $_FILES['csv_file']['error'] . ').'];
        } elseif ($_FILES['csv_file']['size'] > 5 * 1024 * 1024) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Arquivo > 5 MB.'];
        } else {
            $parsed = _pat_csv_ler($_FILES['csv_file']['tmp_name']);
            if ($parsed === false) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'CSV inválido. Cabeçalho obrigatório: "nome", "dtIni". Opcionais: "categoria", "tipo", "modo", "unit", "idUsuario", "qtdIni", "valorIni", "situacao".'];
            } elseif (count($parsed['rows']) > 2000) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'CSV com mais de 2000 linhas. Divida em partes.'];
            } else {
                $valid = []; $invalid = [];
                foreach ($parsed['rows'] as $row) {
                    $res = _pat_csv_validar($row['fields'], $parsed['header_map']);
                    if ($res['ok']) {
                        $valid[] = ['linha' => $row['linha'], 'dados' => $res['dados']];
                    } else {
                        $invalid[] = [
                            'linha'  => $row['linha'],
                            'nome'   => _pat_csv_get($row['fields'], $parsed['header_map'], 'nome'),
                            'motivo' => $res['motivo'],
                        ];
                    }
                }
                $_SESSION['pat_csv_preview'] = [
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
        header('Location: /fin/patrimonio.php', true, 303);
        exit;
    }

    // -------- Confirmar CSV --------
    if ($action === 'confirm_csv' && $podeEditar) {
        $preview = $_SESSION['pat_csv_preview'] ?? null;
        if ($preview === null || empty($preview['valid'])) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Nada para confirmar.'];
            unset($_SESSION['pat_csv_preview']);
            header('Location: /fin/patrimonio.php', true, 303);
            exit;
        }
        $okCount = 0; $failCount = 0;
        try {
            $pdo = db();
            $pdo->beginTransaction();
            foreach ($preview['valid'] as $row) {
                $d = $row['dados'];
                $id = gravaPatrimonio($d);
                if ($id !== false) $okCount++;
                else $failCount++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            app_log('[patrimonio::confirm_csv] ' . $e->getMessage(), 'ERRO');
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Erro ao importar CSV.'];
            unset($_SESSION['pat_csv_preview']);
            header('Location: /fin/patrimonio.php', true, 303);
            exit;
        }
        unset($_SESSION['pat_csv_preview']);
        $_SESSION['flash'] = [
            'tipo'  => $failCount > 0 ? 'warning' : 'success',
            'texto' => "$okCount incluído(s)" . ($failCount > 0 ? ", $failCount falha(s)" : '.'),
        ];
        @gravaLog(usuario_id(), null, 'PAT_CSV', "Importou $okCount patrimônio(s) via CSV");
        header('Location: /fin/patrimonio.php', true, 303);
        exit;
    }

    // -------- Cancelar CSV --------
    if ($action === 'cancel_csv') {
        unset($_SESSION['pat_csv_preview']);
        $_SESSION['flash'] = ['tipo' => 'info', 'texto' => 'Importação cancelada.'];
        header('Location: /fin/patrimonio.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/patrimonio.php', true, 303);
    exit;
}

// =========================================================================
// GET — filtros + load de dados
// =========================================================================
$fNome      = trim((string) ($_GET['nome']      ?? ''));
$fCategoria = trim((string) ($_GET['categoria'] ?? ''));
$fSituacao  = trim((string) ($_GET['situacao']  ?? ''));

if ($fSituacao !== '' && !in_array($fSituacao, PATRIMONIO_SITUACOES, true)) $fSituacao = '';

$lista = listaPatrimonio(
    $fNome !== '' ? $fNome : null,
    $fSituacao !== '' ? $fSituacao : null,
    null,
    $fCategoria !== '' ? $fCategoria : null,
    null,
    null
);
if (!is_array($lista)) $lista = [];

$porSituacao = ['Ativo' => [], 'Avariado' => [], 'outros' => []];
foreach ($lista as $pat) {
    $idPat = (int) $pat['ID'];
    $deps  = listaPatDepreciacao($idPat);
    if (!is_array($deps)) $deps = [];

    $calc = _pat_calcularAtual($pat, $deps);
    $pat['_qtdAtual']        = $calc['qtdAtual'];
    $pat['_valorTotalAtual'] = $calc['valorTotalAtual'];

    $ultimaDt = null;
    if (!empty($deps)) {
        $ultimaDt = (string) ($deps[0]['dt'] ?? '');
    }
    $pat['_ultimaDt'] = $ultimaDt;

    $sit = (string) ($pat['situacao'] ?? 'Ativo');
    if ($sit === 'Ativo') $porSituacao['Ativo'][] = $pat;
    elseif ($sit === 'Avariado') $porSituacao['Avariado'][] = $pat;
    else $porSituacao['outros'][] = $pat;
}

$usuariosResp = [];
try {
    $stmt = db()->query(
        "SELECT ID, nome, curto, acessFiliado
           FROM cad_usuario
          WHERE (acessFiliado IS NOT NULL AND acessFiliado <> 'Visitante')
             OR ID = " . (int) PATRIMONIO_RESPONSAVEL_FEDERACAO . "
          ORDER BY nome ASC"
    );
    while ($r = $stmt->fetch()) $usuariosResp[] = $r;
} catch (PDOException $e) {
    app_log('[patrimonio::usuariosResp] ' . $e->getMessage(), 'ERRO');
}

$categoriasExistentes = [];
foreach ($lista as $p) {
    $c = trim((string) ($p['categoria'] ?? ''));
    if ($c !== '') $categoriasExistentes[$c] = true;
}
$categoriasExistentes = array_keys($categoriasExistentes);
sort($categoriasExistentes);

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$csvPreview = $_SESSION['pat_csv_preview'] ?? null;
$dialogOpen = $_SESSION['pat_dialog_open'] ?? null;
$dialogData = $_SESSION['pat_dialog_data'] ?? [];
unset($_SESSION['pat_dialog_open'], $_SESSION['pat_dialog_data']);

$pageTitle = 'Patrimônio — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
require_once __DIR__ . '/../lay/topo_federacao.php';
fed_topo('financas', '/fin/patrimonio.php', '/fin/financas.php');
?>

<style>
    .pat-submenu {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
        margin-bottom: 16px;
    }
    .pat-bloco-titulo {
        margin: 0 0 12px;
        padding-bottom: 8px;
        border-bottom: 1px solid #e2e5ea;
        color: #1e3a5f;
        font-size: 1.05rem;
    }
    .pat-bloco-titulo .cont {
        font-size: .82rem; font-weight: normal; color: #64748b; margin-left: 6px;
    }

    .pat-bloco-ativo    { border-left: 3px solid #16a34a; }
    .pat-bloco-avariado { border-left: 3px solid #d97706; }
    .pat-bloco-outros   { border-left: 3px solid #64748b; }

    .pat-dialog {
        border: none;
        border-radius: 8px;
        padding: 20px;
        max-width: 640px;
        width: calc(100% - 32px);
        box-shadow: 0 10px 30px rgba(0,0,0,.2);
    }
    .pat-dialog::backdrop { background: rgba(0,0,0,.5); }
    .pat-dialog h2 { margin-top: 0; }
    .pat-dialog-actions { display: flex; gap: 10px; justify-content: flex-end; margin-top: 16px; }

    .pat-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
    .pat-grid-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px; }
    @media (max-width: 640px) { .pat-grid-2, .pat-grid-3 { grid-template-columns: 1fr; } }

    .csv-preview-wrap { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-top: 12px; }
    @media (max-width: 900px) { .csv-preview-wrap { grid-template-columns: 1fr; } }
    .csv-preview-box { border: 1px solid #e2e5ea; border-radius: 8px; overflow: hidden; }
    .csv-preview-box header { padding: 10px 14px; font-weight: 600; font-size: .92rem; }
    .csv-preview-box.valid header { background: #f0fdf4; color: #166534; }
    .csv-preview-box.invalid header { background: #fef2f2; color: #991b1b; }
    .csv-preview-scroll { max-height: 320px; overflow-y: auto; }
    .csv-preview-table { width: 100%; border-collapse: collapse; font-size: .82rem; }
    .csv-preview-table th, .csv-preview-table td { padding: 6px 8px; text-align: left; border-bottom: 1px solid #f1f5f9; }
    .csv-preview-table th { background: #f8fafc; font-weight: 600; position: sticky; top: 0; }

    .pat-acoes { display: inline-flex; gap: 4px; justify-content: flex-end; }
    .pat-btn-icon {
        display: inline-flex; align-items: center; gap: 4px; padding: 4px 8px;
        font-size: .78rem; border-radius: 4px; border: 1px solid #e2e5ea;
        background: #fff; color: #1e3a5f; cursor: pointer; text-decoration: none;
    }
    .pat-btn-icon:hover { background: #f1f5f9; text-decoration: none; }
    .pat-btn-icon.danger { color: #b91c1c; border-color: #fecaca; }
    .pat-btn-icon.danger:hover { background: #fef2f2; }
</style>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<!-- ============================ TOPO ============================ -->
<section class="card">
    <div class="pat-submenu">
        <?php if ($podeEditar): ?>
            <button type="button" class="btn" onclick="abrirPatDialog()">➕ Incluir Patrimônio</button>
            <button type="button" class="btn btn-secondary" onclick="abrirCsvDialog()">📤 Subir .csv</button>
        <?php endif; ?>
        <a href="/fin/arquivos.php" class="btn btn-secondary">📎 Arquivos</a>
        <a href="/fin/depreciacao.php" class="btn btn-secondary">📉 Depreciação</a>
        <a href="/fin/auditoria.php" class="btn btn-secondary">🔍 Auditoria</a>
    </div>
</section>

<!-- ============================ CSV PREVIEW ============================ -->
<?php if ($csvPreview !== null): ?>
    <?php $v = $csvPreview['valid'] ?? []; $i = $csvPreview['invalid'] ?? []; ?>
    <section class="card">
        <h2>Pré-visualização do CSV</h2>
        <p class="muted">
            Arquivo: <strong><?= htmlspecialchars((string) ($csvPreview['filename'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong> —
            nada foi gravado ainda.
        </p>

        <div class="csv-preview-wrap">
            <div class="csv-preview-box valid">
                <header>✅ <?= count($v) ?> linha(s) válida(s)</header>
                <div class="csv-preview-scroll">
                    <?php if (empty($v)): ?>
                        <p style="padding:12px;" class="muted">Nenhuma linha válida.</p>
                    <?php else: ?>
                        <table class="csv-preview-table">
                            <thead>
                                <tr><th>#</th><th>Nome</th><th>Categoria</th><th>Tipo</th><th>Modo</th><th>Qtd</th><th>Valor</th><th>Situação</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($v as $r): ?>
                                    <tr>
                                        <td><?= (int) $r['linha'] ?></td>
                                        <td><?= htmlspecialchars((string) ($r['dados']['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['dados']['categoria'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['dados']['tipo'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['dados']['modo'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= (int) $r['dados']['qtdIni'] ?></td>
                                        <td>R$ <?= htmlspecialchars(number_format((float) $r['dados']['valorIni'], 2, ',', '.'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['dados']['situacao'] ?? 'Ativo'), ENT_QUOTES, 'UTF-8') ?></td>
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
                        <p style="padding:12px;" class="muted">Nenhuma linha com problema. 🎉</p>
                    <?php else: ?>
                        <table class="csv-preview-table">
                            <thead>
                                <tr><th>#</th><th>Nome</th><th>Motivo</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($i as $r): ?>
                                    <tr>
                                        <td><?= (int) $r['linha'] ?></td>
                                        <td><?= htmlspecialchars((string) ($r['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['motivo'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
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
                <button type="submit" class="btn" <?= empty($v) ? 'disabled' : '' ?>>
                    ✅ Confirmar e incluir <?= count($v) ?> linha(s)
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

<!-- ============================ FILTROS ============================ -->
<section class="card">
    <h2 style="margin-top:0;">Filtros</h2>
    <form method="get" action="/fin/patrimonio.php">
        <div class="fin-filtros-campos">
            <div class="form-field">
                <label for="f-nome">Nome</label>
                <input type="text" id="f-nome" name="nome"
                       value="<?= htmlspecialchars($fNome, ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="Buscar por nome...">
            </div>
            <div class="form-field">
                <label for="f-categoria">Categoria</label>
                <input type="text" id="f-categoria" name="categoria"
                       value="<?= htmlspecialchars($fCategoria, ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="Ex.: Equipamentos" list="cat-sugestoes">
                <datalist id="cat-sugestoes">
                    <?php foreach ($categoriasExistentes as $cat): ?>
                        <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="form-field">
                <label for="f-situacao">Situação</label>
                <select id="f-situacao" name="situacao">
                    <option value="">— Todas —</option>
                    <?php foreach (PATRIMONIO_SITUACOES as $s): ?>
                        <option value="<?= htmlspecialchars($s, ENT_QUOTES, 'UTF-8') ?>"
                                <?= $fSituacao === $s ? 'selected' : '' ?>>
                            <?= htmlspecialchars($s, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="fin-filtros-acoes">
            <button type="submit" class="btn">Filtrar</button>
            <a href="/fin/patrimonio.php" class="btn btn-secondary">Limpar</a>
        </div>
    </form>
</section>

<!-- ============================ BLOCO 1: ATIVOS ============================ -->
<section class="card pat-bloco-ativo">
    <h2 class="pat-bloco-titulo">
        Ativos
        <span class="cont">(<?= count($porSituacao['Ativo']) ?> item(ns))</span>
    </h2>

    <?php if (empty($porSituacao['Ativo'])): ?>
        <p class="muted" style="margin:0;">Nenhum patrimônio ativo.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Categoria</th>
                    <th>Nome</th>
                    <th>Responsável</th>
                    <th>Modo</th>
                    <th style="text-align:right;">Qtd Atual</th>
                    <th style="text-align:right;">Valor Atual</th>
                    <?php if ($podeEditar): ?><th style="text-align:right;">Ações</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($porSituacao['Ativo'] as $pat):
                    $id       = (int) $pat['ID'];
                    $cat      = (string) ($pat['categoria'] ?? '—');
                    $nome     = (string) ($pat['nome'] ?? '—');
                    $resp     = !empty($pat['usuarioCurto'])
                        ? (string) $pat['usuarioCurto']
                        : (string) ($pat['usuarioNome'] ?? ('#' . $id));
                    $modo     = patrimonio_modoLabel((string) ($pat['modo'] ?? ''));
                    $qtd      = (int) $pat['_qtdAtual'];
                    $unit     = trim((string) ($pat['unit'] ?? ''));
                    $valor    = (float) $pat['_valorTotalAtual'];
                ?>
                    <tr>
                        <td><?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($resp, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($modo, ENT_QUOTES, 'UTF-8') ?></td>
                        <td style="text-align:right; white-space:nowrap;">
                            <?= $qtd ?><?= $unit !== '' ? ' ' . htmlspecialchars($unit, ENT_QUOTES, 'UTF-8') : '' ?>
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
                            R$ <?= number_format($valor, 2, ',', '.') ?>
                        </td>
                        <?php if ($podeEditar): ?>
                            <td style="text-align:right; white-space:nowrap;">
                                <div class="pat-acoes">
                                    <button type="button" class="pat-btn-icon"
                                            data-pat-id="<?= $id ?>"
                                            data-pat-categoria="<?= htmlspecialchars((string) ($pat['categoria'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-tipo="<?= htmlspecialchars((string) ($pat['tipo'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-modo="<?= htmlspecialchars((string) ($pat['modo'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-unit="<?= htmlspecialchars((string) ($pat['unit'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-nome="<?= htmlspecialchars((string) ($pat['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-idusuario="<?= (int) ($pat['idUsuario'] ?? 0) ?>"
                                            data-pat-dtini="<?= htmlspecialchars((string) ($pat['dtIni'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-qtdini="<?= (int) ($pat['qtdIni'] ?? 0) ?>"
                                            data-pat-valorini="<?= htmlspecialchars(number_format((float) ($pat['valorIni'] ?? 0), 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                                            onclick="abrirPatEditar(this)">✏ Editar</button>
                                    <form method="post" style="display:inline;"
                                          onsubmit="return confirm('Apagar o patrimônio ID <?= $id ?> (<?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?>)?\n\nDepreciações e documentos vinculados também serão removidos.');">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $id ?>">
                                        <button type="submit" class="pat-btn-icon danger">🗑</button>
                                    </form>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<!-- ============================ BLOCO 2: AVARIADOS ============================ -->
<section class="card pat-bloco-avariado">
    <h2 class="pat-bloco-titulo">
        Avariados
        <span class="cont">(<?= count($porSituacao['Avariado']) ?> item(ns))</span>
    </h2>

    <?php if (empty($porSituacao['Avariado'])): ?>
        <p class="muted" style="margin:0;">Nenhum patrimônio avariado.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Categoria</th>
                    <th>Nome</th>
                    <th>Responsável</th>
                    <th>Modo</th>
                    <th style="text-align:right;">Qtd Atual</th>
                    <th style="text-align:right;">Valor Atual</th>
                    <?php if ($podeEditar): ?><th style="text-align:right;">Ações</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($porSituacao['Avariado'] as $pat):
                    $id       = (int) $pat['ID'];
                    $cat      = (string) ($pat['categoria'] ?? '—');
                    $nome     = (string) ($pat['nome'] ?? '—');
                    $resp     = !empty($pat['usuarioCurto'])
                        ? (string) $pat['usuarioCurto']
                        : (string) ($pat['usuarioNome'] ?? ('#' . $id));
                    $modo     = patrimonio_modoLabel((string) ($pat['modo'] ?? ''));
                    $qtd      = (int) $pat['_qtdAtual'];
                    $unit     = trim((string) ($pat['unit'] ?? ''));
                    $valor    = (float) $pat['_valorTotalAtual'];
                ?>
                    <tr>
                        <td><?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($resp, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($modo, ENT_QUOTES, 'UTF-8') ?></td>
                        <td style="text-align:right; white-space:nowrap;">
                            <?= $qtd ?><?= $unit !== '' ? ' ' . htmlspecialchars($unit, ENT_QUOTES, 'UTF-8') : '' ?>
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
                            R$ <?= number_format($valor, 2, ',', '.') ?>
                        </td>
                        <?php if ($podeEditar): ?>
                            <td style="text-align:right; white-space:nowrap;">
                                <div class="pat-acoes">
                                    <button type="button" class="pat-btn-icon"
                                            data-pat-id="<?= $id ?>"
                                            data-pat-categoria="<?= htmlspecialchars((string) ($pat['categoria'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-tipo="<?= htmlspecialchars((string) ($pat['tipo'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-modo="<?= htmlspecialchars((string) ($pat['modo'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-unit="<?= htmlspecialchars((string) ($pat['unit'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-nome="<?= htmlspecialchars((string) ($pat['nome'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-idusuario="<?= (int) ($pat['idUsuario'] ?? 0) ?>"
                                            data-pat-dtini="<?= htmlspecialchars((string) ($pat['dtIni'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-pat-qtdini="<?= (int) ($pat['qtdIni'] ?? 0) ?>"
                                            data-pat-valorini="<?= htmlspecialchars(number_format((float) ($pat['valorIni'] ?? 0), 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                                            onclick="abrirPatEditar(this)">✏ Editar</button>
                                    <form method="post" style="display:inline;"
                                          onsubmit="return confirm('Apagar o patrimônio ID <?= $id ?> (<?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?>)?\n\nDepreciações e documentos vinculados também serão removidos.');">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $id ?>">
                                        <button type="submit" class="pat-btn-icon danger">🗑</button>
                                    </form>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<!-- ============================ BLOCO 3: OUTROS ============================ -->
<section class="card pat-bloco-outros">
    <h2 class="pat-bloco-titulo">
        Inativos / Perdidos / Baixados / Sem Estoque
        <span class="cont">(<?= count($porSituacao['outros']) ?> item(ns))</span>
    </h2>

    <?php if (empty($porSituacao['outros'])): ?>
        <p class="muted" style="margin:0;">Nenhum item nestas situações.</p>
    <?php else: ?>
        <table class="table">
                        <thead>
                <tr>
                    <th style="width:130px;">Situação</th>
                    <th>Categoria</th>
                    <th>Nome</th>
                    <th style="width:200px;">Última depreciação</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($porSituacao['outros'] as $pat):
                    $sit   = (string) ($pat['situacao'] ?? '—');
                    $cat   = (string) ($pat['categoria'] ?? '—');
                    $nome  = (string) ($pat['nome'] ?? '—');
                    $ultDt = (string) ($pat['_ultimaDt'] ?? '');
                    $dtFmt = $ultDt !== '' ? date('d/m/Y', strtotime($ultDt)) : '—';
                ?>
                    <tr>
                        <td><?= htmlspecialchars($sit, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($dtFmt, ENT_QUOTES, 'UTF-8') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<!-- ============================ DIALOG: INCLUIR / EDITAR ============================ -->
<?php if ($podeEditar): ?>
<dialog id="pat-dialog" class="pat-dialog">
    <form method="post" id="pat-form">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" id="pat-form-action" value="insert">
        <input type="hidden" name="id" id="pat-form-id" value="">

        <h2 id="pat-form-title">Incluir patrimônio</h2>

        <div class="pat-grid-2">
            <div class="form-field">
                <label for="pat-categoria">Categoria</label>
                <input type="text" id="pat-categoria" name="categoria" maxlength="30"
                       list="cat-sugestoes-dialog"
                       placeholder="Ex.: Equipamentos, Materiais">
                <datalist id="cat-sugestoes-dialog">
                    <?php foreach ($categoriasExistentes as $cat): ?>
                        <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="form-field">
                <label for="pat-tipo">Tipo</label>
                <select id="pat-tipo" name="tipo">
                    <option value="">— Não definido —</option>
                    <option value="consumo">Consumo</option>
                    <option value="duravel">Durável</option>
                </select>
            </div>
        </div>

        <div class="form-field">
            <label for="pat-nome">Nome do item *</label>
            <input type="text" id="pat-nome" name="nome" required maxlength="<?= PAT_NOME_MAX ?>"
                   placeholder="Ex.: Arco Recurvo Adulto">
        </div>

        <div class="pat-grid-3">
            <div class="form-field">
                <label for="pat-modo">Modo de aquisição</label>
                <select id="pat-modo" name="modo">
                    <option value="">— Não informado —</option>
                    <option value="compra">Compra</option>
                    <option value="doacao">Doação</option>
                </select>
            </div>
            <div class="form-field">
                <label for="pat-unit">Unidade</label>
                <input type="text" id="pat-unit" name="unit" maxlength="15"
                       placeholder="unidade, conjunto...">
            </div>
            <div class="form-field">
                <label for="pat-dtini">Data de aquisição *</label>
                <input type="date" id="pat-dtini" name="dtIni" required>
            </div>
        </div>

        <div class="pat-grid-2">
            <div class="form-field">
                <label for="pat-qtdini">Quantidade inicial *</label>
                <input type="number" id="pat-qtdini" name="qtdIni" required min="1" step="1" value="1">
            </div>
            <div class="form-field">
                <label for="pat-valorini">Valor inicial (R$) *</label>
                <input type="text" id="pat-valorini" name="valorIni" required
                       inputmode="decimal" value="0,00">
            </div>
        </div>

        <div class="form-field">
            <label for="pat-idusuario">Responsável *</label>
            <select id="pat-idusuario" name="idUsuario" required>
                <?php foreach ($usuariosResp as $u):
                    $labelU = !empty($u['curto'])
                        ? $u['curto'] . ' — ' . $u['nome']
                        : (string) $u['nome'];
                    if ((int) $u['ID'] === PATRIMONIO_RESPONSAVEL_FEDERACAO) {
                        $labelU .= ' (Federação)';
                    }
                ?>
                    <option value="<?= (int) $u['ID'] ?>">
                        <?= htmlspecialchars($labelU, ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="pat-dialog-actions">
            <button type="button" class="btn btn-secondary" onclick="fecharPatDialog()">Cancelar</button>
            <button type="submit" class="btn">Salvar</button>
        </div>
    </form>
</dialog>

<dialog id="pat-csv-dialog" class="pat-dialog" style="max-width:520px;">
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="preview_csv">

        <h2>Subir CSV de patrimônio</h2>
        <p class="muted" style="font-size:.85rem;">
            Arquivo separado por <code>;</code>, com cabeçalho na primeira linha.
            Colunas obrigatórias: <code>nome</code>, <code>dtIni</code>.
            Opcionais: <code>categoria</code>, <code>tipo</code> (consumo/duravel),
            <code>modo</code> (compra/doacao), <code>unit</code>,
            <code>idUsuario</code>, <code>qtdIni</code>, <code>valorIni</code>,
            <code>situacao</code>.
            <br>• <code>dtIni</code> aceita <code>YYYY-MM-DD</code> ou <code>DD/MM/YYYY</code>.
            <br>• <code>valorIni</code> aceita <code>1000.00</code>, <code>1000,00</code> ou <code>1.000,00</code>.
            <br>• <code>situacao</code> omitida → assume <code>Ativo</code>.
            <br>• <code>modo</code> e <code>tipo</code> aceitam também acentuação
              (<code>doação</code>, <code>durável</code>) — são normalizados.
        </p>

        <div class="form-field">
            <label for="csv-file">Arquivo CSV</label>
            <input type="file" id="csv-file" name="csv_file" accept=".csv,text/csv" required>
        </div>

        <div class="pat-dialog-actions">
            <button type="button" class="btn btn-secondary" onclick="fecharCsvDialog()">Cancelar</button>
            <button type="submit" class="btn">Enviar</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<script>
function abrirPatDialog() {
    document.getElementById('pat-form-action').value = 'insert';
    document.getElementById('pat-form-id').value = '';
    document.getElementById('pat-form-title').textContent = 'Incluir patrimônio';
    document.getElementById('pat-form').reset();
    document.getElementById('pat-qtdini').value = 1;
    document.getElementById('pat-valorini').value = '0,00';
    document.getElementById('pat-dialog').showModal();
}

function abrirPatEditar(btn) {
    var d = btn.dataset;
    document.getElementById('pat-form-action').value = 'update';
    document.getElementById('pat-form-id').value = d.patId || '';
    document.getElementById('pat-form-title').textContent = 'Editar patrimônio #' + (d.patId || '');
    document.getElementById('pat-categoria').value = d.patCategoria || '';
    document.getElementById('pat-tipo').value      = d.patTipo || '';
    document.getElementById('pat-modo').value      = d.patModo || '';
    document.getElementById('pat-unit').value      = d.patUnit || '';
    document.getElementById('pat-nome').value      = d.patNome || '';
    document.getElementById('pat-idusuario').value = d.patIdusuario || '';
    document.getElementById('pat-dtini').value     = d.patDtini || '';
    document.getElementById('pat-qtdini').value    = d.patQtdini || 1;
    document.getElementById('pat-valorini').value  = (d.patValorini || '0.00').replace('.', ',');
    document.getElementById('pat-dialog').showModal();
}

function fecharPatDialog() { document.getElementById('pat-dialog').close(); }
function abrirCsvDialog() { document.getElementById('pat-csv-dialog').showModal(); }
function fecharCsvDialog() { document.getElementById('pat-csv-dialog').close(); }

<?php if (!empty($dialogOpen) && !empty($dialogData)): ?>
document.addEventListener('DOMContentLoaded', function () {
    var mode = <?= json_encode($dialogOpen, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var data = <?= json_encode($dialogData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    document.getElementById('pat-form-action').value = mode;
    document.getElementById('pat-form-id').value = data.id || '';
    document.getElementById('pat-form-title').textContent =
        (mode === 'update' ? 'Editar patrimônio #' + (data.id || '') : 'Incluir patrimônio');

    document.getElementById('pat-categoria').value = data.categoria || '';
    document.getElementById('pat-tipo').value      = data.tipo || '';
    document.getElementById('pat-modo').value      = data.modo || '';
    document.getElementById('pat-unit').value      = data.unit || '';
    document.getElementById('pat-nome').value      = data.nome || '';
    document.getElementById('pat-idusuario').value = data.idUsuario || '';
    document.getElementById('pat-dtini').value     = data.dtIni || '';
    document.getElementById('pat-qtdini').value    = data.qtdIni || 1;
    document.getElementById('pat-valorini').value  = (data.valorIni || '0,00');

    document.getElementById('pat-dialog').showModal();
});
<?php endif; ?>
</script>

<?php
require_once __DIR__ . '/../lay/rodape.php';
