<?php
// =========================================================================
// /fin/fn_patrimonio.php — CRUD do módulo Patrimônio
//
// Tabelas tratadas:
//   fin_patrimonio       (item: responsável, idMovimento, categoria, tipo,
//                         modo, unit, nome, dtIni, qtdIni, valorIni, situacao)
//   fin_pat_depreciacao  (histórico de depreciação — acumulado por data)
//   fin_pat_doc          (documentos/fotos vinculados ao item)
//
// MODELO DE CÁLCULO:
//   - valorIni é o VALOR UNITÁRIO inicial (não o total).
//   - Sem depreciação anterior:
//       atualQtd   = qtdIni   − dpQtd
//       atualValor = valorIni − dpValor
//   - Com depreciação anterior (última linha):
//       atualQtd   = ultima.atualQtd   − dpQtd
//       atualValor = ultima.atualValor − dpValor
//   - Valor total atual = atualQtd × atualValor
//   - Valor total inicial = qtdIni × valorIni
//
// NOVO — idMovimento:
//   - Coluna idMovimento (nullable) aponta para fin_movimento.ID —
//     vínculo entre o item de patrimônio e o lançamento financeiro
//     (compra, doação lançada, etc.).
//   - NÃO é auto-referência. É uma FK opcional.
//   - Pode ser NULL (item sem movimento associado).
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';

// -------------------------------------------------------------------------
// Constantes
// -------------------------------------------------------------------------

const PATRIMONIO_RESPONSAVEL_FEDERACAO = 1003;

const PATRIMONIO_CAMPOS = [
    'idUsuario', 'idMovimento', 'categoria', 'tipo', 'modo', 'unit', 'nome',
    'dtIni', 'qtdIni', 'valorIni', 'situacao',
];

const PATRIMONIO_SITUACOES = [
    'Ativo', 'Avariado', 'Inativo', 'Baixado', 'Perdido', 'Sem Estoque',
];

const PATRIMONIO_TIPOS = ['consumo', 'duravel'];

const PATRIMONIO_MODOS = ['doacao', 'compra'];

const PAT_DEP_CAMPOS = [
    'idPatrimonio', 'dpQtd', 'dpValor', 'dt', 'atualQtd', 'atualValor',
];

const PAT_DOC_CAMPOS = [
    'idPatrimonio', 'foto1', 'foto2', 'foto3', 'foto4', 'foto5', 'nota',
];

// =========================================================================
// Helpers genéricos (whitelist + placeholders)
// =========================================================================

function _pat_grava(string $tabela, array $dados, array $whitelist)
{
    $dados = array_intersect_key($dados, array_flip($whitelist));
    if (empty($dados)) return false;
    foreach ($dados as $k => $v) {
        if ($v === '') $dados[$k] = null;
    }
    $cols = array_keys($dados);
    $ph   = array_map(static fn($c) => ':' . $c, $cols);
    $sql  = 'INSERT INTO ' . $tabela . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

    try {
        $pdo  = db();
        $stmt = $pdo->prepare($sql);
        $params = [];
        foreach ($dados as $c => $v) $params[':' . $c] = $v;
        $stmt->execute($params);
        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::_pat_grava(' . $tabela . ')] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function _pat_atualiza(string $tabela, int $id, array $dados, array $whitelist): bool
{
    $dados = array_intersect_key($dados, array_flip($whitelist));
    if (empty($dados)) return true;
    foreach ($dados as $k => $v) {
        if ($v === '') $dados[$k] = null;
    }
    $sets   = [];
    $params = [':ID' => $id];
    foreach ($dados as $c => $v) {
        $sets[] = "$c = :$c";
        $params[":$c"] = $v;
    }
    $sql = 'UPDATE ' . $tabela . ' SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
    try {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::_pat_atualiza(' . $tabela . ')] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function _pat_apaga(string $tabela, int $id): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM ' . $tabela . ' WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::_pat_apaga(' . $tabela . ')] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// Helpers de apoio
// =========================================================================

function patrimonio_responsavelPadrao(): int
{
    return PATRIMONIO_RESPONSAVEL_FEDERACAO;
}

function patrimonio_situacaoLabel(string $s): string
{
    return $s !== '' ? ucfirst(strtolower($s)) : '—';
}

function patrimonio_modoLabel(?string $modo): string
{
    $m = strtolower(trim((string) $modo));
    if ($m === 'doacao') return 'Doação';
    if ($m === 'compra') return 'Compra';
    return '—';
}

function patrimonio_tipoLabel(?string $tipo): string
{
    $t = strtolower(trim((string) $tipo));
    if ($t === 'consumo') return 'Consumo';
    if ($t === 'duravel') return 'Durável';
    return '—';
}

// =========================================================================
// fin_patrimonio — CRUD
// =========================================================================

function getPatrimonio(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, idUsuario, idMovimento, categoria, tipo, modo, unit, nome,
                    dtIni, qtdIni, valorIni, situacao
               FROM fin_patrimonio
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::getPatrimonio] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function listaPatrimonio(
    ?string $busca = null,
    ?string $situacao = null,
    ?int $idUsuario = null,
    ?string $categoria = null,
    ?string $tipo = null,
    ?string $modo = null
) {
    try {
        $sql = 'SELECT p.ID, p.idUsuario, p.idMovimento, p.categoria, p.tipo, p.modo, p.unit, p.nome,
                       p.dtIni, p.qtdIni, p.valorIni, p.situacao,
                       u.nome  AS usuarioNome,
                       u.curto AS usuarioCurto
                  FROM fin_patrimonio p
                  LEFT JOIN cad_usuario u ON u.ID = p.idUsuario
                 WHERE 1=1';
        $params = [];

        if ($busca !== null && trim($busca) !== '') {
            $sql .= ' AND (p.nome LIKE :b1 OR p.categoria LIKE :b2 OR p.unit LIKE :b3)';
            $needle = '%' . trim($busca) . '%';
            $params[':b1'] = $needle;
            $params[':b2'] = $needle;
            $params[':b3'] = $needle;
        }
        if ($situacao !== null && $situacao !== '') {
            $sql .= ' AND p.situacao = :s';
            $params[':s'] = $situacao;
        }
        if ($idUsuario !== null) {
            $sql .= ' AND p.idUsuario = :u';
            $params[':u'] = $idUsuario;
        }
        if ($categoria !== null && $categoria !== '') {
            $sql .= ' AND p.categoria = :c';
            $params[':c'] = $categoria;
        }
        if ($tipo !== null && $tipo !== '') {
            $sql .= ' AND p.tipo = :t';
            $params[':t'] = $tipo;
        }
        if ($modo !== null && $modo !== '') {
            $sql .= ' AND p.modo = :m';
            $params[':m'] = $modo;
        }

        $sql .= ' ORDER BY p.nome ASC, p.ID ASC';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::listaPatrimonio] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Insere um novo patrimônio.
 *
 * idMovimento é opcional (nullable) — se vier 0/'', grava NULL.
 * Se vier preenchido, precisa existir em fin_movimento (validação
 * fica a cargo do chamador — aqui só gravamos).
 */
function gravaPatrimonio(array $dados)
{
    try {
        if (!isset($dados['idUsuario']) || (int) $dados['idUsuario'] <= 0) {
            $dados['idUsuario'] = PATRIMONIO_RESPONSAVEL_FEDERACAO;
        }
        if (!isset($dados['situacao']) || $dados['situacao'] === '') {
            $dados['situacao'] = 'Ativo';
        }
        if (!isset($dados['qtdIni']) || $dados['qtdIni'] === '') {
            $dados['qtdIni'] = 1;
        }
        if (!isset($dados['valorIni']) || $dados['valorIni'] === '') {
            $dados['valorIni'] = 0.00;
        }

        $nome = trim((string) ($dados['nome'] ?? ''));
        if ($nome === '') {
            app_log('[fn_patrimonio::gravaPatrimonio] Nome obrigatório.', 'ERRO');
            return false;
        }
        $dados['nome'] = $nome;

        if (empty($dados['dtIni'])) {
            app_log('[fn_patrimonio::gravaPatrimonio] dtIni obrigatória.', 'ERRO');
            return false;
        }

        if (!in_array((string) $dados['situacao'], PATRIMONIO_SITUACOES, true)) {
            app_log('[fn_patrimonio::gravaPatrimonio] Situação inválida: ' . $dados['situacao'], 'ERRO');
            return false;
        }

        if (isset($dados['tipo']) && $dados['tipo'] !== '' && !in_array((string) $dados['tipo'], PATRIMONIO_TIPOS, true)) {
            app_log('[fn_patrimonio::gravaPatrimonio] Tipo inválido: ' . $dados['tipo'], 'ERRO');
            return false;
        }

        if (isset($dados['modo']) && $dados['modo'] !== '' && !in_array((string) $dados['modo'], PATRIMONIO_MODOS, true)) {
            app_log('[fn_patrimonio::gravaPatrimonio] Modo inválido: ' . $dados['modo'], 'ERRO');
            return false;
        }

        // idMovimento: 0 ou '' → NULL (opcional)
        if (array_key_exists('idMovimento', $dados)) {
            $idMov = $dados['idMovimento'];
            if ($idMov === null || $idMov === '' || (int) $idMov <= 0) {
                $dados['idMovimento'] = null;
            } else {
                $dados['idMovimento'] = (int) $idMov;
            }
        }

        $dados['qtdIni']   = max(1, (int) $dados['qtdIni']);
        $dados['valorIni'] = max(0.0, (float) $dados['valorIni']);

        return _pat_grava('fin_patrimonio', $dados, PATRIMONIO_CAMPOS);
    } catch (Throwable $e) {
        app_log('[fn_patrimonio::gravaPatrimonio] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function atualizaPatrimonio(int $id, array $dados): bool
{
    try {
        $dados = array_intersect_key($dados, array_flip(PATRIMONIO_CAMPOS));
        if (empty($dados)) return true;

        if (isset($dados['nome'])) {
            $dados['nome'] = trim((string) $dados['nome']);
            if ($dados['nome'] === '') unset($dados['nome']);
        }
        if (isset($dados['situacao']) && !in_array((string) $dados['situacao'], PATRIMONIO_SITUACOES, true)) {
            unset($dados['situacao']);
        }
        if (isset($dados['tipo']) && $dados['tipo'] !== '' && !in_array((string) $dados['tipo'], PATRIMONIO_TIPOS, true)) {
            unset($dados['tipo']);
        }
        if (isset($dados['modo']) && $dados['modo'] !== '' && !in_array((string) $dados['modo'], PATRIMONIO_MODOS, true)) {
            unset($dados['modo']);
        }
        if (isset($dados['qtdIni']))   $dados['qtdIni']   = max(1, (int) $dados['qtdIni']);
        if (isset($dados['valorIni'])) $dados['valorIni'] = max(0.0, (float) $dados['valorIni']);
        if (isset($dados['idUsuario']) && (int) $dados['idUsuario'] <= 0) {
            $dados['idUsuario'] = PATRIMONIO_RESPONSAVEL_FEDERACAO;
        }

        // idMovimento: 0 ou '' → NULL
        if (array_key_exists('idMovimento', $dados)) {
            $idMov = $dados['idMovimento'];
            if ($idMov === null || $idMov === '' || (int) $idMov <= 0) {
                $dados['idMovimento'] = null;
            } else {
                $dados['idMovimento'] = (int) $idMov;
            }
        }

        return _pat_atualiza('fin_patrimonio', $id, $dados, PATRIMONIO_CAMPOS);
    } catch (Throwable $e) {
        app_log('[fn_patrimonio::atualizaPatrimonio] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function apagaPatrimonio(int $id): bool
{
    try {
        db()->prepare('DELETE FROM fin_pat_depreciacao WHERE idPatrimonio = :id')->execute([':id' => $id]);
        db()->prepare('DELETE FROM fin_pat_doc WHERE idPatrimonio = :id')->execute([':id' => $id]);

        return _pat_apaga('fin_patrimonio', $id);
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::apagaPatrimonio] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// fin_pat_depreciacao
// =========================================================================

function getPatDepreciacao(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, idPatrimonio, dpQtd, dpValor, dt, atualQtd, atualValor
               FROM fin_pat_depreciacao
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::getPatDepreciacao] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function listaPatDepreciacao(int $idPatrimonio)
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, idPatrimonio, dpQtd, dpValor, dt, atualQtd, atualValor
               FROM fin_pat_depreciacao
              WHERE idPatrimonio = :p
              ORDER BY dt DESC, ID DESC'
        );
        $stmt->execute([':p' => $idPatrimonio]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::listaPatDepreciacao] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function ultimaPatDepreciacao(int $idPatrimonio): ?array
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, dpQtd, dpValor, dt, atualQtd, atualValor
               FROM fin_pat_depreciacao
              WHERE idPatrimonio = :p
              ORDER BY dt DESC, ID DESC
              LIMIT 1'
        );
        $stmt->execute([':p' => $idPatrimonio]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::ultimaPatDepreciacao] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

/**
 * Registra depreciação a partir do ACUMULADO novo.
 * Cálculo do delta:
 *   dpQtd   = qtdAnterior   − novoAtualQtd
 *   dpValor = valorAnterior − novoAtualValor
 */
function patrimonio_registrarDepreciacao(
    int $idPatrimonio,
    int $novoAtualQtd,
    float $novoAtualValor,
    string $dt
) {
    try {
        $pat = getPatrimonio($idPatrimonio);
        if ($pat === false) {
            app_log("[fn_patrimonio::registrarDepreciacao] Patrimônio $idPatrimonio não existe.", 'ERRO');
            return false;
        }
        if ($novoAtualQtd < 0 || $novoAtualValor < 0) {
            app_log('[fn_patrimonio::registrarDepreciacao] Valores negativos.', 'ERRO');
            return false;
        }
        $dtObj = DateTime::createFromFormat('Y-m-d', $dt);
        if ($dtObj === false || $dtObj->format('Y-m-d') !== $dt) {
            app_log('[fn_patrimonio::registrarDepreciacao] Data inválida: ' . $dt, 'ERRO');
            return false;
        }

        $ultimo = ultimaPatDepreciacao($idPatrimonio);
        if ($ultimo !== null) {
            $qtdAnterior   = (int) $ultimo['atualQtd'];
            $valorAnterior = (float) $ultimo['atualValor'];
        } else {
            $qtdAnterior   = (int) $pat['qtdIni'];
            $valorAnterior = (float) $pat['valorIni'];
        }

        $dpQtd   = $qtdAnterior   - $novoAtualQtd;
        $dpValor = round($valorAnterior - $novoAtualValor, 2);

        $id = _pat_grava('fin_pat_depreciacao', [
            'idPatrimonio' => $idPatrimonio,
            'dpQtd'        => $dpQtd,
            'dpValor'      => number_format($dpValor, 2, '.', ''),
            'dt'           => $dt,
            'atualQtd'     => $novoAtualQtd,
            'atualValor'   => number_format($novoAtualValor, 2, '.', ''),
        ], PAT_DEP_CAMPOS);

        return $id;
    } catch (Throwable $e) {
        app_log('[fn_patrimonio::registrarDepreciacao] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Registra depreciação a partir do DELTA.
 *
 * Quando não há depreciação anterior:
 *   atualQtd   = qtdIni   − deltaQtd
 *   atualValor = valorIni − deltaValor    (valorIni é UNITÁRIO)
 *
 * Com depreciação anterior:
 *   atualQtd   = ultima.atualQtd   − deltaQtd
 *   atualValor = ultima.atualValor − deltaValor
 */
function patrimonio_registrarDepreciacaoPorDelta(
    int $idPatrimonio,
    int $deltaQtd,
    float $deltaValor,
    string $dt
) {
    try {
        $pat = getPatrimonio($idPatrimonio);
        if ($pat === false) {
            app_log("[fn_patrimonio::registrarDelta] Patrimônio $idPatrimonio não existe.", 'ERRO');
            return false;
        }
        if ($deltaQtd < 0 || $deltaValor < 0) {
            app_log('[fn_patrimonio::registrarDelta] Delta negativo.', 'ERRO');
            return false;
        }
        $dtObj = DateTime::createFromFormat('Y-m-d', $dt);
        if ($dtObj === false || $dtObj->format('Y-m-d') !== $dt) {
            app_log('[fn_patrimonio::registrarDelta] Data inválida: ' . $dt, 'ERRO');
            return false;
        }

        $ultimo = ultimaPatDepreciacao($idPatrimonio);
        if ($ultimo !== null) {
            $qtdAnterior   = (int) $ultimo['atualQtd'];
            $valorAnterior = (float) $ultimo['atualValor'];
        } else {
            $qtdAnterior   = (int) $pat['qtdIni'];
            $valorAnterior = (float) $pat['valorIni'];
        }

        $novoAtualQtd   = $qtdAnterior - $deltaQtd;
        $novoAtualValor = round($valorAnterior - $deltaValor, 2);

        if ($novoAtualQtd < 0 || $novoAtualValor < 0) {
            app_log("[fn_patrimonio::registrarDelta] Delta excede o disponível (qtd $qtdAnterior → $novoAtualQtd, valor $valorAnterior → $novoAtualValor).", 'ERRO');
            return false;
        }

        $id = _pat_grava('fin_pat_depreciacao', [
            'idPatrimonio' => $idPatrimonio,
            'dpQtd'        => $deltaQtd,
            'dpValor'      => number_format($deltaValor, 2, '.', ''),
            'dt'           => $dt,
            'atualQtd'     => $novoAtualQtd,
            'atualValor'   => number_format($novoAtualValor, 2, '.', ''),
        ], PAT_DEP_CAMPOS);

        return $id;
    } catch (Throwable $e) {
        app_log('[fn_patrimonio::registrarDelta] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function gravaPatDepreciacao(array $d)
{
    return _pat_grava('fin_pat_depreciacao', $d, PAT_DEP_CAMPOS);
}

function atualizaPatDepreciacao(int $id, array $d): bool
{
    return _pat_atualiza('fin_pat_depreciacao', $id, $d, PAT_DEP_CAMPOS);
}

function apagaPatDepreciacao(int $id): bool
{
    return _pat_apaga('fin_pat_depreciacao', $id);
}

// =========================================================================
// fin_pat_doc
// =========================================================================

function getPatDoc(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, idPatrimonio, foto1, foto2, foto3, foto4, foto5, nota
               FROM fin_pat_doc
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::getPatDoc] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function listaPatDoc(int $idPatrimonio)
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, idPatrimonio, foto1, foto2, foto3, foto4, foto5, nota
               FROM fin_pat_doc
              WHERE idPatrimonio = :p
              ORDER BY ID DESC'
        );
        $stmt->execute([':p' => $idPatrimonio]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::listaPatDoc] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function gravaPatDoc(array $d)
{
    return _pat_grava('fin_pat_doc', $d, PAT_DOC_CAMPOS);
}

function atualizaPatDoc(int $id, array $d): bool
{
    return _pat_atualiza('fin_pat_doc', $id, $d, PAT_DOC_CAMPOS);
}

function apagaPatDoc(int $id): bool
{
    return _pat_apaga('fin_pat_doc', $id);
}

// =========================================================================
// Mudança de situação com efeitos colaterais
// =========================================================================

function patrimonio_mudarSituacao(int $idPatrimonio, string $novaSituacao, string $dt): array
{
    if (!in_array($novaSituacao, PATRIMONIO_SITUACOES, true)) {
        return ['ok' => false, 'erro' => 'Situação inválida.'];
    }
    $dtObj = DateTime::createFromFormat('Y-m-d', $dt);
    if ($dtObj === false || $dtObj->format('Y-m-d') !== $dt) {
        return ['ok' => false, 'erro' => 'Data inválida.'];
    }

    $pat = getPatrimonio($idPatrimonio);
    if ($pat === false) {
        return ['ok' => false, 'erro' => 'Item não encontrado.'];
    }

    if ((string) $pat['situacao'] === $novaSituacao) {
        return ['ok' => true];
    }

    $deps = listaPatDepreciacao($idPatrimonio);
    if (!is_array($deps)) $deps = [];
    $qtdIni   = (int) $pat['qtdIni'];
    $valorIni = (float) $pat['valorIni'];

    if (!empty($deps)) {
        $qtdAtual   = (int) ($deps[0]['atualQtd']   ?? 0);
        $valorAtual = (float) ($deps[0]['atualValor'] ?? 0);
    } else {
        $qtdAtual   = $qtdIni;
        $valorAtual = $valorIni;
    }

    if (in_array($novaSituacao, ['Ativo', 'Avariado', 'Perdido', 'Inativo'], true)) {
        if (!atualizaPatrimonio($idPatrimonio, ['situacao' => $novaSituacao])) {
            return ['ok' => false, 'erro' => 'Não foi possível atualizar a situação.'];
        }
        return ['ok' => true];
    }

    if ($novaSituacao === 'Baixado') {
        if ($valorAtual <= 0) {
            if (!atualizaPatrimonio($idPatrimonio, ['situacao' => $novaSituacao])) {
                return ['ok' => false, 'erro' => 'Não foi possível atualizar a situação.'];
            }
            return ['ok' => true];
        }
        $idDep = patrimonio_registrarDepreciacaoPorDelta($idPatrimonio, 0, $valorAtual, $dt);
        if ($idDep === false) {
            return ['ok' => false, 'erro' => 'Falha ao criar depreciação que zera o valor.'];
        }
        if (!atualizaPatrimonio($idPatrimonio, ['situacao' => $novaSituacao])) {
            return ['ok' => true, 'dep' => $idDep, 'msg_extra' => 'Depreciação criada, mas falhou atualizar situação.'];
        }
        return ['ok' => true, 'dep' => $idDep, 'msg_extra' => 'Depreciação automática criada (zera o valor).'];
    }

    if ($novaSituacao === 'Sem Estoque') {
        if ($qtdAtual <= 0) {
            if (!atualizaPatrimonio($idPatrimonio, ['situacao' => $novaSituacao])) {
                return ['ok' => false, 'erro' => 'Não foi possível atualizar a situação.'];
            }
            return ['ok' => true];
        }
        $idDep = patrimonio_registrarDepreciacaoPorDelta($idPatrimonio, $qtdAtual, 0, $dt);
        if ($idDep === false) {
            return ['ok' => false, 'erro' => 'Falha ao criar depreciação que zera a quantidade.'];
        }
        if (!atualizaPatrimonio($idPatrimonio, ['situacao' => $novaSituacao])) {
            return ['ok' => true, 'dep' => $idDep, 'msg_extra' => 'Depreciação criada, mas falhou atualizar situação.'];
        }
        return ['ok' => true, 'dep' => $idDep, 'msg_extra' => 'Depreciação automática criada (zera a quantidade).'];
    }

    return ['ok' => false, 'erro' => 'Situação não reconhecida.'];
}

// =========================================================================
// Conferência — patrimônios sem vínculo de movimento
// =========================================================================

/**
 * Lista patrimônios cujo idMovimento é NULL ou 0 (sem vínculo com
 * fin_movimento), ordenados por dtIni DESC.
 *
 * @param  int|null $ano  Se informado, filtra por YEAR(dtIni) = $ano
 * @return array
 */
function patrimoniosSemMovimento(?int $ano = null): array
{
    try {
        $sql = "SELECT p.ID, p.idMovimento, p.dtIni, p.nome, p.categoria, p.modo,
                       p.qtdIni, p.valorIni,
                       ROUND(p.qtdIni * p.valorIni, 2) AS valorTotal
                  FROM fin_patrimonio p
                 WHERE (p.idMovimento IS NULL OR p.idMovimento = 0)";
        $params = [];
        if ($ano !== null) {
            $sql .= " AND YEAR(p.dtIni) = :ano";
            $params[':ano'] = $ano;
        }
        $sql .= " ORDER BY p.dtIni DESC, p.ID DESC";

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::patrimoniosSemMovimento] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}

/**
 * Vincula um patrimônio a um movimento:
 *   1) Cria o lançamento em fin_movimento usando idClass 25 (compra)
 *      ou 26 (doação), dt = dtIni, valor = qtdIni × valorIni, descrição
 *      "Compra - (categoria) nome" ou "Doação - (categoria) nome".
 *   2) Grava o ID do movimento em fin_patrimonio.idMovimento.
 *
 * Retorno:
 *   ['ok'=>true,  'idMovimento'=>int]       — sucesso
 *   ['ok'=>false, 'erro'=>'mensagem']       — erro
 */
function patrimonio_vincularMovimento(int $idPatrimonio): array
{
    try {
        $pat = getPatrimonio($idPatrimonio);
        if ($pat === false) {
            return ['ok' => false, 'erro' => 'Patrimônio não encontrado.'];
        }
        if (!empty($pat['idMovimento']) && (int) $pat['idMovimento'] > 0) {
            return ['ok' => false, 'erro' => 'Patrimônio já está vinculado a um movimento.'];
        }

        $modo = strtolower(trim((string) ($pat['modo'] ?? '')));
        if (!in_array($modo, ['compra', 'doacao'], true)) {
            return ['ok' => false, 'erro' => 'Modo inválido (use compra ou doacao).'];
        }

        // idClass: 25 = Imobilizados Adquiridos (compra)
        //          26 = Imobilizados via Doação (doacao)
        $idClass = ($modo === 'compra') ? 25 : 26;

        $dtIni   = (string) ($pat['dtIni'] ?? '');
        $qtdIni  = (int) ($pat['qtdIni'] ?? 0);
        $valorIni = (float) ($pat['valorIni'] ?? 0);
        $valor   = round($qtdIni * $valorIni, 2);
        if ($valor <= 0) {
            return ['ok' => false, 'erro' => 'Valor total do patrimônio está zerado — não é possível vincular.'];
        }

        $categoria = trim((string) ($pat['categoria'] ?? ''));
        $nome      = trim((string) ($pat['nome'] ?? ''));
        $prefixo   = ($modo === 'compra') ? 'Compra' : 'Doação';
        $catTrecho = $categoria !== '' ? "($categoria) " : '';
        $descricao = $prefixo . ' - ' . $catTrecho . $nome;
        if (mb_strlen($descricao) > 200) {
            $descricao = mb_substr($descricao, 0, 200);
        }

        require_once __DIR__ . '/fn_movimento.php';

        $idMov = gravaMovimento([
            'idClass'   => $idClass,
            'dt'        => $dtIni,
            'valor'     => number_format($valor, 2, '.', ''),
            'descricao' => $descricao,
        ]);
        if ($idMov === false) {
            return ['ok' => false, 'erro' => 'Falha ao gravar o movimento.'];
        }

        if (!atualizaPatrimonio($idPatrimonio, ['idMovimento' => $idMov])) {
            return ['ok' => false, 'erro' => "Movimento $idMov criado, mas falhou gravar idMovimento no patrimônio."];
        }

        return ['ok' => true, 'idMovimento' => $idMov];
    } catch (Throwable $e) {
        app_log('[fn_patrimonio::vincularMovimento] ' . $e->getMessage(), 'ERRO');
        return ['ok' => false, 'erro' => 'Erro ao vincular: ' . $e->getMessage()];
    }
}

/**
 * Desvincula o patrimônio do movimento e apaga o movimento:
 *   1) UPDATE fin_patrimonio SET idMovimento = NULL WHERE idMovimento = :id
 *   2) DELETE FROM fin_movimento WHERE ID = :id
 *
 * O patrimônio NÃO é apagado — só volta a ficar "sem vínculo"
 * (idMovimento NULL), pronto para ser re-vinculado depois.
 *
 * Retorno:
 *   ['ok'=>true,  'idPatrimonio'=>int|null] — sucesso
 *   ['ok'=>false, 'erro'=>'mensagem']       — erro
 */
function patrimonio_desvincularMovimento(int $idMovimento): array
{
    try {
        if ($idMovimento <= 0) {
            return ['ok' => false, 'erro' => 'ID do movimento inválido.'];
        }

        // Busca o patrimônio vinculado (se houver) para devolver o ID no retorno
        $idPat = null;
        try {
            $stmt = db()->prepare('SELECT ID FROM fin_patrimonio WHERE idMovimento = :m LIMIT 1');
            $stmt->execute([':m' => $idMovimento]);
            $row = $stmt->fetch();
            if ($row !== false) $idPat = (int) $row['ID'];
        } catch (PDOException $e) {
            app_log('[fn_patrimonio::desvincular/busca] ' . $e->getMessage(), 'ERRO');
        }

        // 1) Desvincula o patrimônio (idMovimento = NULL)
        try {
            db()->prepare('UPDATE fin_patrimonio SET idMovimento = NULL WHERE idMovimento = :m')
                ->execute([':m' => $idMovimento]);
        } catch (PDOException $e) {
            app_log('[fn_patrimonio::desvincular/update] ' . $e->getMessage(), 'ERRO');
            return ['ok' => false, 'erro' => 'Falha ao desvincular o patrimônio.'];
        }

        // 2) Apaga o movimento
        require_once __DIR__ . '/fn_movimento.php';
        if (!apagaMovimento($idMovimento)) {
            return ['ok' => false, 'erro' => 'Patrimônio desvinculado, mas falhou apagar o movimento.'];
        }

        return ['ok' => true, 'idPatrimonio' => $idPat];
    } catch (Throwable $e) {
        app_log('[fn_patrimonio::desvincularMovimento] ' . $e->getMessage(), 'ERRO');
        return ['ok' => false, 'erro' => 'Erro ao desvincular: ' . $e->getMessage()];
    }
}

// =========================================================================
// Cálculo Anual — lançamentos derivados de depreciação e patrimônio
//
// 3 lançamentos (todos vinculados a fin_movimento):
//   • Depreciação Acumulada (-)     → idClass 27
//   • Imobilizados: Saldo Anterior  → idClass CALCULO_IDCLASS_SALDO_ANTERIOR
//   • Patrimônio Líquido - Imóveis  → idClass 33
//
// Regras:
//   - Depreciação Acumulada = Σ dpValor das depreciações do ano
//     (data = data da última depreciação do ano)
//   - Saldo Anterior:
//       2021 → Σ (qtdIni×valorIni) dos patrimônios com dtIni <= 2020-12-31
//       >=2022 → |PL Imóveis| do ano anterior (se não existir, não aparece)
//   - PL Imóveis = |Saldo Anterior + Adquiridos + Doação − Depreciação|
//     (data = 31/12/YYYY)
//   - Adquiridos = Σ (qtdIni×valorIni) dos patrimônios com dtIni no ano e modo='compra'
//   - Doação     = Σ (qtdIni×valorIni) dos patrimônios com dtIni no ano e modo='doacao'
// =========================================================================

const CALCULO_IDCLASS_DEPRECIACAO    = 27;  // Depreciação Acumulada (-)
const CALCULO_IDCLASS_SALDO_ANTERIOR = 24;  // Imobilizados: Saldo Anterior
const CALCULO_IDCLASS_PL_IMOVEIS     = 33;  // Patrimônio Líquido - Imóveis

const CALCULO_DESCRICAO_DEP   = 'Soma da depreciação anual';
const CALCULO_DESCRICAO_SALDO = 'Imobilizados: Saldo Anterior';
const CALCULO_DESCRICAO_PL    = 'Saldo de Bens Anual';

/**
 * Data do lançamento "Saldo Anterior". Usa 01/01/YYYY (início do ano).
 */
function _calculo_dataSaldoAnterior(int $ano): string
{
    return sprintf('%04d-01-01', $ano);
}

/**
 * Busca os 3 lançamentos derivados do ano (se existirem em fin_movimento).
 * Retorna um array associativo com chaves 'dep', 'saldo', 'pl' — cada
 * uma com a linha de fin_movimento (ID, dt, valor, descricao, ...)
 * ou null se ainda não existe.
 */
function calculo_lancamentos_do_ano(int $ano): array
{
    $out = ['dep' => null, 'saldo' => null, 'pl' => null];

    $mapa = [
        'dep'   => CALCULO_IDCLASS_DEPRECIACAO,
        'saldo' => CALCULO_IDCLASS_SALDO_ANTERIOR,
        'pl'    => CALCULO_IDCLASS_PL_IMOVEIS,
    ];

    try {
        foreach ($mapa as $chave => $idClass) {
            // Considera só o movimento do ano (YEAR(dt)=ano) da idClass específica
            // com descrição esperada — para não pegar lançamentos manuais
            // que usem a mesma classificação.
            $descricao = [
                'dep'   => CALCULO_DESCRICAO_DEP,
                'saldo' => CALCULO_DESCRICAO_SALDO,
                'pl'    => CALCULO_DESCRICAO_PL,
            ][$chave];

            $stmt = db()->prepare(
                'SELECT ID, idClass, dt, valor, descricao
                   FROM fin_movimento
                  WHERE idClass = :idc
                    AND YEAR(dt) = :ano
                    AND descricao = :desc
                  ORDER BY ID DESC
                  LIMIT 1'
            );
            $stmt->execute([':idc' => $idClass, ':ano' => $ano, ':desc' => $descricao]);
            $row = $stmt->fetch();
            if ($row !== false) $out[$chave] = $row;
        }
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::calculo_lancamentos_do_ano] ' . $e->getMessage(), 'ERRO');
    }
    return $out;
}

/**
 * Calcula os 3 valores do ano SEM gravar.
 *
 * Retorno (associativo):
 *   'dep'   => ['valor'=>float, 'data'=>'Y-m-d', 'existe_dep'=>bool]
 *   'saldo' => ['valor'=>float, 'data'=>'Y-m-d', 'disponivel'=>bool, 'motivo'=>string]
 *   'pl'    => ['valor'=>float, 'data'=>'Y-m-d']
 *   'debug' => ['adquirido'=>float, 'doacao'=>float, 'dep'=>float, 'saldo'=>float]
 */
function calculo_calcular_ano(int $ano): array
{
    $out = [
        'dep'   => ['valor' => 0.0, 'data' => sprintf('%04d-12-31', $ano), 'existe_dep' => false],
        'saldo' => ['valor' => 0.0, 'data' => _calculo_dataSaldoAnterior($ano), 'disponivel' => true, 'motivo' => ''],
        'pl'    => ['valor' => 0.0, 'data' => sprintf('%04d-12-31', $ano)],
        'debug' => ['adquirido' => 0.0, 'doacao' => 0.0, 'dep' => 0.0, 'saldo' => 0.0],
    ];

    // ---- Depreciação Acumulada: Σ dpValor do ano + data da última ----
    $somaDep = 0.0;
    $ultimaDt = null;
    try {
        $stmt = db()->prepare(
            'SELECT SUM(dpValor) AS total, MAX(dt) AS ultima
               FROM fin_pat_depreciacao
              WHERE YEAR(dt) = :ano'
        );
        $stmt->execute([':ano' => $ano]);
        $row = $stmt->fetch();
        if ($row !== false && $row['total'] !== null) {
            $somaDep = round((float) $row['total'], 2);
            $ultimaDt = $row['ultima'] !== null ? (string) $row['ultima'] : null;
        }
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::calculo_calcular_ano/dep] ' . $e->getMessage(), 'ERRO');
    }
    $out['dep']['valor'] = $somaDep;
    $out['dep']['existe_dep'] = ($ultimaDt !== null);
    if ($ultimaDt !== null) $out['dep']['data'] = $ultimaDt;
    $out['debug']['dep'] = $somaDep;

    // ---- Adquiridos e Doação (para o PL) ----
    $adquirido = 0.0;
    $doacao    = 0.0;
    try {
        $stmt = db()->prepare(
            "SELECT qtdIni, valorIni, modo
               FROM fin_patrimonio
              WHERE YEAR(dtIni) = :ano"
        );
        $stmt->execute([':ano' => $ano]);
        while ($p = $stmt->fetch()) {
            $val = round((int) $p['qtdIni'] * (float) $p['valorIni'], 2);
            $modo = strtolower(trim((string) ($p['modo'] ?? '')));
            if ($modo === 'compra') $adquirido += $val;
            elseif ($modo === 'doacao') $doacao += $val;
        }
        $adquirido = round($adquirido, 2);
        $doacao    = round($doacao, 2);
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::calculo_calcular_ano/adq] ' . $e->getMessage(), 'ERRO');
    }
    $out['debug']['adquirido'] = $adquirido;
    $out['debug']['doacao']    = $doacao;

    // ---- Saldo Anterior ----
    $saldoAnterior = 0.0;
    if ($ano === 2021) {
        // 2021: Σ(qtdIni×valorIni) dos patrimônios com dtIni <= 2020-12-31
        try {
            $stmt = db()->prepare(
                "SELECT qtdIni, valorIni
                   FROM fin_patrimonio
                  WHERE dtIni <= '2020-12-31'"
            );
            $stmt->execute();
            while ($p = $stmt->fetch()) {
                $saldoAnterior += round((int) $p['qtdIni'] * (float) $p['valorIni'], 2);
            }
            $saldoAnterior = round($saldoAnterior, 2);
        } catch (PDOException $e) {
            app_log('[fn_patrimonio::calculo_calcular_ano/saldo2021] ' . $e->getMessage(), 'ERRO');
        }
    } else {
        // >= 2022: |PL Imóveis| do ano anterior — procura o lançamento PL
        // do ano $ano-1 em fin_movimento (idClass 33 + descrição padrão).
        $anoAnt = $ano - 1;
        try {
            $stmt = db()->prepare(
                'SELECT valor
                   FROM fin_movimento
                  WHERE idClass = :idc
                    AND YEAR(dt) = :ano
                    AND descricao = :desc
                  ORDER BY ID DESC
                  LIMIT 1'
            );
            $stmt->execute([
                ':idc'  => CALCULO_IDCLASS_PL_IMOVEIS,
                ':ano'  => $anoAnt,
                ':desc' => CALCULO_DESCRICAO_PL,
            ]);
            $row = $stmt->fetch();
            if ($row !== false) {
                $saldoAnterior = abs(round((float) $row['valor'], 2));
            } else {
                // Sem PL do ano anterior → campo não aparece para vincular
                $out['saldo']['disponivel'] = false;
                $out['saldo']['motivo'] = "PL Imóveis de $anoAnt não encontrado";
            }
        } catch (PDOException $e) {
            app_log('[fn_patrimonio::calculo_calcular_ano/saldo] ' . $e->getMessage(), 'ERRO');
            $out['saldo']['disponivel'] = false;
            $out['saldo']['motivo'] = 'Erro ao consultar PL do ano anterior';
        }
    }
    $out['saldo']['valor'] = $saldoAnterior;
    $out['debug']['saldo'] = $saldoAnterior;

    // ---- PL Imóveis = |Saldo Anterior + Adquiridos + Doação − Depreciação| ----
    $plValor = round($saldoAnterior + $adquirido + $doacao - $somaDep, 2);
    $out['pl']['valor'] = $plValor; // valor "assinado"; o caller usa abs() ao gravar
    // (o schema fin_movimento usa valor sempre positivo + sentido na classificação)

    return $out;
}

/**
 * Vincula um dos 3 lançamentos calculados (cria em fin_movimento se ainda
 * não existe). Retorna ['ok'=>true,'idMovimento'=>int] ou ['ok'=>false,'erro'=>string].
 *
 * @param int    $ano
 * @param string $tipo  'dep' | 'saldo' | 'pl'
 */
function calculo_vincular(int $ano, string $tipo): array
{
    if (!in_array($tipo, ['dep', 'saldo', 'pl'], true)) {
        return ['ok' => false, 'erro' => 'Tipo inválido.'];
    }

    $existentes = calculo_lancamentos_do_ano($ano);
    if (!empty($existentes[$tipo])) {
        return ['ok' => false, 'erro' => 'Este cálculo já está vinculado.'];
    }

    $calc = calculo_calcular_ano($ano);

    $mapaIdClass = [
        'dep'   => CALCULO_IDCLASS_DEPRECIACAO,
        'saldo' => CALCULO_IDCLASS_SALDO_ANTERIOR,
        'pl'    => CALCULO_IDCLASS_PL_IMOVEIS,
    ];
    $mapaDesc = [
        'dep'   => CALCULO_DESCRICAO_DEP,
        'saldo' => CALCULO_DESCRICAO_SALDO,
        'pl'    => CALCULO_DESCRICAO_PL,
    ];

    if ($tipo === 'saldo' && empty($calc['saldo']['disponivel'])) {
        return ['ok' => false, 'erro' => 'Saldo Anterior não disponível: ' . ($calc['saldo']['motivo'] ?? 'sem PL do ano anterior.')];
    }

    $valor = abs(round((float) $calc[$tipo]['valor'], 2));
    $dt    = (string) $calc[$tipo]['data'];

    if ($valor <= 0) {
        return ['ok' => false, 'erro' => 'Valor calculado é zero — nada a vincular.'];
    }

    require_once __DIR__ . '/fn_movimento.php';

    $idMov = gravaMovimento([
        'idClass'   => $mapaIdClass[$tipo],
        'dt'        => $dt,
        'valor'     => number_format($valor, 2, '.', ''),
        'descricao' => $mapaDesc[$tipo],
    ]);
    if ($idMov === false) {
        return ['ok' => false, 'erro' => 'Falha ao gravar o movimento.'];
    }

    return ['ok' => true, 'idMovimento' => $idMov];
}

/**
 * Desvincula um dos 3 lançamentos calculados: apaga o movimento em
 * fin_movimento (o cálculo em si é virtual, então basta apagar o
 * lançamento financeiro).
 */
function calculo_desvincular(int $idMovimento): array
{
    if ($idMovimento <= 0) {
        return ['ok' => false, 'erro' => 'ID inválido.'];
    }
    require_once __DIR__ . '/fn_movimento.php';
    if (!apagaMovimento($idMovimento)) {
        return ['ok' => false, 'erro' => 'Falha ao apagar o movimento.'];
    }
    return ['ok' => true];
}

// =========================================================================
// fin_pat_doc — fotos (5 slots, rotação) e nota fiscal (1 slot)
//
// Regras de armazenamento (revisadas):
//   - /fin/doc/fotos/   → {idUsuario}_{YYYYMMDD}_{HHMMSS}.{ext}
//   - /fin/doc/notas/   → {idUsuario}_{YYYYMMDD}_{HHMMSS}_nota.{ext}
//   - idUsuario = fin_patrimonio.idUsuario (responsável do item)
//
// NOTA sobre idUsuario: pegamos de fin_patrimonio (não do usuário logado).
// Se o patrimônio tiver idUsuario = 1003 (Federação), o nome do arquivo
// começa com "1003_...".
//
// Rotação de fotos ao salvar nova:
//   foto5 ← foto4
//   foto4 ← foto3
//   foto3 ← foto2
//   foto2 ← foto1
//   foto1 ← nova
//   (a antiga foto5 é apagada fisicamente do disco)
//
// Nota: 1 slot só — ao salvar nova, a anterior é apagada do disco.
// =========================================================================

const PAT_DOC_FOTOS_MAX = 5;

/**
 * Retorna o registro em fin_pat_doc do patrimônio (ou null se não existe).
 */
function patrimonio_getDoc(int $idPatrimonio): ?array
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, idPatrimonio, foto1, foto2, foto3, foto4, foto5, nota
               FROM fin_pat_doc
              WHERE idPatrimonio = :p
              ORDER BY ID DESC
              LIMIT 1'
        );
        $stmt->execute([':p' => $idPatrimonio]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::patrimonio_getDoc] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

/**
 * Garante que existe uma linha em fin_pat_doc para o patrimônio.
 * Retorna o ID da linha (existente ou recém-criada) ou false.
 */
function _pat_doc_garantirLinha(int $idPatrimonio)
{
    $doc = patrimonio_getDoc($idPatrimonio);
    if ($doc !== null) return (int) $doc['ID'];

    try {
        $stmt = db()->prepare('INSERT INTO fin_pat_doc (idPatrimonio) VALUES (:p)');
        $stmt->execute([':p' => $idPatrimonio]);
        return (int) db()->lastInsertId();
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::_patDocGarantirLinha] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Apaga um arquivo de foto/nota do disco, se ele estiver dentro
 * das pastas esperadas (/fin/doc/fotos/ ou /fin/doc/notas/).
 */
function _pat_doc_apagarArquivo(?string $caminhoRelativo): void
{
    if ($caminhoRelativo === null || trim($caminhoRelativo) === '') return;
    if (strpos($caminhoRelativo, '/fin/doc/fotos/') !== 0
        && strpos($caminhoRelativo, '/fin/doc/notas/') !== 0) {
        return;
    }
    $absoluto = dirname(__DIR__) . $caminhoRelativo;
    if (is_file($absoluto)) {
        @unlink($absoluto);
    }
}

/**
 * Gera nome-base único para foto/nota: {idUsuario}_{YYYYMMDD}_{HHMMSS}
 *
 * idUsuario vem de fin_patrimonio (responsável), NÃO do logado.
 * Se o patrimônio não for encontrado ou idUsuario for 0, usa "0".
 */
function _pat_doc_nomeBase(int $idPatrimonio, int $idUsuario): string
{
    $ano = date('Ymd');
    $hms = date('His');
    return $idUsuario . '_' . $ano . '_' . $hms;
}

/**
 * Valida e move o upload de foto para /fin/doc/fotos/.
 * Retorna o caminho relativo ou null.
 */
function _pat_doc_salvarArquivoFoto(array $files, int $idUsuario): ?string
{
    if (!isset($files['tmp_name'], $files['error'], $files['size'], $files['name'])) return null;
    if ($files['error'] !== UPLOAD_ERR_OK) return null;
    if ($files['size'] > 5 * 1024 * 1024) return null;

    $ext = strtolower(pathinfo($files['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) return null;

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $files['tmp_name']);
        finfo_close($finfo);
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) return null;
    }

    $baseDir = __DIR__ . '/doc/fotos/';
    if (!is_dir($baseDir)) {
        if (!@mkdir($baseDir, 0755, true)) return null;
    }

    $nomeBase = _pat_doc_nomeBase(0, $idUsuario);
    // Garante unicidade: se já existe esse nome, acrescenta _1, _2...
    $nomeArquivo = $nomeBase . '.' . $ext;
    $contador = 1;
    while (is_file($baseDir . $nomeArquivo)) {
        $nomeArquivo = $nomeBase . '_' . $contador . '.' . $ext;
        $contador++;
    }

    $destino = $baseDir . $nomeArquivo;
    if (!move_uploaded_file($files['tmp_name'], $destino)) return null;
    @chmod($destino, 0644);

    return '/fin/doc/fotos/' . $nomeArquivo;
}

/**
 * Salva uma foto nova no slot foto1, fazendo a rotação:
 *   foto5 ← foto4, foto4 ← foto3, foto3 ← foto2, foto2 ← foto1, foto1 ← nova
 * A antiga foto5 (se existia) é apagada do disco.
 *
 * O nome do arquivo físico inclui o idUsuario do patrimônio + data/hora
 * (não é mais "foto1/2/3/4/5"), então a rotação é **apenas conceitual**
 * no banco — cada slot aponta para o arquivo que "chegou" naquele momento.
 *
 * Retorna true em sucesso, false em erro.
 */
function patrimonio_salvarFoto(int $idPatrimonio, array $file): bool
{
    $pat = getPatrimonio($idPatrimonio);
    if ($pat === false) return false;
    $idUsuario = (int) ($pat['idUsuario'] ?? 0);

    $doc = patrimonio_getDoc($idPatrimonio);
    $foto1 = $doc['foto1'] ?? null;
    $foto2 = $doc['foto2'] ?? null;
    $foto3 = $doc['foto3'] ?? null;
    $foto4 = $doc['foto4'] ?? null;
    $foto5 = $doc['foto5'] ?? null;

    $nova = _pat_doc_salvarArquivoFoto($file, $idUsuario);
    if ($nova === null) return false;

    $idDoc = _pat_doc_garantirLinha($idPatrimonio);
    if ($idDoc === false) {
        _pat_doc_apagarArquivo($nova);
        return false;
    }

    try {
        $stmt = db()->prepare(
            'UPDATE fin_pat_doc
                SET foto1 = :f1, foto2 = :f2, foto3 = :f3, foto4 = :f4, foto5 = :f5
              WHERE ID = :id'
        );
        $stmt->execute([
            ':f1' => $nova,
            ':f2' => $foto1,
            ':f3' => $foto2,
            ':f4' => $foto3,
            ':f5' => $foto4,
            ':id' => $idDoc,
        ]);
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::salvarFoto] ' . $e->getMessage(), 'ERRO');
        _pat_doc_apagarArquivo($nova);
        return false;
    }

    // Apaga a foto5 antiga do disco (se existia)
    if (!empty($foto5)) {
        _pat_doc_apagarArquivo($foto5);
    }

    return true;
}

/**
 * Salva a nota fiscal (PDF/JPG/JPEG), apagando a anterior (se houver).
 * Retorna true em sucesso, false em erro.
 */
function patrimonio_salvarNota(int $idPatrimonio, array $file): bool
{
    $pat = getPatrimonio($idPatrimonio);
    if ($pat === false) return false;
    $idUsuario = (int) ($pat['idUsuario'] ?? 0);

    if (!isset($file['tmp_name'], $file['error'], $file['size'], $file['name'])) return false;
    if ($file['error'] !== UPLOAD_ERR_OK) return false;
    if ($file['size'] > 10 * 1024 * 1024) return false;

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg'], true)) return false;

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        $permitidos = ['application/pdf', 'image/jpeg'];
        if (!in_array($mime, $permitidos, true)) return false;
    }

    $baseDir = __DIR__ . '/doc/notas/';
    if (!is_dir($baseDir)) {
        if (!@mkdir($baseDir, 0755, true)) return false;
    }

    $nomeBase = _pat_doc_nomeBase(0, $idUsuario) . '_nota';
    $nomeArquivo = $nomeBase . '.' . $ext;
    $contador = 1;
    while (is_file($baseDir . $nomeArquivo)) {
        $nomeArquivo = $nomeBase . '_' . $contador . '.' . $ext;
        $contador++;
    }

    $destino = $baseDir . $nomeArquivo;
    if (!move_uploaded_file($file['tmp_name'], $destino)) return false;
    @chmod($destino, 0644);

    $caminhoRelativo = '/fin/doc/notas/' . $nomeArquivo;

    $idDoc = _pat_doc_garantirLinha($idPatrimonio);
    if ($idDoc === false) {
        _pat_doc_apagarArquivo($caminhoRelativo);
        return false;
    }

    $docAntes = patrimonio_getDoc($idPatrimonio);
    $notaAntiga = $docAntes['nota'] ?? null;

    try {
        $stmt = db()->prepare('UPDATE fin_pat_doc SET nota = :n WHERE ID = :id');
        $stmt->execute([':n' => $caminhoRelativo, ':id' => $idDoc]);
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::salvarNota] ' . $e->getMessage(), 'ERRO');
        _pat_doc_apagarArquivo($caminhoRelativo);
        return false;
    }

    if (!empty($notaAntiga) && $notaAntiga !== $caminhoRelativo) {
        _pat_doc_apagarArquivo($notaAntiga);
    }

    return true;
}

/**
 * Retorna o caminho da 1ª foto (foto1..foto5, na ordem) — ou null.
 */
function patrimonio_primeiraFoto(?array $doc): ?string
{
    if ($doc === null) return null;
    foreach (['foto1', 'foto2', 'foto3', 'foto4', 'foto5'] as $c) {
        if (!empty($doc[$c])) return (string) $doc[$c];
    }
    return null;
}

// =========================================================================
// fin_pat_auditoria — Pendências de prestação de contas do patrimônio
//
// Tabela:
//   ID            int(10) PK AUTO_INCREMENT
//   idUsuario     int(10)  → cad_usuario.ID
//   idPatrimonio  int(10)  → fin_patrimonio.ID
//   dtIni         date
//   dtFim         date NULL
//   status        varchar(15)  Pendente | Aguardando | Aprovado | Reprovado | Adiado | Vencido
//   msg           varchar(255) NULL
//   enviouFoto    tinyint(1) NOT NULL DEFAULT 0
//   enviouMsg     tinyint(1) NOT NULL DEFAULT 0
// =========================================================================

const PAT_AUD_CAMPOS = [
    'idUsuario', 'idPatrimonio', 'dtIni', 'dtFim', 'status',
    'msg', 'enviouFoto', 'enviouMsg',
];

const PAT_AUD_STATUS = [
    'Pendente', 'Aguardando', 'Aprovado', 'Reprovado', 'Adiado', 'Vencido',
];

/** Status que encerram a pendência (dtFim deve ser preenchido). */
const PAT_AUD_STATUS_FECHADOS = ['Aprovado', 'Reprovado', 'Vencido'];

/** Status que mantêm a pendência em aberto (dtFim = NULL). */
const PAT_AUD_STATUS_ABERTOS = ['Pendente', 'Aguardando', 'Adiado'];

// -------------------------------------------------------------------------
// Helpers internos
// -------------------------------------------------------------------------

function _pat_aud_grava(array $dados)
{
    $dados = array_intersect_key($dados, array_flip(PAT_AUD_CAMPOS));
    if (empty($dados)) return false;

    foreach ($dados as $k => $v) {
        if ($v === '') $dados[$k] = null;
    }

    $cols = array_keys($dados);
    $ph   = array_map(static fn($c) => ':' . $c, $cols);
    $sql  = 'INSERT INTO fin_pat_auditoria (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

    try {
        $pdo  = db();
        $stmt = $pdo->prepare($sql);
        $params = [];
        foreach ($dados as $c => $v) $params[':' . $c] = $v;
        $stmt->execute($params);
        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::_pat_aud_grava] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function _pat_aud_atualiza(int $id, array $dados): bool
{
    $dados = array_intersect_key($dados, array_flip(PAT_AUD_CAMPOS));
    if (empty($dados)) return true;

    foreach ($dados as $k => $v) {
        if ($v === '') $dados[$k] = null;
    }

    $sets   = [];
    $params = [':ID' => $id];
    foreach ($dados as $c => $v) {
        $sets[] = "$c = :$c";
        $params[":$c"] = $v;
    }

    $sql = 'UPDATE fin_pat_auditoria SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
    try {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::_pat_aud_atualiza] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function _pat_aud_apaga(int $id): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM fin_pat_auditoria WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::_pat_aud_apaga] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Normaliza o status para o domínio PAT_AUD_STATUS.
 * Retorna o status canônico ou null se inválido.
 */
function _pat_aud_statusNorm(?string $s): ?string
{
    $s = trim((string) $s);
    if ($s === '') return null;
    foreach (PAT_AUD_STATUS as $ok) {
        if (strcasecmp($s, $ok) === 0) return $ok;
    }
    return null;
}

/**
 * Valida uma data no formato Y-m-d ou d/m/Y. Retorna Y-m-d ou null.
 */
function _pat_aud_dataYmd(?string $raw): ?string
{
    $raw = trim((string) $raw);
    if ($raw === '') return null;
    foreach (['Y-m-d', 'd/m/Y'] as $fmt) {
        $d = DateTime::createFromFormat($fmt, $raw);
        if ($d !== false && $d->format($fmt) === $raw) return $d->format('Y-m-d');
    }
    return null;
}

// -------------------------------------------------------------------------
// Leitura
// -------------------------------------------------------------------------

/**
 * Busca uma auditoria pelo ID. Retorna array (row) ou false.
 */
function getPatAuditoria(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, idUsuario, idPatrimonio, dtIni, dtFim, status,
                    msg, enviouFoto, enviouMsg
               FROM fin_pat_auditoria
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::getPatAuditoria] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Lista auditorias com filtros opcionais e JOINs para exibir nomes.
 *
 * @param  int|null    $idUsuario     Filtra por responsável
 * @param  int|null    $idPatrimonio  Filtra por patrimônio
 * @param  string|null $status        Filtra por status (canônico)
 * @param  int|null    $ano           Filtra por YEAR(dtIni)
 * @param  string|null $busca         LIKE em nome do patrimônio ou do usuário
 * @return array|false
 */
function listaPatAuditoria(
    ?int $idUsuario = null,
    ?int $idPatrimonio = null,
    ?string $status = null,
    ?int $ano = null,
    ?string $busca = null
) {
    try {
        $sql = 'SELECT a.ID, a.idUsuario, a.idPatrimonio, a.dtIni, a.dtFim, a.status,
                       a.msg, a.enviouFoto, a.enviouMsg,
                       p.nome  AS patrimonioNome,
                       p.categoria AS patrimoniocategoria,
                       u.nome  AS usuarioNome,
                       u.curto AS usuarioCurto
                  FROM fin_pat_auditoria a
                  LEFT JOIN fin_patrimonio p ON p.ID = a.idPatrimonio
                  LEFT JOIN cad_usuario    u ON u.ID = a.idUsuario
                 WHERE 1=1';
        $params = [];

        if ($idUsuario !== null && $idUsuario > 0) {
            $sql .= ' AND a.idUsuario = :idUsuario';
            $params[':idUsuario'] = $idUsuario;
        }
        if ($idPatrimonio !== null && $idPatrimonio > 0) {
            $sql .= ' AND a.idPatrimonio = :idPatrimonio';
            $params[':idPatrimonio'] = $idPatrimonio;
        }
        if ($status !== null && $status !== '') {
            $st = _pat_aud_statusNorm($status);
            if ($st !== null) {
                $sql .= ' AND a.status = :status';
                $params[':status'] = $st;
            }
        }
        if ($ano !== null && $ano > 0) {
            $sql .= ' AND YEAR(a.dtIni) = :ano';
            $params[':ano'] = $ano;
        }
        if ($busca !== null && trim($busca) !== '') {
            $sql .= ' AND (p.nome LIKE :b OR u.nome LIKE :b OR u.curto LIKE :b)';
            $params[':b'] = '%' . trim($busca) . '%';
        }

        $sql .= ' ORDER BY a.dtIni DESC, a.ID DESC';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::listaPatAuditoria] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Retorna a auditoria "aberta" (status em PAT_AUD_STATUS_ABERTOS) de um
 * patrimônio, se existir. Retorna array (row) ou null.
 */
function patAuditoriaAbertaDoPatrimonio(int $idPatrimonio): ?array
{
    try {
        $phs = [];
        $params = [':p' => $idPatrimonio];
        foreach (PAT_AUD_STATUS_ABERTOS as $i => $st) {
            $k = ':s' . $i;
            $phs[] = $k;
            $params[$k] = $st;
        }
        $in = implode(',', $phs);

        $stmt = db()->prepare(
            "SELECT ID, idUsuario, idPatrimonio, dtIni, dtFim, status,
                    msg, enviouFoto, enviouMsg
               FROM fin_pat_auditoria
              WHERE idPatrimonio = :p
                AND status IN ($in)
              ORDER BY dtIni DESC, ID DESC
              LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::patAuditoriaAbertaDoPatrimonio] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

/**
 * Lista todas as auditorias de um patrimônio (histórico), dtIni DESC.
 *
 * @return array|false
 */
function listaPatAuditoriaDoPatrimonio(int $idPatrimonio)
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, idUsuario, idPatrimonio, dtIni, dtFim, status,
                    msg, enviouFoto, enviouMsg
               FROM fin_pat_auditoria
              WHERE idPatrimonio = :p
              ORDER BY dtIni DESC, ID DESC'
        );
        $stmt->execute([':p' => $idPatrimonio]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::listaPatAuditoriaDoPatrimonio] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Conta auditorias por status (para dashboards/telas).
 *
 * @return array<string,int>  Ex.: ['Pendente'=>3, 'Aprovado'=>1, ...]
 */
function contarPatAuditoriaPorStatus(?int $ano = null): array
{
    $out = array_fill_keys(PAT_AUD_STATUS, 0);
    try {
        $sql = 'SELECT status, COUNT(*) AS total
                  FROM fin_pat_auditoria';
        $params = [];
        if ($ano !== null && $ano > 0) {
            $sql .= ' WHERE YEAR(dtIni) = :ano';
            $params[':ano'] = $ano;
        }
        $sql .= ' GROUP BY status';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        while ($row = $stmt->fetch()) {
            $st = _pat_aud_statusNorm((string) $row['status']);
            if ($st !== null) {
                $out[$st] = (int) $row['total'];
            }
        }
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::contarPatAuditoriaPorStatus] ' . $e->getMessage(), 'ERRO');
    }
    return $out;
}

// -------------------------------------------------------------------------
// Escrita
// -------------------------------------------------------------------------

/**
 * Cria uma nova pendência de auditoria.
 *
 * Regras:
 *   - idUsuario e idPatrimonio obrigatórios e devem existir
 *   - dtIni obrigatória (Y-m-d ou d/m/Y)
 *   - status default 'Pendente'; se inválido, retorna false
 *   - dtFim: opcional para status abertos (é o prazo), obrigatório para fechados
 *   - bloqueia se já existe auditoria aberta para o mesmo patrimônio
 *   - enviouFoto e enviouMsg nascem SEMPRE 0 (novo pedido)
 *
 * @param  array<string,mixed> $dados
 * @return int|false  ID inserido ou false
 */
function gravaPatAuditoria(array $dados)
{
    try {
        $idUsuario    = (int) ($dados['idUsuario'] ?? 0);
        $idPatrimonio = (int) ($dados['idPatrimonio'] ?? 0);

        if ($idUsuario <= 0 || $idPatrimonio <= 0) {
            app_log('[fn_patrimonio::gravaPatAuditoria] idUsuario/idPatrimonio obrigatórios.', 'ERRO');
            return false;
        }

        if (getPatrimonio($idPatrimonio) === false) {
            app_log("[fn_patrimonio::gravaPatAuditoria] Patrimônio $idPatrimonio não existe.", 'ERRO');
            return false;
        }

        // Verifica usuário
        try {
            $stmt = db()->prepare('SELECT ID FROM cad_usuario WHERE ID = :id LIMIT 1');
            $stmt->execute([':id' => $idUsuario]);
            if ($stmt->fetch() === false) {
                app_log("[fn_patrimonio::gravaPatAuditoria] Usuário $idUsuario não existe.", 'ERRO');
                return false;
            }
        } catch (PDOException $e) {
            app_log('[fn_patrimonio::gravaPatAuditoria/user] ' . $e->getMessage(), 'ERRO');
            return false;
        }

        $dtIni = _pat_aud_dataYmd($dados['dtIni'] ?? '');
        if ($dtIni === null) {
            app_log('[fn_patrimonio::gravaPatAuditoria] dtIni inválida.', 'ERRO');
            return false;
        }

        $status = _pat_aud_statusNorm($dados['status'] ?? 'Pendente');
        if ($status === null) {
            app_log('[fn_patrimonio::gravaPatAuditoria] status inválido.', 'ERRO');
            return false;
        }

        // dtFim: opcional para status abertos (prazo), obrigatório para fechados
        $dtFim = null;
        $dtFimRaw = $dados['dtFim'] ?? '';
        if (trim((string) $dtFimRaw) !== '') {
            $dtFim = _pat_aud_dataYmd((string) $dtFimRaw);
            if ($dtFim === null) {
                app_log('[fn_patrimonio::gravaPatAuditoria] dtFim inválida.', 'ERRO');
                return false;
            }
            if ($dtFim < $dtIni) {
                app_log('[fn_patrimonio::gravaPatAuditoria] dtFim < dtIni.', 'ERRO');
                return false;
            }
        } elseif (in_array($status, PAT_AUD_STATUS_FECHADOS, true)) {
            app_log('[fn_patrimonio::gravaPatAuditoria] status fechado exige dtFim.', 'ERRO');
            return false;
        }

        // Regra: um patrimônio não pode ter duas auditorias abertas
        if (patAuditoriaAbertaDoPatrimonio($idPatrimonio) !== null) {
            app_log("[fn_patrimonio::gravaPatAuditoria] Patrimônio $idPatrimonio já tem auditoria aberta.", 'ERRO');
            return false;
        }

        // enviouFoto e enviouMsg nascem sempre 0 (novo pedido)
        return _pat_aud_grava([
            'idUsuario'    => $idUsuario,
            'idPatrimonio' => $idPatrimonio,
            'dtIni'        => $dtIni,
            'dtFim'        => $dtFim,
            'status'       => $status,
            'msg'          => $dados['msg'] ?? null,
            'enviouFoto'   => 0,
            'enviouMsg'    => 0,
        ]);
    } catch (Throwable $e) {
        app_log('[fn_patrimonio::gravaPatAuditoria] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Atualiza campos de uma auditoria.
 *
 * Regras:
 *   - status precisa ser canônico (PAT_AUD_STATUS)
 *   - se status fechado, dtFim obrigatória
 *   - se status aberto, dtFim = NULL
 *   - dtFim >= dtIni
 *   - enviouFoto/enviouMsg aceitam 0/1 (passados pelo caller)
 *
 * @param  int                 $id
 * @param  array<string,mixed> $dados
 * @return bool
 */
function atualizaPatAuditoria(int $id, array $dados): bool
{
    try {
        $atual = getPatAuditoria($id);
        if ($atual === false) return false;

        $dados = array_intersect_key($dados, array_flip(PAT_AUD_CAMPOS));
        if (empty($dados)) return true;

        // Normaliza status
        if (isset($dados['status'])) {
            $st = _pat_aud_statusNorm((string) $dados['status']);
            if ($st === null) {
                app_log('[fn_patrimonio::atualizaPatAuditoria] status inválido.', 'ERRO');
                return false;
            }
            $dados['status'] = $st;
        }

        // Normaliza dtIni
        if (isset($dados['dtIni'])) {
            $d = _pat_aud_dataYmd((string) $dados['dtIni']);
            if ($d === null) {
                app_log('[fn_patrimonio::atualizaPatAuditoria] dtIni inválida.', 'ERRO');
                return false;
            }
            $dados['dtIni'] = $d;
        }

        // Regra dtFim × status (usando o estado resultante)
        $statusFinal = $dados['status'] ?? (string) $atual['status'];
        $dtIniFinal  = $dados['dtIni']  ?? (string) $atual['dtIni'];
        $dtFimAtual  = $atual['dtFim'] !== null ? (string) $atual['dtFim'] : null;

        $dtFimFinal = array_key_exists('dtFim', $dados)
            ? ($dados['dtFim'] !== null && trim((string) $dados['dtFim']) !== ''
                ? _pat_aud_dataYmd((string) $dados['dtFim'])
                : null)
            : $dtFimAtual;

        if (array_key_exists('dtFim', $dados) && $dtFimFinal === null && trim((string) $dados['dtFim']) !== '') {
            app_log('[fn_patrimonio::atualizaPatAuditoria] dtFim inválida.', 'ERRO');
            return false;
        }

        if (in_array($statusFinal, PAT_AUD_STATUS_FECHADOS, true)) {
            if ($dtFimFinal === null) {
                app_log('[fn_patrimonio::atualizaPatAuditoria] status fechado exige dtFim.', 'ERRO');
                return false;
            }
            if ($dtFimFinal < $dtIniFinal) {
                app_log('[fn_patrimonio::atualizaPatAuditoria] dtFim < dtIni.', 'ERRO');
                return false;
            }
        } else {
            // status aberto → dtFim = NULL (exceto se o caller passar explicitamente)
            if (!array_key_exists('dtFim', $dados)) {
                $dtFimFinal = null;
            }
        }

        $dados['dtFim'] = $dtFimFinal;

        // Normaliza flags para 0/1 se vierem
        foreach (['enviouFoto', 'enviouMsg'] as $flag) {
            if (array_key_exists($flag, $dados)) {
                $dados[$flag] = ((int) $dados[$flag]) ? 1 : 0;
            }
        }

        return _pat_aud_atualiza($id, $dados);
    } catch (Throwable $e) {
        app_log('[fn_patrimonio::atualizaPatAuditoria] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Atalho para mudar apenas o status de uma auditoria.
 * Ajusta dtFim conforme a regra:
 *   - fechado (Aprovado/Reprovado/Vencido): exige dtFim (ou usa hoje se omitida)
 *   - aberto (Pendente/Aguardando/Adiado): dtFim = NULL
 *
 * Se o novo status for 'Pendente' (reabertura), zera enviouFoto/enviouMsg.
 *
 * @param  int         $id
 * @param  string      $novoStatus
 * @param  string|null $dtFim  Y-m-d ou d/m/Y (opcional)
 * @return bool
 */
function patAuditoriaMudarStatus(int $id, string $novoStatus, ?string $dtFim = null): bool
{
    $st = _pat_aud_statusNorm($novoStatus);
    if ($st === null) return false;

    $dados = ['status' => $st];

    if (in_array($st, PAT_AUD_STATUS_FECHADOS, true)) {
        if ($dtFim === null || trim($dtFim) === '') {
            $dados['dtFim'] = date('Y-m-d');
        } else {
            $dados['dtFim'] = $dtFim;
        }
    } else {
        $dados['dtFim'] = null;
        if ($st === 'Pendente') {
            // Reabertura: zera flags de envio
            $dados['enviouFoto'] = 0;
            $dados['enviouMsg']  = 0;
        }
    }

    return atualizaPatAuditoria($id, $dados);
}

/**
 * Apaga uma auditoria pelo ID.
 */
function apagaPatAuditoria(int $id): bool
{
    return _pat_aud_apaga($id);
}

/**
 * Apaga todas as auditorias de um patrimônio (usado em apagaPatrimonio).
 */
function apagaPatAuditoriasDoPatrimonio(int $idPatrimonio): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM fin_pat_auditoria WHERE idPatrimonio = :p');
        $stmt->execute([':p' => $idPatrimonio]);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::apagaPatAuditoriasDoPatrimonio] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// -------------------------------------------------------------------------
// Geração de pendências (regra de negócio)
// -------------------------------------------------------------------------

/**
 * Gera pendências de auditoria para todos os patrimônios ATIVOS que
 * ainda não têm uma auditoria aberta, com dtIni = hoje (ou $dtIni).
 *
 * Regra default: só patrimônios com situacao='Ativo' e com responsável
 * diferente da Federação (idUsuario != PATRIMONIO_RESPONSAVEL_FEDERACAO).
 * Se $incluirFederacao = true, inclui também os da Federação.
 *
 * @param  string|null $dtIni            Y-m-d (default hoje)
 * @param  bool        $incluirFederacao
 * @return array{ok:int,falhas:int,ignorados:int,detalhes:array<int,string>}
 */
function patAuditoriaGerarPendencias(?string $dtIni = null, bool $incluirFederacao = false): array
{
    $res = ['ok' => 0, 'falhas' => 0, 'ignorados' => 0, 'detalhes' => []];

    $dtIniYmd = $dtIni !== null ? _pat_aud_dataYmd($dtIni) : date('Y-m-d');
    if ($dtIniYmd === null) $dtIniYmd = date('Y-m-d');

    try {
        $sql = "SELECT ID, idUsuario, nome, situacao
                  FROM fin_patrimonio
                 WHERE situacao = 'Ativo'";
        if (!$incluirFederacao) {
            $sql .= ' AND idUsuario <> ' . (int) PATRIMONIO_RESPONSAVEL_FEDERACAO;
        }
        $sql .= ' ORDER BY ID ASC';

        $stmt = db()->query($sql);
        $pats = $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_patrimonio::patAuditoriaGerarPendencias] ' . $e->getMessage(), 'ERRO');
        return $res;
    }

    foreach ($pats as $p) {
        $idPat = (int) $p['ID'];
        if (patAuditoriaAbertaDoPatrimonio($idPat) !== null) {
            $res['ignorados']++;
            continue;
        }
        $id = gravaPatAuditoria([
            'idUsuario'    => (int) $p['idUsuario'],
            'idPatrimonio' => $idPat,
            'dtIni'        => $dtIniYmd,
            'status'       => 'Pendente',
        ]);
        if ($id !== false) {
            $res['ok']++;
        } else {
            $res['falhas']++;
            $res['detalhes'][] = "Patrimônio $idPat ({$p['nome']}): falha ao criar pendência";
        }
    }

    return $res;
}
