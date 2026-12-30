<?php
// =========================================================================
// /fin/depreciacao.php — Depreciação do patrimônio (fin_pat_depreciacao)
//
// Acesso: Conselho ou Financa (fin_exigir('patrimonio','ver'))
//
// MODELO DE CÁLCULO:
//   - valorIni é VALOR UNITÁRIO inicial (não o total).
//   - atualQtd   = ultima.atualQtd   − dpQtd   (ou qtdIni   − dpQtd, se 1ª)
//   - atualValor = ultima.atualValor − dpValor (ou valorIni − dpValor, se 1ª)
//   - Valor total atual = atualQtd × atualValor
//
// LISTA DE DEPRECIAÇÕES:
//   Cada linha mostra a depreciação (dt, item, dpQtd, dpValor) e, nas
//   colunas Qtd Atual / Valor Atual, o ESTADO ATUAL do item (última
//   depreciação, ou qtdIni/valorIni se nunca depreciado) — via
//   _dep_calcularAtual(). NÃO usa d.atualQtd/d.atualValor da linha
//   específica (que seria o estado NAQUELE momento).
//
// Blocos:
//   LISTA (modo lista)   → tabela de depreciações (dt DESC), filtro por nome
//   DETALHE (modo item)  → card do item + histórico dt ASC + form de nova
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

// =========================================================================
// Helpers
// =========================================================================

function _dep_num(string $v): ?float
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

function _dep_dataYmd(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') return null;
    foreach (['Y-m-d', 'd/m/Y'] as $fmt) {
        $d = DateTime::createFromFormat($fmt, $raw);
        if ($d !== false && $d->format($fmt) === $raw) return $d->format('Y-m-d');
    }
    return null;
}

/**
 * Busca um patrimônio com JOIN em cad_usuario (para exibir o Responsável).
 */
function _dep_getPatrimonioComResponsavel(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT p.ID, p.idUsuario, p.categoria, p.tipo, p.modo, p.unit, p.nome,
                    p.dtIni, p.qtdIni, p.valorIni, p.situacao,
                    u.nome  AS usuarioNome,
                    u.curto AS usuarioCurto
               FROM fin_patrimonio p
               LEFT JOIN cad_usuario u ON u.ID = p.idUsuario
              WHERE p.ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[depreciacao::_getPatrimonioComResponsavel] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Calcula estado atual (qtdAtual, valorAtual, valorTotalAtual) do patrimônio.
 *
 * IMPORTANTE: procura a depreciação mais recente internamente
 * (maior dt / maior ID como desempate), independente da ordem do array.
 */
function _dep_calcularAtual(array $pat, array $deps): array
{
    $qtdIni   = (int) ($pat['qtdIni'] ?? 0);
    $valorIni = (float) ($pat['valorIni'] ?? 0);

    if (!empty($deps)) {
        $maisRecente = null;
        foreach ($deps as $d) {
            if ($maisRecente === null) { $maisRecente = $d; continue; }
            $dtAtual = (string) ($d['dt'] ?? '');
            $dtRec   = (string) ($maisRecente['dt'] ?? '');
            if ($dtAtual > $dtRec
                || ($dtAtual === $dtRec && (int) ($d['ID'] ?? 0) > (int) ($maisRecente['ID'] ?? 0))
            ) {
                $maisRecente = $d;
            }
        }
        $qtdAtual   = (int) ($maisRecente['atualQtd']   ?? 0);
        $valorAtual = (float) ($maisRecente['atualValor'] ?? 0);
    } else {
        $qtdAtual   = $qtdIni;
        $valorAtual = $valorIni;
    }

    return [
        'qtdAtual'        => $qtdAtual,
        'valorAtual'      => $valorAtual,
        'valorTotalAtual' => round($qtdAtual * $valorAtual, 2),
    ];
}

function _dep_itensDisponiveis(bool $somenteComSaldo = false): array
{
    $lista = listaPatrimonio();
    if (!is_array($lista)) return [];

    $out = [];
    foreach ($lista as $pat) {
        $deps = listaPatDepreciacao((int) $pat['ID']);
        if (!is_array($deps)) $deps = [];
        $calc = _dep_calcularAtual($pat, $deps);
        $pat['_qtdAtual']        = $calc['qtdAtual'];
        $pat['_valorAtual']      = $calc['valorAtual'];
        $pat['_valorTotalAtual'] = $calc['valorTotalAtual'];

        if ($somenteComSaldo) {
            if ($pat['_qtdAtual'] <= 0 || $pat['_valorTotalAtual'] <= 0) continue;
        }
        $out[] = $pat;
    }

    usort($out, static fn($a, $b) => strcmp((string) ($a['nome'] ?? ''), (string) ($b['nome'] ?? '')));
    return $out;
}

function _dep_todosItens(): array
{
    $lista = listaPatrimonio();
    if (!is_array($lista)) return [];
    usort($lista, static fn($a, $b) => strcmp((string) ($a['nome'] ?? ''), (string) ($b['nome'] ?? '')));
    return $lista;
}

function _dep_ehUltima(int $idDep, int $idPatrimonio): bool
{
    if ($idDep <= 0 || $idPatrimonio <= 0) return false;
    try {
        $stmt = db()->prepare(
            'SELECT ID
               FROM fin_pat_depreciacao
              WHERE idPatrimonio = :p
              ORDER BY dt DESC, ID DESC
              LIMIT 1'
        );
        $stmt->execute([':p' => $idPatrimonio]);
        $row = $stmt->fetch();
        if ($row === false) return false;
        return ((int) $row['ID']) === $idDep;
    } catch (PDOException $e) {
        app_log('[depreciacao::_ehUltima] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// POST
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /fin/depreciacao.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    // -------- Salvar nova depreciação --------
    if ($action === 'depreciar' && $podeEditar) {
        $idPatrimonio = (int) ($_POST['idPatrimonio'] ?? 0);
        if ($idPatrimonio <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Item inválido.'];
            header('Location: /fin/depreciacao.php', true, 303);
            exit;
        }

        $pat = getPatrimonio($idPatrimonio);
        if ($pat === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Item não encontrado.'];
            header('Location: /fin/depreciacao.php', true, 303);
            exit;
        }

        $dtRaw    = trim((string) ($_POST['dt'] ?? ''));
        $qtdRaw   = trim((string) ($_POST['dpQtd'] ?? ''));
        $valorRaw = trim((string) ($_POST['dpValor'] ?? ''));

        $dt = _dep_dataYmd($dtRaw);
        if ($dt === null) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Data inválida. Use AAAA-MM-DD ou DD/MM/AAAA.'];
            header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
            exit;
        }

        $deltaQtd = 0;
        if ($qtdRaw !== '') {
            if (!ctype_digit($qtdRaw)) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Quantidade inválida (use inteiro >= 0).'];
                header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
                exit;
            }
            $deltaQtd = (int) $qtdRaw;
        }

        $deltaValor = 0.0;
        if ($valorRaw !== '') {
            $v = _dep_num($valorRaw);
            if ($v === null) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Valor inválido.'];
                header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
                exit;
            }
            $deltaValor = $v;
        }

        if ($deltaQtd === 0 && $deltaValor <= 0) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Informe quantidade e/ou valor a depreciar.'];
            header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
            exit;
        }

        $id = patrimonio_registrarDepreciacaoPorDelta($idPatrimonio, $deltaQtd, $deltaValor, $dt);
        if ($id === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível salvar a depreciação (pode exceder o disponível ou item inválido).'];
            header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
            exit;
        }

        @gravaLog(usuario_id(), null, 'PAT_DEP_INS', "Depreciação ID $id — item $idPatrimonio (qtd $deltaQtd, valor $deltaValor)");
        $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Depreciação registrada (ID $id)."];

        header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
        exit;
    }

    // -------- Apagar depreciação (SÓ a última) --------
    if ($action === 'apagar' && $podeEditar) {
        $id = (int) ($_POST['id'] ?? 0);
        $idPatrimonio = (int) ($_POST['idPatrimonio'] ?? 0);

        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
        } elseif ($idPatrimonio <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Item inválido.'];
        } elseif (!_dep_ehUltima($id, $idPatrimonio)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Só é possível apagar a última depreciação do item.'];
        } elseif (apagaPatDepreciacao($id)) {
            @gravaLog(usuario_id(), null, 'PAT_DEP_DEL', "Removeu depreciação ID $id");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Depreciação ID $id removida."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível remover ID $id."];
        }

        $back = $idPatrimonio > 0
            ? '/fin/depreciacao.php?item=' . $idPatrimonio
            : '/fin/depreciacao.php';
        header('Location: ' . $back, true, 303);
        exit;
    }

    // -------- Update (SÓ a última) --------
    if ($action === 'update' && $podeEditar) {
        $id = (int) ($_POST['id'] ?? 0);
        $idPatrimonio = (int) ($_POST['idPatrimonio'] ?? 0);

        if ($id <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
            header('Location: /fin/depreciacao.php', true, 303);
            exit;
        }
        if ($idPatrimonio <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Item inválido.'];
            header('Location: /fin/depreciacao.php', true, 303);
            exit;
        }
        if (!_dep_ehUltima($id, $idPatrimonio)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Só é possível editar a última depreciação do item.'];
            header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
            exit;
        }

        $dtRaw    = trim((string) ($_POST['dt'] ?? ''));
        $qtdRaw   = trim((string) ($_POST['dpQtd'] ?? ''));
        $valorRaw = trim((string) ($_POST['dpValor'] ?? ''));

        $dt = _dep_dataYmd($dtRaw);
        if ($dt === null) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Data inválida.'];
            header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
            exit;
        }
        if (!ctype_digit($qtdRaw)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Quantidade inválida.'];
            header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
            exit;
        }
        $qtd = (int) $qtdRaw;

        $valor = _dep_num($valorRaw);
        if ($valor === null) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Valor inválido.'];
            header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
            exit;
        }

        $registro = getPatDepreciacao($id);
        if ($registro === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Depreciação não encontrada.'];
            header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
            exit;
        }

        $pat = getPatrimonio($idPatrimonio);
        if ($pat === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Item não encontrado.'];
            header('Location: /fin/depreciacao.php', true, 303);
            exit;
        }
        $deps = listaPatDepreciacao($idPatrimonio);
        if (!is_array($deps)) $deps = [];
        $anteriores = array_values(array_filter($deps, static fn($d) => (int) $d['ID'] !== $id));

        if (!empty($anteriores)) {
            $uAnt = null;
            foreach ($anteriores as $dA) {
                if ($uAnt === null) { $uAnt = $dA; continue; }
                $dtA = (string) ($dA['dt'] ?? '');
                $dtU = (string) ($uAnt['dt'] ?? '');
                if ($dtA > $dtU || ($dtA === $dtU && (int) ($dA['ID'] ?? 0) > (int) ($uAnt['ID'] ?? 0))) {
                    $uAnt = $dA;
                }
            }
            $qtdAnt   = (int) ($uAnt['atualQtd'] ?? 0);
            $valorAnt = (float) ($uAnt['atualValor'] ?? 0);
        } else {
            $qtdAnt   = (int) ($pat['qtdIni'] ?? 0);
            $valorAnt = (float) ($pat['valorIni'] ?? 0);
        }

        $novoAtualQtd   = $qtdAnt - $qtd;
        $novoAtualValor = round($valorAnt - $valor, 2);
        if ($novoAtualQtd < 0 || $novoAtualValor < 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Valores informados excedem o disponível anterior.'];
            header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
            exit;
        }

        $ok = atualizaPatDepreciacao($id, [
            'dt'         => $dt,
            'dpQtd'      => $qtd,
            'dpValor'    => number_format($valor, 2, '.', ''),
            'atualQtd'   => $novoAtualQtd,
            'atualValor' => number_format($novoAtualValor, 2, '.', ''),
        ]);

        if ($ok) {
            @gravaLog(usuario_id(), null, 'PAT_DEP_UPD', "Editou depreciação ID $id");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Depreciação ID $id atualizada."];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Não foi possível atualizar ID $id."];
        }

        header('Location: /fin/depreciacao.php?item=' . $idPatrimonio, true, 303);
        exit;
    }

    // -------- Mudar Status --------
    if ($action === 'mudar_status' && $podeEditar) {
        $idPatrimonio = (int) ($_POST['idPatrimonio'] ?? 0);
        $novaSituacao = trim((string) ($_POST['situacao'] ?? ''));
        $dtRaw        = trim((string) ($_POST['dt'] ?? ''));

        if ($idPatrimonio <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Item inválido.'];
            header('Location: /fin/depreciacao.php', true, 303);
            exit;
        }
        if ($novaSituacao === '') {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Selecione a nova situação.'];
            header('Location: /fin/depreciacao.php', true, 303);
            exit;
        }
        $dt = _dep_dataYmd($dtRaw);
        if ($dt === null) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Data inválida.'];
            header('Location: /fin/depreciacao.php', true, 303);
            exit;
        }

        $r = patrimonio_mudarSituacao($idPatrimonio, $novaSituacao, $dt);
        if (!$r['ok']) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao mudar situação: ' . ($r['erro'] ?? 'erro desconhecido')];
            header('Location: /fin/depreciacao.php', true, 303);
            exit;
        }

        @gravaLog(usuario_id(), null, 'PAT_STATUS', "Mudou situação do item $idPatrimonio para '$novaSituacao'");
        $msg = "Situação do item alterada para '$novaSituacao'.";
        if (!empty($r['msg_extra'])) $msg .= ' ' . $r['msg_extra'];
        $_SESSION['flash'] = ['tipo' => 'success', 'texto' => $msg];

        $back = ($_POST['origem'] ?? 'lista') === 'detalhe'
            ? '/fin/depreciacao.php?item=' . $idPatrimonio
            : '/fin/depreciacao.php';
        header('Location: ' . $back, true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /fin/depreciacao.php', true, 303);
    exit;
}

// =========================================================================
// GET — modo (LISTA ou DETALHE) + dados
// =========================================================================
$itemSel = isset($_GET['item']) ? (int) $_GET['item'] : 0;
$fNome   = trim((string) ($_GET['nome'] ?? ''));

$modo = ($itemSel > 0) ? 'detalhe' : 'lista';

// Item selecionado (modo detalhe)
$itemAtual = null;
$itensDeps = [];
$itemEsgotado = false;
$valorTotalIni = 0.0;
if ($modo === 'detalhe') {
    $itemAtual = _dep_getPatrimonioComResponsavel($itemSel);
    if ($itemAtual === false) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Item não encontrado.'];
        header('Location: /fin/depreciacao.php', true, 303);
        exit;
    }
    $itensDeps = listaPatDepreciacao($itemSel);
    if (!is_array($itensDeps)) $itensDeps = [];
    usort($itensDeps, static function ($a, $b) {
        $cmp = strcmp((string) ($a['dt'] ?? ''), (string) ($b['dt'] ?? ''));
        if ($cmp !== 0) return $cmp;
        return (int) ($a['ID'] ?? 0) <=> (int) ($b['ID'] ?? 0);
    });

    $calc = _dep_calcularAtual($itemAtual, $itensDeps);
    $itemAtual['_qtdAtual']        = $calc['qtdAtual'];
    $itemAtual['_valorAtual']      = $calc['valorAtual'];
    $itemAtual['_valorTotalAtual'] = $calc['valorTotalAtual'];
    $valorTotalIni = (int) $itemAtual['qtdIni'] * (float) $itemAtual['valorIni'];

    $itemEsgotado = ($itemAtual['_qtdAtual'] <= 0 || $itemAtual['_valorTotalAtual'] <= 0);
}

// Lista de depreciações (modo LISTA) — dt DESC, filtro por nome
// + estado ATUAL de cada item via _dep_calcularAtual() (subquery per item)
$listaDep = [];
if ($modo === 'lista') {
    try {
        $sql = 'SELECT d.ID, d.idPatrimonio, d.dpQtd, d.dpValor, d.dt,
                       p.nome AS itemNome, p.unit AS itemUnit, p.categoria AS itemCategoria,
                       p.qtdIni AS itemQtdIni, p.valorIni AS itemValorIni,
                       p.situacao AS itemSituacao
                  FROM fin_pat_depreciacao d
                  INNER JOIN fin_patrimonio p ON p.ID = d.idPatrimonio
                 WHERE 1=1';
        $params = [];
        if ($fNome !== '') {
            $sql .= ' AND p.nome LIKE :b';
            $params[':b'] = '%' . $fNome . '%';
        }
        $sql .= ' ORDER BY d.dt DESC, d.ID DESC';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $listaDep = $stmt->fetchAll();

        // Para cada linha, busca o estado ATUAL do item (última depreciação
        // ou qtdIni/valorIni) — não o d.atualQtd/atualValor da linha exibida
        foreach ($listaDep as &$row) {
            $idPat = (int) $row['idPatrimonio'];
            $pat = getPatrimonio($idPat);
            if ($pat === false) {
                $row['_qtdAtual']   = 0;
                $row['_valorAtual'] = 0.0;
                continue;
            }
            $deps = listaPatDepreciacao($idPat);
            if (!is_array($deps)) $deps = [];
            $calc = _dep_calcularAtual($pat, $deps);
            $row['_qtdAtual']   = $calc['qtdAtual'];
            $row['_valorAtual'] = $calc['valorAtual'];
            $row['_patrimonioAtivo'] = ((string) ($pat['situacao'] ?? '') === 'Ativo');
        }
        unset($row);
    } catch (PDOException $e) {
        app_log('[depreciacao::lista] ' . $e->getMessage(), 'ERRO');
        $listaDep = [];
    }
}

// Itens disponíveis para o dialog "Depreciar Item" (só com saldo)
$itensDisponiveis = [];
if ($podeEditar) {
    $itensDisponiveis = _dep_itensDisponiveis(true);
}

// Categorias existentes (para o dialog "Depreciação Automática")
$categoriasAuto = [];
if ($podeEditar) {
    try {
        $stmt = db()->query(
            "SELECT DISTINCT categoria
               FROM fin_patrimonio
              WHERE categoria IS NOT NULL AND categoria <> ''
              ORDER BY categoria ASC"
        );
        while ($r = $stmt->fetch()) {
            $categoriasAuto[] = (string) $r['categoria'];
        }
    } catch (PDOException $e) {
        app_log('[depreciacao::categoriasAuto] ' . $e->getMessage(), 'ERRO');
    }
}

// Todos os itens (para o dialog "Mudar Status")
$todosItens = [];
if ($podeEditar) {
    $todosItens = _dep_todosItens();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Depreciação — Financeiro — FBAF';
$activeNav = 'fin';
require_once __DIR__ . '/../lay/cabecalho.php';
fin_render_css();
?>

<style>
    .dep-submenu {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
        margin-bottom: 16px;
    }
    .dep-esgotado { color: #b91c1c !important; }

    .dep-dialog {
        border: none;
        border-radius: 8px;
        padding: 20px;
        max-width: 560px;
        width: calc(100% - 32px);
        box-shadow: 0 10px 30px rgba(0,0,0,.2);
    }
    .dep-dialog::backdrop { background: rgba(0,0,0,.5); }
    .dep-dialog h2 { margin-top: 0; }
    .dep-dialog-actions { display: flex; gap: 10px; justify-content: flex-end; margin-top: 16px; }

    .dep-info-box {
        margin-top: 12px; padding: 14px 16px;
        background: #f8fafc; border: 1px solid #e2e5ea; border-radius: 8px;
    }
    .dep-info-grid {
        display: grid;
        grid-template-columns: 160px 1fr;
        gap: 6px 12px;
        font-size: .92rem;
    }
    .dep-info-grid dt { color: #64748b; font-weight: 600; }
    .dep-info-grid dd { margin: 0; color: #1f2933; }

    .dep-form-box {
        margin-top: 16px;
        padding: 16px;
        background: #fffbeb;
        border: 1px solid #fde68a;
        border-radius: 8px;
    }
    .dep-form-box h3 {
        margin: 0 0 10px;
        font-size: 1rem;
        color: #92400e;
    }
    .dep-form-grid {
        display: grid;
        grid-template-columns: 1fr 1fr 1fr;
        gap: 12px;
    }
    @media (max-width: 640px) {
        .dep-form-grid { grid-template-columns: 1fr; }
        .dep-info-grid { grid-template-columns: 1fr; }
    }
    .dep-form-acoes {
        display: flex;
        gap: 10px;
        justify-content: flex-end;
        margin-top: 14px;
    }

    .dep-acoes { display: inline-flex; gap: 4px; justify-content: flex-end; }
    .dep-btn-icon {
        display: inline-flex; align-items: center; gap: 4px; padding: 4px 8px;
        font-size: .78rem; border-radius: 4px; border: 1px solid #e2e5ea;
        background: #fff; color: #1e3a5f; cursor: pointer; text-decoration: none;
    }
    .dep-btn-icon:hover { background: #f1f5f9; text-decoration: none; }
    .dep-btn-icon.danger { color: #b91c1c; border-color: #fecaca; }
    .dep-btn-icon.danger:hover { background: #fef2f2; }

    .dep-tag-esgotado {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 10px;
        font-size: .72rem;
        font-weight: 700;
        background: #fef2f2;
        color: #991b1b;
    }
    .dep-tag-situacao {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 10px;
        font-size: .72rem;
        font-weight: 700;
        background: #f1f5f9;
        color: #475569;
    }

    .dep-item-link {
        color: inherit;
        text-decoration: none;
    }
    .dep-item-link:hover {
        color: #1d4ed8;
        text-decoration: underline;
    }
</style>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<!-- ============================ TOPO / SUB-MENU ============================ -->
<section class="card">
    <?php fin_render_menu('/fin/patrimonio.php'); ?>

    <div class="dep-submenu">
        <?php if ($podeEditar): ?>
            <button type="button" class="btn" onclick="abrirDialogItem()">📉 Depreciar Item</button>
            <button type="button" class="btn btn-secondary" onclick="abrirDialogAuto()">⚙ Depreciação Automática</button>
            <button type="button" class="btn btn-secondary" onclick="abrirDialogStatus()">🔁 Mudar Status</button>
        <?php endif; ?>
        <a href="/fin/patrimonio.php" class="btn btn-secondary">← Voltar</a>
    </div>
</section>

<?php if ($modo === 'lista'): ?>

    <!-- ============================ FILTRO ============================ -->
    <section class="card">
        <h2 style="margin-top:0;">Filtro</h2>
        <form method="get" action="/fin/depreciacao.php">
            <div class="fin-filtros-campos">
                <div class="form-field">
                    <label for="f-nome">Nome do item</label>
                    <input type="text" id="f-nome" name="nome"
                           value="<?= htmlspecialchars($fNome, ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="Buscar por nome...">
                </div>
            </div>
            <div class="fin-filtros-acoes">
                <button type="submit" class="btn">Filtrar</button>
                <a href="/fin/depreciacao.php" class="btn btn-secondary">Limpar</a>
            </div>
        </form>
    </section>

    <!-- ============================ LISTA DE DEPRECIAÇÕES ============================ -->
    <section class="card">
        <h2 class="pat-bloco-titulo" style="margin-top:0;">
            Depreciações
            <span class="cont" style="font-size:.82rem; font-weight:normal; color:#64748b; margin-left:6px;">
                (<?= count($listaDep) ?> registro(s))
            </span>
        </h2>

        <?php if (empty($listaDep)): ?>
            <p class="muted" style="margin:0;">Nenhuma depreciação registrada<?= $fNome !== '' ? ' com o filtro atual.' : '.' ?></p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th style="width:110px;">Data</th>
                        <th>Item</th>
                        <th style="width:80px; text-align:right;">Qtd depr.</th>
                        <th style="width:110px; text-align:right;">Valor depr.</th>
                        <th style="width:90px; text-align:right;">Qtd atual</th>
                        <th style="width:120px; text-align:right;">Valor atual</th>
                        <?php if ($podeEditar): ?><th style="width:130px; text-align:right;">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($listaDep as $d):
                        $id       = (int) $d['ID'];
                        $idPat    = (int) $d['idPatrimonio'];
                        $dt       = (string) ($d['dt'] ?? '');
                        $dtFmt    = $dt !== '' ? date('d/m/Y', strtotime($dt)) : '—';
                        $nomeItem = (string) ($d['itemNome'] ?? '—');
                        $dpQtd    = (int) ($d['dpQtd'] ?? 0);
                        $dpValor  = (float) ($d['dpValor'] ?? 0);
                        $atQtd    = (int) ($d['_qtdAtual'] ?? 0);
                        $atValor  = (float) ($d['_valorAtual'] ?? 0);
                        $patAtivo = (bool) ($d['_patrimonioAtivo'] ?? false);
                        $esgotado = ($atQtd <= 0 || $atValor <= 0);
                        // Vermelho só quando o ITEM está ativo e esgotado (para
                        // chamar atenção e permitir mudar o status)
                        $mostrarVermelho = $esgotado && $patAtivo;
                        $cls = $mostrarVermelho ? ' class="dep-esgotado"' : '';
                    ?>
                        <tr<?= $cls ?>>
                            <td><?= htmlspecialchars($dtFmt, ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <a href="/fin/depreciacao.php?item=<?= $idPat ?>"
                                   class="dep-item-link"
                                   title="Ver detalhes do item">
                                    <?= htmlspecialchars($nomeItem, ENT_QUOTES, 'UTF-8') ?>
                                </a>
                                <?php if ($mostrarVermelho): ?>
                                    <span class="dep-tag-esgotado" style="margin-left:6px;">esgotado</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:right; white-space:nowrap;"><?= $dpQtd ?></td>
                            <td style="text-align:right; white-space:nowrap;">
                                R$ <?= number_format($dpValor, 2, ',', '.') ?>
                            </td>
                            <td style="text-align:right; white-space:nowrap;"><?= $atQtd ?></td>
                            <td style="text-align:right; white-space:nowrap;">
                                R$ <?= number_format($atValor, 2, ',', '.') ?>
                            </td>
                            <?php if ($podeEditar): ?>
                                <td style="text-align:right; white-space:nowrap;">
                                    <?php if ($mostrarVermelho): ?>
                                        <button type="button" class="dep-btn-icon"
                                                data-id="<?= $idPat ?>"
                                                onclick="abrirDialogStatusParaItem(<?= $idPat ?>)"
                                                title="Mudar situação do item">🔁 Mudar Status</button>
                                    <?php else: ?>
                                        <span class="muted" style="font-size:.75rem;">—</span>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p class="muted" style="font-size:.82rem; margin:10px 0 0;">
                Colunas <strong>Qtd atual / Valor atual</strong> mostram o estado ATUAL
                do item (última depreciação ou valor inicial).
                Linhas em <strong style="color:#b91c1c;">vermelho</strong> indicam item ativo com
                quantidade ou valor zerado — clique em "Mudar Status" para inativar/baixar.
            </p>
        <?php endif; ?>
    </section>

<?php else: // ============================ MODO DETALHE ============================ ?>

    <!-- ============================ ITEM + DEPRECIAÇÕES ============================ -->
    <section class="card">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap; margin-bottom:10px;">
            <div style="flex:1; min-width:200px;">
                <h1 style="margin-bottom:4px;"><?= htmlspecialchars((string) ($itemAtual['nome'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></h1>
                <p class="muted" style="margin:0;">Detalhes e histórico de depreciações.</p>
            </div>
            <a href="/fin/depreciacao.php" class="btn btn-secondary btn-sm">← Voltar à lista</a>
        </div>

        <div class="dep-info-box">
            <dl class="dep-info-grid">
                <dt>Nome</dt>
                <dd><?= htmlspecialchars((string) ($itemAtual['nome'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd>

                <dt>Categoria</dt>
                <dd><?= htmlspecialchars((string) ($itemAtual['categoria'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd>

                <dt>Responsável</dt>
                <dd>
                    <?php
                    $respNome = '';
                    if (!empty($itemAtual['usuarioCurto'])) {
                        $respNome = (string) $itemAtual['usuarioCurto'];
                        if (!empty($itemAtual['usuarioNome'])) {
                            $respNome .= ' — ' . $itemAtual['usuarioNome'];
                        }
                    } elseif (!empty($itemAtual['usuarioNome'])) {
                        $respNome = (string) $itemAtual['usuarioNome'];
                    } else {
                        $respNome = '#' . (int) ($itemAtual['idUsuario'] ?? 0);
                    }
                    ?>
                    <?= htmlspecialchars($respNome, ENT_QUOTES, 'UTF-8') ?>
                </dd>

                <dt>Tipo</dt>
                <dd><?= htmlspecialchars(patrimonio_tipoLabel((string) ($itemAtual['tipo'] ?? '')), ENT_QUOTES, 'UTF-8') ?></dd>

                <dt>Unidade</dt>
                <dd><?= htmlspecialchars((string) ($itemAtual['unit'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd>

                <dt>Quantidade inicial</dt>
                <dd><?= (int) ($itemAtual['qtdIni'] ?? 0) ?></dd>

                <dt>Valor unitário inicial</dt>
                <dd>R$ <?= number_format((float) ($itemAtual['valorIni'] ?? 0), 2, ',', '.') ?></dd>

                <dt>Valor inicial total</dt>
                <dd><strong>R$ <?= number_format($valorTotalIni, 2, ',', '.') ?></strong>
                    <span class="muted" style="font-size:.82rem;">(qtdIni × valorIni)</span>
                </dd>

                <dt>Quantidade atual</dt>
                <dd>
                    <strong><?= (int) ($itemAtual['_qtdAtual'] ?? 0) ?></strong>
                    <?php if ((int) ($itemAtual['_qtdAtual'] ?? 0) <= 0): ?>
                        <span class="dep-tag-esgotado" style="margin-left:6px;">esgotado</span>
                    <?php endif; ?>
                </dd>

                <dt>Valor unitário atual</dt>
                <dd>
                    <strong>R$ <?= number_format((float) ($itemAtual['_valorAtual'] ?? 0), 2, ',', '.') ?></strong>
                    <?php if ((float) ($itemAtual['_valorAtual'] ?? 0) <= 0): ?>
                        <span class="dep-tag-esgotado" style="margin-left:6px;">esgotado</span>
                    <?php endif; ?>
                </dd>

                <dt>Valor total atual</dt>
                <dd>
                    <strong>R$ <?= number_format((float) ($itemAtual['_valorTotalAtual'] ?? 0), 2, ',', '.') ?></strong>
                    <span class="muted" style="font-size:.82rem;">(qtdAtual × valorAtual)</span>
                </dd>

                <dt>Situação</dt>
                <dd>
                    <span class="dep-tag-situacao"><?= htmlspecialchars((string) ($itemAtual['situacao'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></span>
                </dd>
            </dl>
        </div>
    </section>

    <!-- ============================ HISTÓRICO (dt ASC) ============================ -->
    <section class="card">
        <h2 style="margin-top:0;">Histórico de depreciações</h2>

        <?php if (empty($itensDeps)): ?>
            <p class="muted" style="margin:0;">Nenhuma depreciação registrada para este item ainda.</p>
        <?php else:
            $totalDeps = count($itensDeps);
        ?>
            <table class="table">
                <thead>
                    <tr>
                        <th style="width:120px;">Data</th>
                        <th style="width:100px; text-align:right;">Qtd depreciada</th>
                        <th style="width:140px; text-align:right;">Valor depreciado</th>
                        <th style="width:100px; text-align:right;">Qtd atual</th>
                        <th style="width:140px; text-align:right;">Valor atual</th>
                        <?php if ($podeEditar): ?><th style="width:90px; text-align:right;">Ações</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($itensDeps as $idx => $d):
                        $id      = (int) $d['ID'];
                        $dt      = (string) ($d['dt'] ?? '');
                        $dtFmt   = $dt !== '' ? date('d/m/Y', strtotime($dt)) : '—';
                        $dpQtd   = (int) ($d['dpQtd'] ?? 0);
                        $dpValor = (float) ($d['dpValor'] ?? 0);
                        $atQtd   = (int) ($d['atualQtd'] ?? 0);
                        $atValor = (float) ($d['atualValor'] ?? 0);
                        $esgotado = ($atQtd <= 0 || $atValor <= 0);
                        $cls      = $esgotado ? ' class="dep-esgotado"' : '';
                        $ehUltima = ($idx === $totalDeps - 1);
                    ?>
                        <tr<?= $cls ?>>
                            <td><?= htmlspecialchars($dtFmt, ENT_QUOTES, 'UTF-8') ?></td>
                            <td style="text-align:right; white-space:nowrap;"><?= $dpQtd ?></td>
                            <td style="text-align:right; white-space:nowrap;">
                                R$ <?= number_format($dpValor, 2, ',', '.') ?>
                            </td>
                            <td style="text-align:right; white-space:nowrap;"><?= $atQtd ?></td>
                            <td style="text-align:right; white-space:nowrap;">
                                R$ <?= number_format($atValor, 2, ',', '.') ?>
                            </td>
                            <?php if ($podeEditar): ?>
                                <td style="text-align:right; white-space:nowrap;">
                                    <?php if ($ehUltima): ?>
                                        <div class="dep-acoes">
                                            <button type="button" class="dep-btn-icon"
                                                    data-dep-id="<?= $id ?>"
                                                    data-dep-idpat="<?= $itemSel ?>"
                                                    data-dep-dt="<?= htmlspecialchars($dt, ENT_QUOTES, 'UTF-8') ?>"
                                                    data-dep-qtd="<?= $dpQtd ?>"
                                                    data-dep-valor="<?= htmlspecialchars(number_format($dpValor, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                                                    onclick="abrirEditarDep(this)">✏</button>
                                            <form method="post" style="display:inline;"
                                                  onsubmit="return confirm('Apagar a depreciação ID <?= $id ?>?\n\nEsta é a última depreciação do item. Removê-la restaura o estado anterior.');">
                                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="action" value="apagar">
                                                <input type="hidden" name="id" value="<?= $id ?>">
                                                <input type="hidden" name="idPatrimonio" value="<?= $itemSel ?>">
                                                <button type="submit" class="dep-btn-icon danger">🗑</button>
                                            </form>
                                        </div>
                                    <?php else: ?>
                                        <span class="muted" style="font-size:.75rem;">—</span>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p class="muted" style="font-size:.82rem; margin:10px 0 0;">
                Só a última depreciação pode ser editada ou removida —
                alterar linhas anteriores quebraria os valores em cascata.
            </p>
        <?php endif; ?>
    </section>

    <!-- ============================ FORM DE NOVA DEPRECIAÇÃO ============================ -->
    <?php if ($podeEditar && !$itemEsgotado): ?>
        <section class="card dep-form-box">
            <h3>Registrar nova depreciação</h3>
            <p class="muted" style="font-size:.85rem; margin:0 0 10px;">
                Informe a <strong>quantidade</strong> e/ou o <strong>valor</strong> a depreciar.
                Pode preencher só um dos dois (o outro fica 0).
            </p>

            <form method="post">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="depreciar">
                <input type="hidden" name="idPatrimonio" value="<?= (int) $itemSel ?>">

                <div class="dep-form-grid">
                    <div class="form-field">
                        <label for="dep-dt">Data da depreciação *</label>
                        <input type="date" id="dep-dt" name="dt" required
                               value="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="form-field">
                        <label for="dep-qtd">Quantidade a depreciar</label>
                        <input type="number" id="dep-qtd" name="dpQtd"
                               min="0" step="1" placeholder="0"
                               max="<?= (int) $itemAtual['_qtdAtual'] ?>">
                        <p class="muted" style="font-size:.78rem; margin:4px 0 0;">
                            Máximo: <?= (int) $itemAtual['_qtdAtual'] ?>
                        </p>
                    </div>
                    <div class="form-field">
                        <label for="dep-valor">Valor unitário a depreciar (R$)</label>
                        <input type="text" id="dep-valor" name="dpValor"
                               inputmode="decimal" placeholder="0,00">
                        <p class="muted" style="font-size:.78rem; margin:4px 0 0;">
                            Máximo: R$ <?= number_format((float) ($itemAtual['_valorAtual'] ?? 0), 2, ',', '.') ?>
                            (valor unitário atual)
                        </p>
                    </div>
                </div>

                <div class="dep-form-acoes">
                    <a href="/fin/depreciacao.php" class="btn btn-secondary">Cancelar</a>
                    <button type="submit" class="btn">Depreciar</button>
                </div>
            </form>
        </section>
    <?php elseif ($podeEditar && $itemEsgotado): ?>
        <section class="card">
            <p class="muted" style="margin:0;">
                <strong>Item esgotado.</strong> A quantidade ou o valor já chegaram a zero — não é possível registrar novas depreciações.
                <?php if ((string) ($itemAtual['situacao'] ?? '') === 'Ativo'): ?>
                    Use o botão <strong>🔁 Mudar Status</strong> no topo para inativar/baixar.
                <?php endif; ?>
            </p>
        </section>
    <?php endif; ?>

<?php endif; ?>

<!-- ============================ DIALOG: ESCOLHER ITEM ============================ -->
<?php if ($podeEditar): ?>
<dialog id="dialog-item" class="dep-dialog">
    <form method="get" action="/fin/depreciacao.php" id="form-item">
        <h2>Depreciar Item</h2>
        <p class="muted" style="font-size:.85rem; margin-top:0;">
            Selecione um item com saldo disponível (qtd > 0 e valor > 0).
        </p>

        <?php if (empty($itensDisponiveis)): ?>
            <p class="muted">Nenhum item disponível para depreciação.</p>
            <div class="dep-dialog-actions">
                <button type="button" class="btn btn-secondary" onclick="fecharDialogItem()">Cancelar</button>
            </div>
        <?php else: ?>
            <div class="form-field">
                <label for="dep-item">Item *</label>
                <select id="dep-item" name="item" required>
                    <option value="">— Selecione —</option>
                    <?php foreach ($itensDisponiveis as $p):
                        $idP   = (int) $p['ID'];
                        $nomeP = (string) ($p['nome'] ?? '—');
                        $qtdP  = (int) ($p['_qtdAtual'] ?? 0);
                        $valP  = (float) ($p['_valorTotalAtual'] ?? 0);
                    ?>
                        <option value="<?= $idP ?>">
                            <?= htmlspecialchars($nomeP, ENT_QUOTES, 'UTF-8') ?>
                            (<?= $qtdP ?> · R$ <?= number_format($valP, 2, ',', '.') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="dep-dialog-actions">
                <button type="button" class="btn btn-secondary" onclick="fecharDialogItem()">Cancelar</button>
                <button type="submit" class="btn">Depreciar</button>
            </div>
        <?php endif; ?>
    </form>
</dialog>

<!-- ============================ DIALOG: DEPRECIAÇÃO AUTOMÁTICA ============================ -->
<dialog id="dialog-auto" class="dep-dialog">
    <form method="get" action="/fin/depreciacao_auto.php" id="form-auto">
        <h2>Depreciação Automática</h2>
        <p class="muted" style="font-size:.85rem; margin-top:0;">
            Escolha a categoria — os itens daquela categoria serão listados com opção de
            seleção para depreciação em massa.
        </p>

        <?php if (empty($categoriasAuto)): ?>
            <p class="muted">Nenhuma categoria cadastrada em fin_patrimonio.</p>
            <div class="dep-dialog-actions">
                <button type="button" class="btn btn-secondary" onclick="fecharDialogAuto()">Cancelar</button>
            </div>
        <?php else: ?>
            <div class="form-field">
                <label for="auto-categoria">Categoria *</label>
                <select id="auto-categoria" name="categoria" required>
                    <option value="">— Selecione —</option>
                    <?php foreach ($categoriasAuto as $cat): ?>
                        <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="dep-dialog-actions">
                <button type="button" class="btn btn-secondary" onclick="fecharDialogAuto()">Cancelar</button>
                <button type="submit" class="btn">Ir para depreciação</button>
            </div>
        <?php endif; ?>
    </form>
</dialog>

<!-- ============================ DIALOG: MUDAR STATUS ============================ -->
<dialog id="dialog-status" class="dep-dialog">
    <form method="post" id="form-status">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="mudar_status">
        <input type="hidden" name="origem" value="<?= $modo === 'detalhe' ? 'detalhe' : 'lista' ?>">

        <h2>Mudar Status</h2>
        <p class="muted" style="font-size:.85rem; margin-top:0;">
            Altera a situação do item. Baixado e Sem Estoque disparam depreciação
            automática para zerar o valor/quantidade, se ainda houver saldo.
        </p>

        <?php if (empty($todosItens)): ?>
            <p class="muted">Nenhum item cadastrado em fin_patrimonio.</p>
            <div class="dep-dialog-actions">
                <button type="button" class="btn btn-secondary" onclick="fecharDialogStatus()">Cancelar</button>
            </div>
        <?php else: ?>
            <div class="form-field">
                <label for="status-item">Item *</label>
                <select id="status-item" name="idPatrimonio" required>
                    <option value="">— Selecione —</option>
                    <?php foreach ($todosItens as $p):
                        $idP   = (int) $p['ID'];
                        $nomeP = (string) ($p['nome'] ?? '—');
                        $sitP  = (string) ($p['situacao'] ?? '—');
                    ?>
                        <option value="<?= $idP ?>">
                            <?= htmlspecialchars($nomeP, ENT_QUOTES, 'UTF-8') ?>
                            (<?= htmlspecialchars($sitP, ENT_QUOTES, 'UTF-8') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                <div class="form-field">
                    <label for="status-dt">Data *</label>
                    <input type="date" id="status-dt" name="dt" required value="<?= date('Y-m-d') ?>">
                </div>
                <div class="form-field">
                    <label for="status-situacao">Nova situação *</label>
                    <select id="status-situacao" name="situacao" required>
                        <option value="">— Selecione —</option>
                        <?php foreach (PATRIMONIO_SITUACOES as $s): ?>
                            <option value="<?= htmlspecialchars($s, ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($s, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <p class="muted" style="font-size:.82rem; margin:6px 0 0;">
                <strong>Baixado</strong> → zera o valor unitário atual (cria depreciação).
                <strong>Sem Estoque</strong> → zera a quantidade atual (cria depreciação).
                Outras situações → só altera o campo.
            </p>

            <div class="dep-dialog-actions">
                <button type="button" class="btn btn-secondary" onclick="fecharDialogStatus()">Cancelar</button>
                <button type="submit" class="btn"
                        onclick="return confirm('Confirmar a mudança de situação?\n\nBaixado/Sem Estoque podem gerar depreciação automática.');">
                    Salvar
                </button>
            </div>
        <?php endif; ?>
    </form>
</dialog>

<!-- ============================ DIALOG: EDITAR DEPRECIAÇÃO ============================ -->
<dialog id="dialog-editar-dep" class="dep-dialog">
    <form method="post" id="form-editar-dep">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="id" id="edep-id" value="">
        <input type="hidden" name="idPatrimonio" id="edep-idpat" value="">

        <h2 id="edep-titulo">Editar depreciação</h2>

        <div class="dep-form-grid" style="grid-template-columns:1fr 1fr 1fr;">
            <div class="form-field">
                <label for="edep-dt">Data *</label>
                <input type="date" id="edep-dt" name="dt" required>
            </div>
            <div class="form-field">
                <label for="edep-qtd">Qtd depreciada *</label>
                <input type="number" id="edep-qtd" name="dpQtd" required min="0" step="1">
            </div>
            <div class="form-field">
                <label for="edep-valor">Valor unitário depreciado (R$) *</label>
                <input type="text" id="edep-valor" name="dpValor" required inputmode="decimal">
            </div>
        </div>

        <div class="dep-dialog-actions">
            <button type="button" class="btn btn-secondary" onclick="fecharDialogEditarDep()">Cancelar</button>
            <button type="submit" class="btn">Salvar</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<script>
function abrirDialogItem() {
    var d = document.getElementById('dialog-item');
    if (!d) return;
    var sel = document.getElementById('dep-item');
    if (sel) sel.value = '';
    d.showModal();
}
function fecharDialogItem() {
    var d = document.getElementById('dialog-item');
    if (d) d.close();
}

function abrirDialogAuto() {
    var d = document.getElementById('dialog-auto');
    if (!d) return;
    var sel = document.getElementById('auto-categoria');
    if (sel) sel.value = '';
    d.showModal();
}
function fecharDialogAuto() {
    var d = document.getElementById('dialog-auto');
    if (d) d.close();
}

function abrirDialogStatus() {
    var d = document.getElementById('dialog-status');
    if (!d) return;
    var sel = document.getElementById('status-item');
    if (sel) sel.value = '';
    var sit = document.getElementById('status-situacao');
    if (sit) sit.value = '';
    var dt = document.getElementById('status-dt');
    if (dt) dt.value = new Date().toISOString().slice(0, 10);
    d.showModal();
}
function abrirDialogStatusParaItem(idPatrimonio) {
    var d = document.getElementById('dialog-status');
    if (!d) return;
    var sel = document.getElementById('status-item');
    if (sel) sel.value = String(idPatrimonio);
    var sit = document.getElementById('status-situacao');
    if (sit) sit.value = '';
    var dt = document.getElementById('status-dt');
    if (dt) dt.value = new Date().toISOString().slice(0, 10);
    d.showModal();
}
function fecharDialogStatus() {
    var d = document.getElementById('dialog-status');
    if (d) d.close();
}

function abrirEditarDep(btn) {
    var d = btn.dataset;
    document.getElementById('edep-id').value       = d.depId || '';
    document.getElementById('edep-idpat').value    = d.depIdpat || '';
    document.getElementById('edep-dt').value       = d.depDt || '';
    document.getElementById('edep-qtd').value      = d.depQtd || 0;
    document.getElementById('edep-valor').value    = (d.depValor || '0.00').replace('.', ',');
    document.getElementById('edep-titulo').textContent = 'Editar depreciação #' + (d.depId || '');
    document.getElementById('dialog-editar-dep').showModal();
}
function fecharDialogEditarDep() {
    var d = document.getElementById('dialog-editar-dep');
    if (d) d.close();
}
</script>

<?php
require_once __DIR__ . '/../lay/rodape.php';