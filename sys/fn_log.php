<?php
// ================================================
// Funções de acesso à tabela sys_log.
// Este arquivo fica em /sys (bloqueado via .htaccess) e só deve ser
// incluído por outros scripts PHP via require_once.
// ================================================

declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Busca um log pelo ID.
 * Retorna array associativo com todos os campos a partir do campo
 * seguinte ao ID (ou seja: idUsuario, idClube, tipo, dt, descricao).
 * Retorna false se o ID não existir ou em caso de erro.
 *
 * @param  int         $id  ID do log
 * @return array|false
 */
function getLog(int $id)
{
    try {
        $pdo = db();
        $stmt = $pdo->prepare(
            'SELECT idUsuario, idClube, tipo, dt, descricao
               FROM sys_log
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_log::getLog] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Lista logs filtrando por intervalo de datas e/ou tipo.
 *
 * - $dt_ini = null  → não limita pela data inicial
 * - $dt_fim = null  → não limita pela data final
 * - $tipo   = null  → mostra todos os tipos
 *
 * As datas devem vir no formato 'YYYY-MM-DD' (o mesmo usado no MySQL).
 * Retorna array de linhas (cada linha é um array associativo com
 * ID, idUsuario, idClube, tipo, dt, descricao) ou false em caso de erro.
 *
 * @param  string|null $dt_ini
 * @param  string|null $dt_fim
 * @param  string|null $tipo
 * @return array|false
 */
function listaLog(?string $dt_ini = null, ?string $dt_fim = null, ?string $tipo = null)
{
    try {
        $pdo = db();

        $sql    = 'SELECT ID, idUsuario, idClube, tipo, dt, descricao
                     FROM sys_log
                    WHERE 1=1';
        $params = [];

        if ($dt_ini !== null && $dt_ini !== '') {
            // Inclui o dia inteiro a partir de 00:00:00
            $sql .= ' AND dt >= :dt_ini';
            $params[':dt_ini'] = $dt_ini . ' 00:00:00';
        }

        if ($dt_fim !== null && $dt_fim !== '') {
            // Inclui o dia inteiro até 23:59:59
            // (usa < DATE_ADD(...) para ser robusto se um dia a coluna
            //  virar DATETIME(6) com microssegundos)
            $sql .= ' AND dt < DATE_ADD(:dt_fim, INTERVAL 1 DAY)';
            $params[':dt_fim'] = $dt_fim;
        }

        if ($tipo !== null && $tipo !== '') {
            $sql .= ' AND tipo = :tipo';
            $params[':tipo'] = $tipo;
        }

        $sql .= ' ORDER BY dt DESC, ID DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_log::listaLog] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Insere um novo log.
 * Campos nullable podem ser passados como null.
 * Retorna true em sucesso ou false em caso de erro.
 *
 * @param  int|null    $idUsuario
 * @param  int|null    $idClube
 * @param  string|null $tipo       (máx. 10 chars)
 * @param  string|null $descricao  (máx. 255 chars)
 * @return bool
 */
function gravaLog(?int $idUsuario, ?int $idClube, ?string $tipo, ?string $descricao): bool
{
    try {
        $pdo = db();
        $stmt = $pdo->prepare(
            'INSERT INTO sys_log (idUsuario, idClube, tipo, descricao)
             VALUES (:idUsuario, :idClube, :tipo, :descricao)'
        );

        return $stmt->execute([
            ':idUsuario' => $idUsuario,
            ':idClube'   => $idClube,
            ':tipo'      => $tipo,
            ':descricao' => $descricao,
        ]);
    } catch (PDOException $e) {
        app_log('[fn_log::gravaLog] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Apaga um log específico pelo ID.
 * Retorna true se um registro foi removido, false caso contrário
 * (ID inexistente ou erro).
 *
 * @param  int  $id
 * @return bool
 */
function apagaLog(int $id): bool
{
    try {
        $pdo = db();
        $stmt = $pdo->prepare('DELETE FROM sys_log WHERE ID = :id');
        $stmt->execute([':id' => $id]);

        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_log::apagaLog] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}