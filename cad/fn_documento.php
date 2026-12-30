<?php
// ==================================================================================
// Funções de acesso à tabela cad_documento.
// Regra de vínculo: cada documento pertence a EXATAMENTE UM dono
// (idUsuario OU idClube, nunca os dois e nunca nenhum).
// A validação é feita em PHP em gravaDocumento/atualizaDocumento.
// ==================================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';

const DOCUMENTO_CAMPOS = ['idUsuario', 'idClube', 'tipo', 'doc', 'validado'];

/**
 * Valida a regra "exatamente um dono".
 *
 * @param int|null $idUsuario
 * @param int|null $idClube
 * @return bool
 */
function _docDonoValido(?int $idUsuario, ?int $idClube): bool
{
    return ($idUsuario !== null && $idClube === null)
        || ($idUsuario === null && $idClube !== null);
}

/**
 * Busca um documento pelo ID (todos os campos após o ID) ou false.
 *
 * @param  int         $id
 * @return array|false
 */
function getDocumento(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT idUsuario, idClube, tipo, doc, validado
               FROM cad_documento
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_documento::getDocumento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Lista documentos filtrando por usuário, clube, tipo e/ou validado.
 * Todos os filtros são opcionais.
 *
 * @param  int|null    $idUsuario
 * @param  int|null    $idClube
 * @param  string|null $tipo
 * @param  string|null $validado  'S' / 'N'
 * @return array|false
 */
function listaDocumento(
    ?int $idUsuario = null,
    ?int $idClube = null,
    ?string $tipo = null,
    ?string $validado = null
) {
    try {
        $pdo    = db();
        $sql    = 'SELECT ID, idUsuario, idClube, tipo, doc, validado
                     FROM cad_documento
                    WHERE 1=1';
        $params = [];

        if ($idUsuario !== null) {
            $sql .= ' AND idUsuario = :idUsuario';
            $params[':idUsuario'] = $idUsuario;
        }
        if ($idClube !== null) {
            $sql .= ' AND idClube = :idClube';
            $params[':idClube'] = $idClube;
        }
        if ($tipo !== null && $tipo !== '') {
            $sql .= ' AND tipo = :tipo';
            $params[':tipo'] = $tipo;
        }
        if ($validado !== null && $validado !== '') {
            $sql .= ' AND validado = :validado';
            $params[':validado'] = $validado;
        }

        $sql .= ' ORDER BY ID DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_documento::listaDocumento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Insere um novo documento.
 * Retorna ID inserido ou false.
 *
 * @param  array<string,mixed> $dados
 * @return int|false
 */
function gravaDocumento(array $dados)
{
    try {
        $dados = array_intersect_key($dados, array_flip(DOCUMENTO_CAMPOS));

        $idUsuario = isset($dados['idUsuario']) && $dados['idUsuario'] !== '' ? (int) $dados['idUsuario'] : null;
        $idClube   = isset($dados['idClube'])   && $dados['idClube']   !== '' ? (int) $dados['idClube']   : null;

        if (!_docDonoValido($idUsuario, $idClube)) {
            app_log('[fn_documento::gravaDocumento] Documento deve ter exatamente um dono (idUsuario OU idClube).', 'ERRO');
            return false;
        }

        $dados['idUsuario'] = $idUsuario;
        $dados['idClube']   = $idClube;
        if (!isset($dados['validado']) || $dados['validado'] === '' || $dados['validado'] === null) {
            $dados['validado'] = 'N';
        }

        $cols = array_keys($dados);
        $ph   = array_map(static fn($c) => ':' . $c, $cols);
        $sql  = 'INSERT INTO cad_documento (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

        $pdo  = db();
        $stmt = $pdo->prepare($sql);

        $params = [];
        foreach ($dados as $c => $v) {
            $params[':' . $c] = $v;
        }

        $stmt->execute($params);

        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        app_log('[fn_documento::gravaDocumento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Atualiza campos de um documento pelo ID.
 * Valida a regra de dono se idUsuario/idClube forem alterados.
 *
 * @param  int                 $id
 * @param  array<string,mixed> $dados
 * @return bool
 */
function atualizaDocumento(int $id, array $dados): bool
{
    try {
        $dados = array_intersect_key($dados, array_flip(DOCUMENTO_CAMPOS));
        if (empty($dados)) {
            return true;
        }

        // Se idUsuario ou idClube foram passados, revalida regra do dono
        if (array_key_exists('idUsuario', $dados) || array_key_exists('idClube', $dados)) {
            $atual = getDocumento($id);
            if ($atual === false) {
                return false;
            }
            $novoU = array_key_exists('idUsuario', $dados)
                ? ($dados['idUsuario'] !== '' && $dados['idUsuario'] !== null ? (int) $dados['idUsuario'] : null)
                : ($atual['idUsuario'] !== null ? (int) $atual['idUsuario'] : null);
            $novoC = array_key_exists('idClube', $dados)
                ? ($dados['idClube'] !== '' && $dados['idClube'] !== null ? (int) $dados['idClube'] : null)
                : ($atual['idClube'] !== null ? (int) $atual['idClube'] : null);

            if (!_docDonoValido($novoU, $novoC)) {
                app_log('[fn_documento::atualizaDocumento] Atualização violaria regra de dono único.', 'ERRO');
                return false;
            }
            $dados['idUsuario'] = $novoU;
            $dados['idClube']   = $novoC;
        }

        $sets   = [];
        $params = [':ID' => $id];
        foreach ($dados as $c => $v) {
            if ($v === '') {
                $v = null;
            }
            $sets[] = "$c = :$c";
            $params[":$c"] = $v;
        }

        $sql  = 'UPDATE cad_documento SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);

        return true;
    } catch (PDOException $e) {
        app_log('[fn_documento::atualizaDocumento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Atalho para marcar/desmarcar um documento como validado.
 *
 * @param  int    $id
 * @param  string $validado  'S' ou 'N'
 * @return bool
 */
function validaDocumento(int $id, string $validado = 'S'): bool
{
    return atualizaDocumento($id, ['validado' => $validado]);
}

/**
 * Apaga um documento pelo ID.
 *
 * @param  int  $id
 * @return bool
 */
function apagaDocumento(int $id): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM cad_documento WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_documento::apagaDocumento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}