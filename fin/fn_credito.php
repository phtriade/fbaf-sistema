<?php
// =========================================================================
// /fin/fn_credito.php — Dívidas e multas (tabela fin_creditos)
//
// Cada registro gera uma cobrança local em sys_pagamento (status PENDING,
// ainda sem ASAAS). A situação exibida vem sempre de sys_pagamento.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_pagamento.php';

const CREDITO_TIPOS         = ['divida', 'multa'];
const CREDITO_USUARIO_MIN   = 1100;          // abaixo disso são só logins
const CREDITO_VALOR_MAX     = 99999999.99;   // limite de sys_pagamento.valor
const CREDITO_DESCRICAO_MAX = 100;

/** Situações em que há dinheiro envolvido: o registro não pode ser apagado. */
const CREDITO_STATUS_TRAVADOS = [
    'RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH', 'REFUNDED', 'REFUND_REQUESTED',
    'REFUND_IN_PROGRESS', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE',
    'AWAITING_CHARGEBACK_REVERSAL', 'DUNNING_RECEIVED',
];

function creditoStatusRotulo(string $status): string
{
    $map = [
        'PENDING'          => 'PENDENTE',
        'RECEIVED'         => 'PAGO',
        'CONFIRMED'        => 'CONFIRMADO',
        'RECEIVED_IN_CASH' => 'PAGO EM DINHEIRO',
        'OVERDUE'          => 'VENCIDO',
        'REFUNDED'         => 'ESTORNADO',
        'DELETED'          => 'CANCELADO',
        'DECLINED'         => 'RECUSADO',
    ];
    return $map[strtoupper($status)] ?? ($status !== '' ? $status : 'SEM COBRANÇA');
}

/** Aceita "1.234,56", "1234,56" ou "1234.56". */
function creditoLerValor(string $texto): ?float
{
    $t = str_replace(['R$', ' '], '', trim($texto));
    if (str_contains($t, ',')) {
        $t = str_replace(['.', ','], ['', '.'], $t);
    } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $t)) {
        $t = str_replace('.', '', $t);
    }
    if (!preg_match('/^\d+(\.\d{1,2})?$/', $t)) return null;
    return (float) $t;
}

function creditoListaClubes(): array
{
    return db()->query('SELECT ID, nome FROM cad_clube ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC);
}

function creditoListaUsuarios(): array
{
    $stmt = db()->prepare('SELECT ID, nome FROM cad_usuario WHERE ID >= :min ORDER BY nome');
    $stmt->execute([':min' => CREDITO_USUARIO_MIN]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @param  string $alvo  'clube' | 'usuario'
 * @return array{0: string[], 1: array}  [erros, dados prontos para gravar]
 */
function creditoValidar(string $tipo, string $alvo, array $post): array
{
    $erros = [];
    if (!in_array($tipo, CREDITO_TIPOS, true)) $erros[] = 'Tipo inválido.';

    $idAlvo = (int) ($post['idAlvo'] ?? 0);
    if ($alvo === 'clube') {
        $stmt = db()->prepare('SELECT ID FROM cad_clube WHERE ID = :id');
    } else {
        $stmt = db()->prepare('SELECT ID FROM cad_usuario WHERE ID = :id AND ID >= ' . CREDITO_USUARIO_MIN);
    }
    $stmt->execute([':id' => $idAlvo]);
    if (!in_array($alvo, ['clube', 'usuario'], true) || $stmt->fetchColumn() === false) {
        $erros[] = $alvo === 'clube' ? 'Escolha o clube.' : 'Escolha o usuário.';
    }

    $venc = trim((string) ($post['dtVencimento'] ?? ''));
    $d    = DateTime::createFromFormat('Y-m-d', $venc);
    if ($d === false || $d->format('Y-m-d') !== $venc) $erros[] = 'Informe a data de vencimento.';

    $valor = creditoLerValor((string) ($post['valor'] ?? ''));
    if ($valor === null || $valor <= 0 || $valor > CREDITO_VALOR_MAX) $erros[] = 'Informe um valor válido.';

    $descricao = trim((string) ($post['descricao'] ?? ''));
    if ($descricao === '' || mb_strlen($descricao) > CREDITO_DESCRICAO_MAX) {
        $erros[] = 'Escreva o resumo (até ' . CREDITO_DESCRICAO_MAX . ' caracteres).';
    }

    return [$erros, [
        'idUsuario'    => $alvo === 'usuario' ? $idAlvo : null,
        'idClube'      => $alvo === 'clube' ? $idAlvo : null,
        'tipo'         => $tipo,
        'dtVencimento' => $venc,
        'valor'        => $valor,
        'descricao'    => $descricao,
    ]];
}

/** Grava o crédito e a cobrança juntos (ou nenhum dos dois). */
function creditoGravar(array $dados): ?int
{
    $pdo = db();
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'INSERT INTO fin_creditos (idUsuario, idClube, tipo, dtVencimento, valor, descricao)
             VALUES (:idUsuario, :idClube, :tipo, :dtVencimento, :valor, :descricao)'
        );
        $stmt->execute([
            ':idUsuario'    => $dados['idUsuario'],
            ':idClube'      => $dados['idClube'],
            ':tipo'         => $dados['tipo'],
            ':dtVencimento' => $dados['dtVencimento'],
            ':valor'        => $dados['valor'],
            ':descricao'    => $dados['descricao'],
        ]);
        $idCredito = (int) $pdo->lastInsertId();

        $idPagamento = gravaPagamento([
            'idUsuario'         => $dados['idUsuario'],
            'idClube'           => $dados['idClube'],
            'externalReference' => 'credito:' . $idCredito,
            'tipo'              => $dados['tipo'],
            'status'            => 'PENDING',
            'evento'            => 'PAYMENT_CREATED',
            'valor'             => $dados['valor'],
            'dtAberto'          => date('Y-m-d H:i:s'),
            'dtVencimento'      => $dados['dtVencimento'],
            'msg'               => $dados['descricao'],
        ]);
        if ($idPagamento === false) {
            $pdo->rollBack();
            return null;
        }

        $stmt = $pdo->prepare('UPDATE fin_creditos SET idPagamento = :p WHERE ID = :id');
        $stmt->execute([':p' => $idPagamento, ':id' => $idCredito]);

        $pdo->commit();
        return $idCredito;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        app_log('[fn_credito::creditoGravar] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

/** Registros de um tipo, vencimento mais recente primeiro. */
function creditoListar(string $tipo): array
{
    $stmt = db()->prepare(
        'SELECT f.ID, f.idUsuario, f.idClube, f.dtVencimento, f.valor, f.descricao,
                p.status, u.nome AS nomeUsuario, c.nome AS nomeClube
           FROM fin_creditos f
           LEFT JOIN sys_pagamento p ON p.ID = f.idPagamento
           LEFT JOIN cad_usuario u   ON u.ID = f.idUsuario
           LEFT JOIN cad_clube c     ON c.ID = f.idClube
          WHERE f.tipo = :t
          ORDER BY f.dtVencimento DESC, f.ID DESC'
    );
    $stmt->execute([':t' => $tipo]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Apaga o crédito e sua cobrança. Registros pagos não podem ser apagados.
 *
 * @return array{0: bool, 1: string}
 */
function creditoApagar(int $id, string $tipo): array
{
    $pdo = db();
    try {
        $stmt = $pdo->prepare('SELECT idPagamento FROM fin_creditos WHERE ID = :id AND tipo = :t');
        $stmt->execute([':id' => $id, ':t' => $tipo]);
        $credito = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($credito === false) return [false, 'Registro não encontrado.'];

        $idPagamento = (int) ($credito['idPagamento'] ?? 0);
        $pag = $idPagamento > 0 ? getPagamento($idPagamento) : false;

        if ($pag !== false) {
            $status = strtoupper((string) $pag['status']);
            if (in_array($status, CREDITO_STATUS_TRAVADOS, true)) {
                return [false, 'Este registro já teve pagamento e não pode ser apagado.'];
            }
            // se já existir cobrança no ASAAS, cancela lá antes
            if (!empty($pag['idCobrancaAsaas']) && !in_array($status, ['DELETED', 'DECLINED'], true)) {
                $r = cancelarCobrancaAsaas((string) $pag['idCobrancaAsaas']);
                if (!$r['ok']) return [false, 'Não foi possível cancelar a cobrança no ASAAS: ' . $r['erro']];
            }
        }

        $pdo->beginTransaction();
        if ($idPagamento > 0) {
            $pdo->prepare('DELETE FROM sys_pagamento WHERE ID = :id')->execute([':id' => $idPagamento]);
        }
        $pdo->prepare('DELETE FROM fin_creditos WHERE ID = :id')->execute([':id' => $id]);
        $pdo->commit();
        return [true, 'Registro apagado.'];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        app_log('[fn_credito::creditoApagar] ' . $e->getMessage(), 'ERRO');
        return [false, 'Não foi possível apagar.'];
    }
}
