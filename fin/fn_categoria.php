<?php
// =========================================================================
// /fin/fn_categoria.php — CRUD de fin_classificacao (categorias/itens)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';

const CATEGORIA_CAMPOS = ['bloco', 'circulante', 'sentido', 'categoria', 'item'];

// -------------------------------------------------------------------------
// Leitura
// -------------------------------------------------------------------------

/**
 * Busca uma classificação pelo ID (retorna todos os campos após o ID) ou false.
 */
function getCategoria(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT bloco, circulante, sentido, categoria, item
               FROM fin_classificacao
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_categoria::getCategoria] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Busca classificação pelo item (UNIQUE). Retorna linha ou false.
 */
function getCategoriaPorItem(string $item)
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, bloco, circulante, sentido, categoria, item
               FROM fin_classificacao
              WHERE item = :i
              LIMIT 1'
        );
        $stmt->execute([':i' => $item]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_categoria::getCategoriaPorItem] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Lista classificações, com quantidade de movimentações em uso.
 *
 * @param  string|null $bloco    ativo|passivo
 * @param  string|null $sentido  entrada|despesa
 * @param  string|null $busca    LIKE em item ou categoria
 * @return array|false
 */
function listaCategoria(?string $bloco = null, ?string $sentido = null, ?string $busca = null)
{
    try {
        $sql = 'SELECT c.ID, c.bloco, c.circulante, c.sentido, c.categoria, c.item,
                       (SELECT COUNT(*) FROM fin_movimento m WHERE m.idClass = c.ID) AS qtd_movs
                  FROM fin_classificacao c
                 WHERE 1=1';
        $params = [];

        if ($bloco !== null && $bloco !== '') {
            $sql .= ' AND c.bloco = :bloco';
            $params[':bloco'] = $bloco;
        }
        if ($sentido !== null && $sentido !== '') {
            $sql .= ' AND c.sentido = :sentido';
            $params[':sentido'] = $sentido;
        }
        if ($busca !== null && trim($busca) !== '') {
            $sql .= ' AND (c.item LIKE :b OR c.categoria LIKE :b)';
            $params[':b'] = '%' . trim($busca) . '%';
        }

        $sql .= ' ORDER BY c.item ASC, c.categoria ASC';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_categoria::listaCategoria] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Lista TODAS as classificações (sem contagem) — para popular dropdowns.
 *
 * @return array|false
 */
function listaCategoriaParaCombo()
{
    try {
        $stmt = db()->query(
            'SELECT ID, bloco, circulante, sentido, categoria, item
               FROM fin_classificacao
              ORDER BY sentido, item'
        );
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_categoria::listaCategoriaParaCombo] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// -------------------------------------------------------------------------
// Escrita
// -------------------------------------------------------------------------

/**
 * Insere uma nova classificação.
 * Retorna ID inserido ou false.
 *
 * @param  array<string,mixed> $dados
 * @return int|false
 */
function gravaCategoria(array $dados)
{
    try {
        $dados = array_intersect_key($dados, array_flip(CATEGORIA_CAMPOS));

        if (empty($dados['item'])) {
            app_log('[fn_categoria::gravaCategoria] Campo "item" obrigatório.', 'ERRO');
            return false;
        }
        if (empty($dados['bloco']) || empty($dados['sentido']) || empty($dados['circulante'])) {
            app_log('[fn_categoria::gravaCategoria] Campos bloco/circulante/sentido obrigatórios.', 'ERRO');
            return false;
        }

        foreach ($dados as $k => $v) {
            if ($v === '') {
                $dados[$k] = null;
            }
        }

        $cols = array_keys($dados);
        $ph   = array_map(static fn($c) => ':' . $c, $cols);
        $sql  = 'INSERT INTO fin_classificacao (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

        $pdo  = db();
        $stmt = $pdo->prepare($sql);

        $params = [];
        foreach ($dados as $c => $v) {
            $params[':' . $c] = $v;
        }
        $stmt->execute($params);

        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        app_log('[fn_categoria::gravaCategoria] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Atualiza uma classificação pelo ID.
 */
function atualizaCategoria(int $id, array $dados): bool
{
    try {
        $dados = array_intersect_key($dados, array_flip(CATEGORIA_CAMPOS));
        if (empty($dados)) {
            return true;
        }
        foreach ($dados as $k => $v) {
            if ($v === '') {
                $dados[$k] = null;
            }
        }

        $sets   = [];
        $params = [':ID' => $id];
        foreach ($dados as $c => $v) {
            $sets[] = "$c = :$c";
            $params[":$c"] = $v;
        }

        $sql  = 'UPDATE fin_classificacao SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_categoria::atualizaCategoria] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Conta movimentações que usam esta classificação.
 */
function categoriaEmUso(int $id): int
{
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM fin_movimento WHERE idClass = :id');
        $stmt->execute([':id' => $id]);
        return (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        app_log('[fn_categoria::categoriaEmUso] ' . $e->getMessage(), 'ERRO');
        return 0;
    }
}

/**
 * Apaga uma classificação — bloqueia se estiver em uso.
 *
 * @return bool  true = apagou; false = não existe, em uso ou erro
 */
function apagaCategoria(int $id): bool
{
    try {
        if (categoriaEmUso($id) > 0) {
            app_log("[fn_categoria::apagaCategoria] Bloqueado: classificação $id em uso.", 'AVISO');
            return false;
        }
        $stmt = db()->prepare('DELETE FROM fin_classificacao WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_categoria::apagaCategoria] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}