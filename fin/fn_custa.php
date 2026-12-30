<?php
// =========================================================================
// /fin/fn_custa.php — CRUD de fin_custas + cálculo de desconto
//
// Modelo:
//   - item               : descrição (UNIQUE)
//   - txBase             : valor cheio do item
//   - seProjetoSocial    : % de desconto se projeto='S'
//   - seSub18            : % de desconto se idade < 18
//   - se60Mais           : % de desconto se idade >= 60
//   - seParatleta        : % de desconto se classificacao preenchida
//   - seVista            : % de desconto se pagamento à vista (PIX/Boleto/Cartão 1x)
//   - sePresidencia      : % de desconto se acessDiretoria='Presidencia'
//   - seConselho         : % de desconto se acessDiretoria='Conselho'
//
// Lógica de cálculo:
//   - Maior percentual entre as regras aplicáveis (exceto seVista).
//   - Se pagamento à vista (aVista=true), soma-se o valor de seVista
//     ao maior percentual, limitado a 100%.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';

const CUSTA_CAMPOS = [
    'item', 'txBase',
    'seProjetoSocial', 'seSub18', 'se60Mais', 'seParatleta',
    'seVista', 'sePresidencia', 'seConselho',
];

const CUSTA_DESCONTOS = [
    'seProjetoSocial', 'seSub18', 'se60Mais', 'seParatleta',
    'seVista', 'sePresidencia', 'seConselho',
];

// =========================================================================
// Leitura
// =========================================================================

function getCusta(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT item, txBase,
                    seProjetoSocial, seSub18, se60Mais, seParatleta,
                    seVista, sePresidencia, seConselho
               FROM fin_custas
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_custa::getCusta] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function listaCustas()
{
    try {
        $stmt = db()->query(
            'SELECT ID, item, txBase,
                    seProjetoSocial, seSub18, se60Mais, seParatleta,
                    seVista, sePresidencia, seConselho
               FROM fin_custas
              ORDER BY item ASC'
        );
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_custa::listaCustas] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function listaCustasParaCombo(): array
{
    try {
        $stmt = db()->query(
            'SELECT ID, item, txBase
               FROM fin_custas
              ORDER BY item ASC'
        );
        $out = [];
        while ($row = $stmt->fetch()) {
            $out[] = [
                'ID'     => (int) $row['ID'],
                'item'   => (string) $row['item'],
                'txBase' => (float) $row['txBase'],
            ];
        }
        return $out;
    } catch (PDOException $e) {
        app_log('[fn_custa::listaCustasParaCombo] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}

function getCustaPorItem(string $item): ?array
{
    try {
        $item = trim($item);
        if ($item === '') return null;
        $stmt = db()->prepare(
            'SELECT ID, item, txBase,
                    seProjetoSocial, seSub18, se60Mais, seParatleta,
                    seVista, sePresidencia, seConselho
               FROM fin_custas
              WHERE item = :i
              LIMIT 1'
        );
        $stmt->execute([':i' => $item]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    } catch (PDOException $e) {
        app_log('[fn_custa::getCustaPorItem] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

// =========================================================================
// Escrita
// =========================================================================

function gravaCusta(array $dados)
{
    try {
        $dados = array_intersect_key($dados, array_flip(CUSTA_CAMPOS));

        $item = trim((string) ($dados['item'] ?? ''));
        if ($item === '') {
            app_log('[fn_custa::gravaCusta] Campo "item" obrigatório.', 'ERRO');
            return false;
        }
        $dados['item'] = $item;

        if (!isset($dados['txBase'])) $dados['txBase'] = 0.00;
        foreach (CUSTA_DESCONTOS as $c) {
            if (!isset($dados[$c])) $dados[$c] = 0;
            $v = (int) $dados[$c];
            if ($v < 0)   $v = 0;
            if ($v > 100) $v = 100;
            $dados[$c] = $v;
        }

        $cols = array_keys($dados);
        $ph   = array_map(static fn($c) => ':' . $c, $cols);
        $sql  = 'INSERT INTO fin_custas (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

        $pdo  = db();
        $stmt = $pdo->prepare($sql);
        $params = [];
        foreach ($dados as $c => $v) $params[':' . $c] = $v;
        $stmt->execute($params);

        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        app_log('[fn_custa::gravaCusta] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function atualizaCusta(int $id, array $dados): bool
{
    try {
        $dados = array_intersect_key($dados, array_flip(CUSTA_CAMPOS));
        if (empty($dados)) return true;

        if (array_key_exists('item', $dados)) {
            $dados['item'] = trim((string) $dados['item']);
            if ($dados['item'] === '') unset($dados['item']);
        }

        foreach (CUSTA_DESCONTOS as $c) {
            if (isset($dados[$c])) {
                $v = (int) $dados[$c];
                if ($v < 0)   $v = 0;
                if ($v > 100) $v = 100;
                $dados[$c] = $v;
            }
        }

        if (empty($dados)) return true;

        $sets   = [];
        $params = [':ID' => $id];
        foreach ($dados as $c => $v) {
            $sets[] = "$c = :$c";
            $params[":$c"] = $v;
        }
        $sql  = 'UPDATE fin_custas SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_custa::atualizaCusta] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function apagaCusta(int $id): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM fin_custas WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_custa::apagaCusta] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function apagaCustasTodas(): bool
{
    try {
        db()->exec('DELETE FROM fin_custas');
        return true;
    } catch (PDOException $e) {
        app_log('[fn_custa::apagaCustasTodas] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// Cálculo de taxa com descontos
// =========================================================================

function _custa_idade(?string $dtNasc): ?int
{
    if (empty($dtNasc)) return null;
    try {
        $birth = new DateTime($dtNasc);
        $today = new DateTime('today');
        if ($birth > $today) return null;
        return $birth->diff($today)->y;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Calcula o desconto aplicável.
 *
 * Regra:
 *   - Maior percentual entre as regras aplicáveis (exceto seVista)
 *   - Se aVista = true, soma-se o valor de seVista ao maior,
 *     limitando o total a 100%.
 */
function calcularTaxaCusta(array $custa, array $contexto): array
{
    $base = round((float) ($custa['txBase'] ?? 0), 2);

    $candidatos = [];

    // 1) Projeto Social
    if (!empty($custa['seProjetoSocial']) && ($contexto['projeto'] ?? null) === 'S') {
        $candidatos[] = ['regra' => 'Projeto Social', 'pct' => (int) $custa['seProjetoSocial']];
    }

    // 2) Sub 18
    if (!empty($custa['seSub18'])) {
        $idade = _custa_idade($contexto['dtNasc'] ?? null);
        if ($idade !== null && $idade < 18) {
            $candidatos[] = ['regra' => 'Sub 18', 'pct' => (int) $custa['seSub18']];
        }
    }

    // 3) 60 anos ou mais
    if (!empty($custa['se60Mais'])) {
        $idade = _custa_idade($contexto['dtNasc'] ?? null);
        if ($idade !== null && $idade >= 60) {
            $candidatos[] = ['regra' => '60 anos ou mais', 'pct' => (int) $custa['se60Mais']];
        }
    }

    // 4) Paratleta
    if (!empty($custa['seParatleta'])) {
        $class = $contexto['classificacao'] ?? null;
        if ($class !== null && $class !== '' && $class !== 'Não') {
            $candidatos[] = ['regra' => 'Paratleta', 'pct' => (int) $custa['seParatleta']];
        }
    }

    // 5) Presidência
    if (!empty($custa['sePresidencia']) && ($contexto['acessDiretoria'] ?? '') === 'Presidencia') {
        $candidatos[] = ['regra' => 'Presidência', 'pct' => (int) $custa['sePresidencia']];
    }

    // 6) Conselho
    if (!empty($custa['seConselho']) && ($contexto['acessDiretoria'] ?? '') === 'Conselho') {
        $candidatos[] = ['regra' => 'Conselho', 'pct' => (int) $custa['seConselho']];
    }

    // Pega o MAIOR percentual entre as regras aplicáveis (exceto à vista)
    $maiorPct = 0;
    $regraMaior = null;
    foreach ($candidatos as $cand) {
        if ($cand['pct'] > $maiorPct) {
            $maiorPct = $cand['pct'];
            $regraMaior = $cand['regra'];
        }
    }

    $detalhes = [];
    if ($regraMaior !== null) {
        $detalhes[] = ['regra' => $regraMaior, 'pct' => $maiorPct];
    }

    // Bônus à vista: usa o valor configurado em seVista (não mais fixo em 10%)
    if (!empty($contexto['aVista'])) {
        $pctVista = (int) ($custa['seVista'] ?? 0);
        if ($pctVista > 0) {
            $maiorPct += $pctVista;
            $detalhes[] = ['regra' => 'À vista', 'pct' => $pctVista];
        }
    }

    if ($maiorPct > 100) $maiorPct = 100;

    $descontoValor = round($base * ($maiorPct / 100), 2);
    $valorFinal    = round($base - $descontoValor, 2);

    return [
        'base'           => $base,
        'desconto_pct'   => $maiorPct,
        'desconto_valor' => $descontoValor,
        'valor_final'    => $valorFinal,
        'detalhes'       => $detalhes,
    ];
}

function contextoUsuario(int $idUsuario, bool $aVista = false)
{
    try {
        $stmt = db()->prepare(
            'SELECT projeto, dtNasc, classificacao, acessDiretoria
               FROM cad_usuario
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $idUsuario]);
        $row = $stmt->fetch();
        if ($row === false) return false;

        return [
            'projeto'        => $row['projeto']        ?? null,
            'dtNasc'         => $row['dtNasc']         ?? null,
            'classificacao'  => $row['classificacao']  ?? null,
            'acessDiretoria' => $row['acessDiretoria'] ?? 'Não',
            'aVista'         => $aVista,
        ];
    } catch (PDOException $e) {
        app_log('[fn_custa::contextoUsuario] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function calcularTaxaParaUsuario(int $idCusta, int $idUsuario, bool $aVista = false): array
{
    $custa = getCusta($idCusta);
    if ($custa === false) {
        return ['ok' => false, 'erro' => 'Custa não encontrada.'];
    }
    $ctx = contextoUsuario($idUsuario, $aVista);
    if ($ctx === false) {
        return ['ok' => false, 'erro' => 'Usuário não encontrado.'];
    }
    $calc = calcularTaxaCusta($custa, $ctx);

    return [
        'ok'             => true,
        'custa'          => [
            'ID'   => $idCusta,
            'item' => (string) $custa['item'],
        ],
        'base'           => $calc['base'],
        'desconto_pct'   => $calc['desconto_pct'],
        'desconto_valor' => $calc['desconto_valor'],
        'valor_final'    => $calc['valor_final'],
        'detalhes'       => $calc['detalhes'],
    ];
}