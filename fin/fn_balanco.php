<?php
// =========================================================================
// /fin/fn_balanco.php — Balanço Patrimonial
//
// Funções de:
//   - leitura/escrita em fin_balanco (bloqueio por ano)
//   - cálculo do balanço patrimonial (ativo / passivo) de um ano
//
// Regra de cálculo:
//   - Item:     sentido = 'entrada' → +valor ; sentido = 'despesa' → −valor
//   - Categoria:soma dos itens (com sinal)
//   - ATIVO:    soma das entradas do ativo − soma das despesas do ativo
//   - PASSIVO:  soma das entradas do passivo − soma das despesas do passivo
//               (normalmente NEGATIVO quando há mais despesa que entrada)
//   - Saldo:    ATIVO + PASSIVO   (consistente quando = 0)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';

// Ordem das categorias dentro de cada divisão (circulante / não circulante).
// Itens fora dessas listas entram por ordem alfabética.
const BALANCO_ORDEM_CIRC_ATIVO      = ['CONTA CORRENTE', 'PROVISÕES DUVIDOSAS'];
const BALANCO_ORDEM_CIRC_PASSIVO    = ['CONTA CORRENTE', 'DÍVIDA ATIVA'];
const BALANCO_ORDEM_NAOCIRC_ATIVO   = ['CRÉDITOS RECEBIDOS', 'CRÉDITOS A RECEBER', 'OBRIGAÇÕES DE LONGO PRAZO', 'BENS IMÓVEIS'];
const BALANCO_ORDEM_NAOCIRC_PASSIVO = ['CRÉDITOS RECEBIDOS', 'CRÉDITOS A RECEBER', 'OBRIGAÇÕES DE LONGO PRAZO', 'BENS IMÓVEIS'];
const BALANCO_ULTIMO_PASSIVO        = 'PATRIMÔNIO LÍQUIDO';

// =========================================================================
// Leitura / escrita de fin_balanco
// =========================================================================

function getBalanco(int $ano): ?array
{
    try {
        $stmt = db()->prepare('SELECT ID, ano, doc, validado, fechado FROM fin_balanco WHERE ano = :a LIMIT 1');
        $stmt->execute([':a' => $ano]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    } catch (PDOException $e) {
        app_log('[fn_balanco::getBalanco] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

function isAnoFechado(int $ano): bool
{
    $b = getBalanco($ano);
    return $b !== null && ($b['fechado'] ?? 'N') === 'S';
}

function listaBalancosFechados(): array
{
    try {
        $stmt = db()->query(
            "SELECT ID, ano, doc, validado, fechado
               FROM fin_balanco
              WHERE fechado = 'S'
              ORDER BY ano DESC"
        );
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_balanco::listaBalancosFechados] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}

function fecharAno(int $ano, bool $fechar): bool
{
    try {
        $existe = getBalanco($ano);
        if ($existe === null) {
            $stmt = db()->prepare('INSERT INTO fin_balanco (ano, fechado) VALUES (:a, :f)');
            $stmt->execute([':a' => $ano, ':f' => $fechar ? 'S' : 'N']);
            return true;
        }
        $stmt = db()->prepare('UPDATE fin_balanco SET fechado = :f WHERE ano = :a');
        $stmt->execute([':f' => $fechar ? 'S' : 'N', ':a' => $ano]);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_balanco::fecharAno] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function salvaDocBalanco(int $ano, string $doc): bool
{
    try {
        $existe = getBalanco($ano);
        if ($existe === null) {
            $stmt = db()->prepare('INSERT INTO fin_balanco (ano, doc, fechado) VALUES (:a, :d, :f)');
            $stmt->execute([':a' => $ano, ':d' => $doc, ':f' => 'N']);
            return true;
        }
        $stmt = db()->prepare('UPDATE fin_balanco SET doc = :d WHERE ano = :a');
        $stmt->execute([':d' => $doc, ':a' => $ano]);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_balanco::salvaDocBalanco] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// Cálculo do Balanço Patrimonial
// =========================================================================

/**
 * Retorna a estrutura completa do balanço de um ano:
 *   [
 *     'ano'      => int,
 *     'ativo'    => [ 'circulante' => [cats...], 'nao_circulante' => [cats...], 'total' => float ],
 *     'passivo'  => [ 'circulante' => [cats...], 'nao_circulante' => [cats...], 'total' => float ],
 *     'saldo'    => float,
 *     'consistente' => bool,
 *   ]
 *
 * Cada categoria é:
 *   ['categoria' => string, 'itens' => [['item'=>..., 'valor'=>...]], 'total' => float]
 *
 * Regras:
 *   - bloco ativo/passivo e circulante/não-circulante vêm de fin_classificacao
 *   - valor do item = Σ(entradas) − Σ(despesas) da classificação no ano
 *   - total do bloco = soma dos itens (com sinal)
 *   - saldo = ativo.total + passivo.total   (passivo normalmente negativo)
 *   - ordem: conforme BALANCO_ORDEM_*, alfabética no resto;
 *     PATRIMÔNIO LÍQUIDO sempre por último no passivo.
 */
function calcularBalanco(int $ano): array
{
    $out = [
        'ano'     => $ano,
        'ativo'   => ['circulante' => [], 'nao_circulante' => [], 'total' => 0.0],
        'passivo' => ['circulante' => [], 'nao_circulante' => [], 'total' => 0.0],
        'saldo'   => 0.0,
        'consistente' => false,
    ];

    try {
        // Agrega por classificação somando com sinal conforme o sentido:
        //   entrada → +valor ; despesa → −valor
        $sql = "SELECT c.ID, c.bloco, c.circulante, c.categoria, c.item,
                       COALESCE(SUM(
                           CASE WHEN c.sentido = 'despesa' THEN -m.valor ELSE m.valor END
                       ), 0) AS total
                  FROM fin_classificacao c
                  LEFT JOIN fin_movimento m
                         ON m.idClass = c.ID
                        AND YEAR(m.dt) = :ano
                 GROUP BY c.ID, c.bloco, c.circulante, c.categoria, c.item, c.sentido";

        $stmt = db()->prepare($sql);
        $stmt->execute([':ano' => $ano]);
        $rows = $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_balanco::calcularBalanco] ' . $e->getMessage(), 'ERRO');
        return $out;
    }

    // Agrupa em [bloco][circ/naocirc][categoria][] = itens
    $tree = [
        'ativo'   => ['circulante' => [], 'nao-circulante' => []],
        'passivo' => ['circulante' => [], 'nao-circulante' => []],
    ];

    foreach ($rows as $r) {
        $bloco = strtolower((string) $r['bloco']);
        if (!in_array($bloco, ['ativo', 'passivo'], true)) continue;

        $circRaw = strtolower((string) $r['circulante']);
        $circ = ($circRaw === 'não' || $circRaw === 'nao' || strpos($circRaw, 'nao') === 0)
            ? 'nao-circulante'
            : 'circulante';

        $cat = strtoupper(trim((string) ($r['categoria'] ?? '')));
        if ($cat === '') $cat = 'OUTROS';

        $item  = (string) $r['item'];
        $valor = (float) $r['total'];

        if (!isset($tree[$bloco][$circ][$cat])) {
            $tree[$bloco][$circ][$cat] = [];
        }
        $tree[$bloco][$circ][$cat][] = ['item' => $item, 'valor' => $valor];
    }

    // Ordena categorias dentro de cada bloco/divisão
    $ordenarCats = static function (array $cats, array $ordem, ?string $ultimo = null): array {
        uksort($cats, static function ($a, $b) use ($ordem, $ultimo) {
            if ($ultimo !== null && $a === $ultimo && $b !== $ultimo) return 1;
            if ($ultimo !== null && $b === $ultimo && $a !== $ultimo) return -1;
            $ia = array_search($a, $ordem, true);
            $ib = array_search($b, $ordem, true);
            if ($ia !== false && $ib !== false) return $ia <=> $ib;
            if ($ia !== false) return -1;
            if ($ib !== false) return 1;
            return strcmp($a, $b);
        });
        return $cats;
    };

    $montarSecao = static function (array $cats, array $ordem, ?string $ultimo = null) use ($ordenarCats): array {
        $cats  = $ordenarCats($cats, $ordem, $ultimo);
        $secao = [];
        $totalGeral = 0.0;

        foreach ($cats as $cat => $itens) {
            // Ordena itens por nome
            usort($itens, static fn($a, $b) => strcmp($a['item'], $b['item']));

            $totalCat = 0.0;
            foreach ($itens as $i) {
                $totalCat += $i['valor'];
            }

            $secao[] = [
                'categoria' => $cat,
                'itens'     => $itens,
                'total'     => round($totalCat, 2),
            ];
            $totalGeral += $totalCat;
        }

        return ['secao' => $secao, 'total' => round($totalGeral, 2)];
    };

    // ATIVO
    $aCirc    = $montarSecao($tree['ativo']['circulante'],       BALANCO_ORDEM_CIRC_ATIVO);
    $aNaoCirc = $montarSecao($tree['ativo']['nao-circulante'],   BALANCO_ORDEM_NAOCIRC_ATIVO);

    // PASSIVO
    $pCirc    = $montarSecao($tree['passivo']['circulante'],     BALANCO_ORDEM_CIRC_PASSIVO);
    $pNaoCirc = $montarSecao($tree['passivo']['nao-circulante'], BALANCO_ORDEM_NAOCIRC_PASSIVO, BALANCO_ULTIMO_PASSIVO);

    $out['ativo']['circulante']     = $aCirc['secao'];
    $out['ativo']['nao_circulante'] = $aNaoCirc['secao'];
    $out['ativo']['total']          = round($aCirc['total'] + $aNaoCirc['total'], 2);

    $out['passivo']['circulante']     = $pCirc['secao'];
    $out['passivo']['nao_circulante'] = $pNaoCirc['secao'];
    $out['passivo']['total']          = round($pCirc['total'] + $pNaoCirc['total'], 2);

    // Passivo é normalmente negativo (despesas > entradas); saldo = ativo + passivo
    $out['saldo'] = round($out['ativo']['total'] + $out['passivo']['total'], 2);
    $out['consistente'] = (abs($out['saldo']) < 0.01);

    return $out;
}

/**
 * Retorna os anos disponíveis para o balanço (com movimentações,
 * presentes em fin_balanco ou o atual).
 */
function anosBalancoDisponiveis(): array
{
    $anos = [(int) date('Y')];
    try {
        $stmt = db()->query(
            'SELECT DISTINCT YEAR(dt) AS ano FROM fin_movimento WHERE dt IS NOT NULL ORDER BY ano DESC'
        );
        while ($r = $stmt->fetch()) {
            $a = (int) $r['ano'];
            if ($a > 0) $anos[] = $a;
        }
        $stmt = db()->query('SELECT ano FROM fin_balanco ORDER BY ano DESC');
        while ($r = $stmt->fetch()) {
            $a = (int) $r['ano'];
            if ($a > 0) $anos[] = $a;
        }
    } catch (PDOException $e) {
        app_log('[fn_balanco::anosBalancoDisponiveis] ' . $e->getMessage(), 'ERRO');
    }
    $anos = array_values(array_unique($anos));
    rsort($anos);
    return $anos;
}