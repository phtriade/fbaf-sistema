<?php
// =========================================================================
// /sys/fn_debito.php — Dívidas e multas do ponto de vista de quem paga
//
// A cobrança nasce local em sys_pagamento (ver /fin/fn_credito.php). Só no
// primeiro clique em "Pagar" ela é enviada ao ASAAS, no MESMO registro.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/fn_pagamento.php';

const DEBITO_TIPOS = ['divida', 'multa'];

/** Situações em que a dívida ou multa continua em aberto. */
const DEBITO_STATUS_ABERTOS = [
    'PENDING', 'OVERDUE', 'DECLINED', 'DECLINED_BY_ISSUER', 'AWAITING_RISK_ANALYSIS',
];

function debitoAberto(array $pag): bool
{
    return in_array(strtolower((string) ($pag['tipo'] ?? '')), DEBITO_TIPOS, true)
        && in_array(strtoupper((string) ($pag['status'] ?? '')), DEBITO_STATUS_ABERTOS, true);
}

/**
 * Dívidas e multas em aberto, vencimento mais antigo primeiro.
 *
 * @param  string $dono  'idUsuario' | 'idClube'
 */
function debitosAbertos(string $dono, int $id): array
{
    $coluna = $dono === 'idClube' ? 'idClube' : 'idUsuario';
    try {
        $stmt = db()->prepare(
            "SELECT ID, tipo, status, invoiceUrl, valor, dtVencimento, msg
               FROM sys_pagamento
              WHERE $coluna = :id AND tipo IN ('divida', 'multa')
              ORDER BY dtVencimento, ID"
        );
        $stmt->execute([':id' => $id]);
        return array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), 'debitoAberto'));
    } catch (PDOException $e) {
        app_log('[fn_debito::debitosAbertos] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}

/**
 * Devolve o link de pagamento, criando a cobrança no ASAAS se preciso.
 * A forma (PIX, boleto ou cartão) é escolhida na própria página do ASAAS.
 *
 * @return array{ok:bool,url:?string,erro:?string}
 */
function debitoLinkPagamento(int $idPagamento, string $dono, int $idDono): array
{
    $falha  = static fn(string $m) => ['ok' => false, 'url' => null, 'erro' => $m];
    $coluna = $dono === 'idClube' ? 'idClube' : 'idUsuario';

    try {
        // só cobranças do próprio usuário ou clube logado
        $stmt = db()->prepare("SELECT * FROM sys_pagamento WHERE ID = :id AND $coluna = :d");
        $stmt->execute([':id' => $idPagamento, ':d' => $idDono]);
        $pag = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($pag === false || !debitoAberto($pag)) return $falha('Cobrança não encontrada ou já quitada.');

        if (!empty($pag['invoiceUrl'])) {
            return ['ok' => true, 'url' => (string) $pag['invoiceUrl'], 'erro' => null];
        }

        if ($coluna === 'idUsuario') {
            $stmt = db()->prepare('SELECT nome, email, cpf FROM cad_usuario WHERE ID = :id');
            $stmt->execute([':id' => $idDono]);
            $quem = $stmt->fetch(PDO::FETCH_ASSOC);
            $cpf  = validarCpf($quem['cpf'] ?? '');
            if (!$cpf['ok']) return $falha('CPF inválido. Atualize seu perfil antes de pagar.');
            $documento  = (string) $cpf['cpf'];
            $referencia = 'usuario:' . $idDono;
        } else {
            $stmt = db()->prepare('SELECT nome, email, cnpj AS cpf FROM cad_clube WHERE ID = :id');
            $stmt->execute([':id' => $idDono]);
            $quem      = $stmt->fetch(PDO::FETCH_ASSOC);
            $documento = preg_replace('/\D+/', '', (string) ($quem['cpf'] ?? ''));
            if (strlen($documento) !== 14) return $falha('Preencha o CNPJ no perfil do clube antes de pagar.');
            $referencia = 'clube:' . $idDono;
        }
        if (empty($quem['email'])) return $falha('Preencha o e-mail no perfil antes de pagar.');

        $cliente = _asaas_find_or_create_customer($quem, $documento);
        if ($cliente === null) return $falha('Não foi possível criar o cliente no ASAAS.');

        // o ASAAS não aceita vencimento no passado
        $vencimento = (string) $pag['dtVencimento'];
        if ($vencimento < date('Y-m-d')) $vencimento = date('Y-m-d', strtotime('+3 days'));

        $rotulo = strtolower((string) $pag['tipo']) === 'multa' ? 'Multa' : 'Dívida';
        $r = asaas_request('POST', '/payments', [
            'customer'          => $cliente,
            'billingType'       => 'UNDEFINED',
            'value'             => round((float) $pag['valor'], 2),
            'dueDate'           => $vencimento,
            'description'       => mb_substr("$rotulo: " . (string) $pag['msg'], 0, 100),
            'externalReference' => $referencia,
        ]);
        if (!$r['ok'] || empty($r['body']['id']) || empty($r['body']['invoiceUrl'])) {
            return $falha('O ASAAS não gerou a cobrança: ' . ($r['erro'] ?? 'erro desconhecido'));
        }

        // grava só se ninguém gravou antes (dois cliques não geram duas cobranças)
        $stmt = db()->prepare(
            "UPDATE sys_pagamento
                SET idCobrancaAsaas = :c, invoiceUrl = :u, billingType = 'UNDEFINED',
                    externalReference = :r
              WHERE ID = :id AND idCobrancaAsaas IS NULL"
        );
        $stmt->execute([
            ':c' => (string) $r['body']['id'], ':u' => (string) $r['body']['invoiceUrl'],
            ':r' => $referencia, ':id' => $idPagamento,
        ]);
        if ($stmt->rowCount() === 0) {
            cancelarCobrancaAsaas((string) $r['body']['id']);
            return $falha('Esta cobrança acabou de ser gerada. Atualize a página.');
        }

        return ['ok' => true, 'url' => (string) $r['body']['invoiceUrl'], 'erro' => null];
    } catch (PDOException $e) {
        app_log('[fn_debito::debitoLinkPagamento] ' . $e->getMessage(), 'ERRO');
        return $falha('Não foi possível gerar o pagamento.');
    }
}
