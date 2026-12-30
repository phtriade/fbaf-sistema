<?php
// =========================================================================
// /fin/fn_previsao.php — Acesso à tabela fin_previsao
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';

/**
 * Busca o valor previsto de uma classificação num ano, ou null se não houver.
 */
function getPrevisao(int $ano, int $idClass): ?float
{
    try {
        $stmt = db()->prepare(
            'SELECT valor FROM fin_previsao WHERE ano = :a AND idClass = :c LIMIT 1'
        );
        $stmt->execute([':a' => $ano, ':c' => $idClass]);
        $row = $stmt->fetch();
        return $row === false ? null : (float) $row['valor'];
    } catch (PDOException $e) {
        app_log('[fn_previsao::getPrevisao] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

/**
 * Retorna mapa [idClass => valor] de todas as previsões do ano.
 *
 * @return array<int,float>
 */
function mapaPrevisoesAno(int $ano): array
{
    $map = [];
    try {
        $stmt = db()->prepare('SELECT idClass, valor FROM fin_previsao WHERE ano = :a');
        $stmt->execute([':a' => $ano]);
        while ($row = $stmt->fetch()) {
            $map[(int) $row['idClass']] = (float) $row['valor'];
        }
    } catch (PDOException $e) {
        app_log('[fn_previsao::mapaPrevisoesAno] ' . $e->getMessage(), 'ERRO');
    }
    return $map;
}

/**
 * Grava/atualiza a previsão de uma classificação no ano (upsert).
 */
function gravaPrevisao(int $ano, int $idClass, float $valor): bool
{
    try {
        $stmt = db()->prepare(
            'INSERT INTO fin_previsao (ano, idClass, valor)
             VALUES (:a, :c, :v)
             ON DUPLICATE KEY UPDATE valor = VALUES(valor)'
        );
        return $stmt->execute([
            ':a' => $ano,
            ':c' => $idClass,
            ':v' => number_format($valor, 2, '.', ''),
        ]);
    } catch (PDOException $e) {
        app_log('[fn_previsao::gravaPrevisao] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Remove a previsão de uma classificação no ano (volta ao estado "não previsto").
 */
function apagaPrevisao(int $ano, int $idClass): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM fin_previsao WHERE ano = :a AND idClass = :c');
        $stmt->execute([':a' => $ano, ':c' => $idClass]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_previsao::apagaPrevisao] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Remove todas as previsões de um ano inteiro.
 */
function apagaPrevisoesAno(int $ano): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM fin_previsao WHERE ano = :a');
        $stmt->execute([':a' => $ano]);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_previsao::apagaPrevisoesAno] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Busca as classificações das 3 categorias de "movimentação normal"
 * ordenadas por sentido (entrada, despesa), categoria, item.
 *
 * @return array<int,array{ID:int,bloco:string,circulante:string,sentido:string,categoria:string,item:string}>
 */
function listaClassificacoesMovNormal(): array
{
    $cats = ['CONTA CORRENTE', 'CRÉDITOS RECEBIDOS', 'DÍVIDA ATIVA'];
    try {
        $phs = [];
        $params = [];
        foreach ($cats as $i => $c) {
            $k = ':c' . $i;
            $phs[] = $k;
            $params[$k] = $c;
        }
        $in = implode(',', $phs);

        $stmt = db()->prepare(
            "SELECT ID, bloco, circulante, sentido, categoria, item
               FROM fin_classificacao
              WHERE UPPER(categoria) IN ($in)
              ORDER BY sentido, categoria, item"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_previsao::listaClassificacoesMovNormal] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}