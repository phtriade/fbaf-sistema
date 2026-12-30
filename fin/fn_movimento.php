<?php
// =========================================================================
// /fin/fn_movimento.php — CRUD de fin_movimento (idClass + dt + valor + descricao)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';

const MOVIMENTO_CAMPOS = ['idClass', 'dt', 'valor', 'descricao'];

// -------------------------------------------------------------------------
// Leitura
// -------------------------------------------------------------------------

function getMovimento(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT m.ID, m.idClass, m.dt, m.valor, m.descricao,
                    c.bloco, c.circulante, c.sentido, c.categoria, c.item
               FROM fin_movimento m
               JOIN fin_classificacao c ON c.ID = m.idClass
              WHERE m.ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_movimento::getMovimento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function listaMovimento(
    ?int $ano,
    ?int $mes = null,
    ?string $nome = null,
    ?string $sentido = null,
    ?string $item = null
) {
    try {
        $sql = 'SELECT m.ID, m.idClass, m.dt, m.valor, m.descricao,
                       c.bloco, c.circulante, c.sentido, c.categoria, c.item
                  FROM fin_movimento m
                  JOIN fin_classificacao c ON c.ID = m.idClass
                 WHERE 1=1';
        $params = [];

        if ($ano !== null) {
            $sql .= ' AND YEAR(m.dt) = :ano';
            $params[':ano'] = $ano;
        }
        if ($mes !== null) {
            $sql .= ' AND MONTH(m.dt) = :mes';
            $params[':mes'] = $mes;
        }
        if ($nome !== null && trim($nome) !== '') {
            $sql .= ' AND (m.descricao LIKE :nome OR c.item LIKE :nome OR c.categoria LIKE :nome)';
            $params[':nome'] = '%' . trim($nome) . '%';
        }
        if ($sentido !== null && $sentido !== '') {
            $sql .= ' AND c.sentido = :sentido';
            $params[':sentido'] = $sentido;
        }
        if ($item !== null && $item !== '') {
            $sql .= ' AND c.item = :item';
            $params[':item'] = $item;
        }

        $sql .= ' ORDER BY m.dt DESC, m.ID DESC';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_movimento::listaMovimento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function listaMovimentoTotal(
    ?int $ano,
    ?int $mes = null,
    ?string $nome = null,
    ?string $sentido = null,
    ?string $item = null
): float {
    try {
        $sql = 'SELECT c.sentido, SUM(m.valor) AS total
                  FROM fin_movimento m
                  JOIN fin_classificacao c ON c.ID = m.idClass
                 WHERE 1=1';
        $params = [];

        if ($ano !== null) {
            $sql .= ' AND YEAR(m.dt) = :ano';
            $params[':ano'] = $ano;
        }
        if ($mes !== null) {
            $sql .= ' AND MONTH(m.dt) = :mes';
            $params[':mes'] = $mes;
        }
        if ($nome !== null && trim($nome) !== '') {
            $sql .= ' AND (m.descricao LIKE :nome OR c.item LIKE :nome OR c.categoria LIKE :nome)';
            $params[':nome'] = '%' . trim($nome) . '%';
        }
        if ($sentido !== null && $sentido !== '') {
            $sql .= ' AND c.sentido = :sentido';
            $params[':sentido'] = $sentido;
        }
        if ($item !== null && $item !== '') {
            $sql .= ' AND c.item = :item';
            $params[':item'] = $item;
        }

        $sql .= ' GROUP BY c.sentido';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);

        $total = 0.0;
        while ($row = $stmt->fetch()) {
            $v = (float) $row['total'];
            if ($row['sentido'] === 'entrada') {
                $total += $v;
            } elseif ($row['sentido'] === 'despesa') {
                $total -= $v;
            }
        }
        return $total;
    } catch (PDOException $e) {
        app_log('[fn_movimento::listaMovimentoTotal] ' . $e->getMessage(), 'ERRO');
        return 0.0;
    }
}

function anosMovimentoDisponiveis(): array
{
    $anos = [(int) date('Y')];
    try {
        $stmt = db()->query(
            'SELECT DISTINCT YEAR(dt) AS ano
               FROM fin_movimento
              WHERE dt IS NOT NULL
              ORDER BY ano DESC'
        );
        while ($row = $stmt->fetch()) {
            $a = (int) $row['ano'];
            if ($a > 0) {
                $anos[] = $a;
            }
        }
    } catch (PDOException $e) {
        app_log('[fn_movimento::anosMovimentoDisponiveis] ' . $e->getMessage(), 'ERRO');
    }
    $anos = array_values(array_unique($anos));
    rsort($anos);
    return $anos;
}

function itensMovimentoDisponiveis(): array
{
    $itens = [];
    try {
        $stmt = db()->query(
            "SELECT DISTINCT item
               FROM fin_classificacao
              WHERE item IS NOT NULL AND item <> ''
              ORDER BY item ASC"
        );
        while ($row = $stmt->fetch()) {
            $itens[] = (string) $row['item'];
        }
    } catch (PDOException $e) {
        app_log('[fn_movimento::itensMovimentoDisponiveis] ' . $e->getMessage(), 'ERRO');
    }
    return $itens;
}

// -------------------------------------------------------------------------
// Escrita
// -------------------------------------------------------------------------

function gravaMovimento(array $dados)
{
    try {
        $dados = array_intersect_key($dados, array_flip(MOVIMENTO_CAMPOS));

        if (empty($dados['idClass']) || empty($dados['dt']) || !isset($dados['valor'])) {
            app_log('[fn_movimento::gravaMovimento] Campos obrigatórios ausentes (idClass/dt/valor).', 'ERRO');
            return false;
        }
        foreach ($dados as $k => $v) {
            if ($v === '') {
                $dados[$k] = null;
            }
        }

        $cols = array_keys($dados);
        $ph   = array_map(static fn($c) => ':' . $c, $cols);
        $sql  = 'INSERT INTO fin_movimento (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

        $pdo  = db();
        $stmt = $pdo->prepare($sql);

        $params = [];
        foreach ($dados as $c => $v) {
            $params[':' . $c] = $v;
        }
        $stmt->execute($params);

        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        app_log('[fn_movimento::gravaMovimento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function atualizaMovimento(int $id, array $dados): bool
{
    try {
        $dados = array_intersect_key($dados, array_flip(MOVIMENTO_CAMPOS));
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

        $sql  = 'UPDATE fin_movimento SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_movimento::atualizaMovimento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function apagaMovimento(int $id): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM fin_movimento WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_movimento::apagaMovimento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}