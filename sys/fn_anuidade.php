<?php
// =========================================================================
// /sys/fn_anuidade.php — Regras da anuidade e sincronização de pagamentos
//
// REGRAS
//   - A anuidade do ano N vale até 31/01 do ano N+1.
//   - Pagamento feito em qualquer mês do ano N (inclusive janeiro) = anuidade N.
//   - "Anuidade Filiado"    → acessFiliado = 'Filiado'
//   - "Anuidade Competidor" → acessFiliado = 'Competidor'
//   - cad_usuario.anuidadeAno guarda o ano da última anuidade paga.
//     Vazio (NULL) = sem controle de vencimento (não é inativado sozinho).
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/config.php';

const ANU_STATUS_PAGOS = ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH'];

/** Menor ano de anuidade ainda válido hoje (em janeiro vale o ano anterior). */
function anuidade_ano_minimo(): int
{
    return (int) date('n') === 1 ? (int) date('Y') - 1 : (int) date('Y');
}

/** Inativa quem está com a anuidade vencida. Roda uma vez por requisição. */
function anuidade_expirar(): void
{
    static $feito = false;
    if ($feito) return;
    $feito = true;

    try {
        db()->prepare(
            "UPDATE cad_usuario SET regularidade = 'Inativo'
              WHERE regularidade = 'Ativo'
                AND anuidadeAno IS NOT NULL
                AND anuidadeAno < :min"
        )->execute([':min' => anuidade_ano_minimo()]);
    } catch (PDOException $e) {
        app_log('[fn_anuidade::expirar] ' . $e->getMessage(), 'ERRO');
    }
}

/** O usuário já pagou a anuidade do ano informado? */
function anuidade_paga_no_ano(int $idUsuario, int $ano): bool
{
    try {
        $stmt = db()->prepare('SELECT anuidadeAno FROM cad_usuario WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $idUsuario]);
        return (int) $stmt->fetchColumn() >= $ano;
    } catch (PDOException $e) {
        app_log('[fn_anuidade::paga_no_ano] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/** Ativação manual (administração): garante um ano de anuidade válido. */
function anuidade_marcar_manual(int $idUsuario): void
{
    try {
        db()->prepare(
            'UPDATE cad_usuario SET anuidadeAno = :ano
              WHERE ID = :id AND (anuidadeAno IS NULL OR anuidadeAno < :min)'
        )->execute([':ano' => (int) date('Y'), ':id' => $idUsuario, ':min' => anuidade_ano_minimo()]);
    } catch (PDOException $e) {
        app_log('[fn_anuidade::marcar_manual] ' . $e->getMessage(), 'ERRO');
    }
}

/**
 * Aplica uma anuidade PAGA ao cadastro do filiado.
 * Erros de banco sobem como exceção (o webhook precisa saber).
 *
 * @param array $pag linha de sys_pagamento (idUsuario, tipo, dtFechado)
 */
function anuidade_aplicar(array $pag): void
{
    $tipo = strtolower((string) ($pag['tipo'] ?? ''));
    $id   = (int) ($pag['idUsuario'] ?? 0);
    if ($id <= 0 || !in_array($tipo, ['anuidade', 'anuidade_filiado', 'anuidade_competidor'], true)) return;

    $ano = !empty($pag['dtFechado']) ? (int) date('Y', strtotime((string) $pag['dtFechado'])) : (int) date('Y');
    if ($ano < anuidade_ano_minimo()) return; // aviso atrasado de anuidade já vencida

    $acesso = ['anuidade_filiado' => 'Filiado', 'anuidade_competidor' => 'Competidor'][$tipo] ?? null;

    // um aviso atrasado de ano anterior não sobrescreve um ano mais novo
    $sql = "UPDATE cad_usuario SET regularidade = 'Ativo', anuidadeAno = :ano"
         . ($acesso !== null ? ', acessFiliado = :acesso' : '')
         . ' WHERE ID = :id AND (anuidadeAno IS NULL OR anuidadeAno <= :ano2)';
    $params = [':ano' => $ano, ':ano2' => $ano, ':id' => $id];
    if ($acesso !== null) $params[':acesso'] = $acesso;

    db()->prepare($sql)->execute($params);
}

/** Estorno/cancelamento de anuidade que estava paga. */
function anuidade_reverter(array $pag): void
{
    $tipo = strtolower((string) ($pag['tipo'] ?? ''));
    if (strpos($tipo, 'anuidade') !== 0 || empty($pag['dtFechado'])) return;

    $id  = (int) $pag['idUsuario'];
    $ano = (int) date('Y', strtotime((string) $pag['dtFechado']));

    // Se houver outra anuidade paga no mesmo ano, nada muda
    $stmt = db()->prepare(
        "SELECT dtFechado FROM sys_pagamento
          WHERE idUsuario = :u AND ID <> :p
            AND tipo IN ('anuidade', 'anuidade_filiado', 'anuidade_competidor')
            AND status IN ('RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH')"
    );
    $stmt->execute([':u' => $id, ':p' => (int) $pag['ID']]);
    foreach ($stmt->fetchAll() as $outra) {
        if (!empty($outra['dtFechado']) && (int) date('Y', strtotime((string) $outra['dtFechado'])) === $ano) return;
    }

    db()->prepare(
        "UPDATE cad_usuario SET regularidade = 'Inativo', anuidadeAno = NULL
          WHERE ID = :id AND anuidadeAno = :ano"
    )->execute([':id' => $id, ':ano' => $ano]);
}

/** Atualiza inscrições ligadas ao pagamento e as vagas das competições. */
function inscricoes_sincronizar(int $idPagamento, string $status): void
{
    if (in_array($status, ANU_STATUS_PAGOS, true))              $novo = 'Pago';
    elseif ($status === 'OVERDUE')                              $novo = 'Vencido';
    elseif (in_array($status, ['DELETED', 'REFUNDED'], true))   $novo = 'Cancelado';
    elseif ($status === 'PENDING')                              $novo = 'Pendente';
    else return;

    foreach (['evt_compet_inscricoes', 'evt_curso_inscricoes'] as $tabela) {
        db()->prepare("UPDATE $tabela SET status = :s WHERE idPagamento = :p")
            ->execute([':s' => $novo, ':p' => $idPagamento]);
    }

    $stmt = db()->prepare('SELECT DISTINCT idEvento FROM evt_compet_inscricoes WHERE idPagamento = :p');
    $stmt->execute([':p' => $idPagamento]);
    $eventos = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (empty($eventos)) return;

    require_once __DIR__ . '/../evt/fn_evento.php';
    require_once __DIR__ . '/../evt/fn_regras.php';

    foreach ($eventos as $idEvento) {
        $q = db()->prepare(
            "SELECT i.ID, i.divisao, i.classe, i.sexo, i.idPagamento, p.dtFechado
               FROM evt_compet_inscricoes i
               LEFT JOIN sys_pagamento p ON p.ID = i.idPagamento
              WHERE i.idEvento = :e AND UPPER(i.status) = 'PAGO'
              ORDER BY COALESCE(p.dtFechado, '9999-12-31 23:59:59') ASC, i.ID ASC"
        );
        $q->execute([':e' => $idEvento]);
        regras_atualizarQtdVagas((int) $idEvento, $q->fetchAll());
    }
}

/**
 * Ponto único para aplicar o que o ASAAS informou sobre uma cobrança.
 * Usado pelo webhook e pelo botão "Atualizar".
 *
 * @param array  $pag    linha atual de sys_pagamento
 * @param array  $asaas  objeto "payment" do ASAAS
 * @param string $evento nome do evento do webhook ('' quando é consulta)
 * @return string status que ficou gravado
 * @throws RuntimeException|PDOException quando não conseguir gravar
 */
function pagamento_sincronizar(array $pag, array $asaas, string $evento = ''): string
{
    $antigo = strtoupper((string) ($pag['status'] ?? 'PENDING'));
    $novo   = strtoupper((string) ($asaas['status'] ?? $antigo));

    if ($evento === 'PAYMENT_DELETED' || !empty($asaas['deleted']))  $novo = 'DELETED';
    if (in_array($evento, ['PAYMENT_CREDIT_CARD_CAPTURE_REFUSED', 'PAYMENT_REPROVED_BY_RISK_ANALYSIS'], true)) {
        $novo = 'DECLINED';
    }

    // Avisos atrasados não fazem o status "andar para trás"
    $pagoAntes = in_array($antigo, ANU_STATUS_PAGOS, true);
    $atrasado  = ($pagoAntes && in_array($novo, ['PENDING', 'OVERDUE', 'DECLINED'], true)
                    && $evento !== 'PAYMENT_RECEIVED_IN_CASH_UNDONE')
              || ($antigo === 'RECEIVED' && $novo === 'CONFIRMED')
              || ($antigo === 'REFUNDED' && $novo !== 'REFUNDED')
              || ($antigo === 'DELETED' && in_array($novo, ['PENDING', 'OVERDUE'], true)
                    && $evento !== 'PAYMENT_RESTORED');
    if ($atrasado) return $antigo;

    // Parcela 2 em diante: mesmo registro local, só acompanha o status
    $mesmaCobranca = empty($asaas['id']) || (string) $asaas['id'] === (string) ($pag['idCobrancaAsaas'] ?? $asaas['id']);
    $pagoAgora     = in_array($novo, ANU_STATUS_PAGOS, true);

    $upd = ['status' => $novo];
    if ($evento !== '') $upd['evento'] = $evento;
    if (!empty($asaas['invoiceUrl']) && $mesmaCobranca) $upd['invoiceUrl'] = (string) $asaas['invoiceUrl'];
    if (isset($asaas['netValue']) && $mesmaCobranca)    $upd['valorLiquido'] = (float) $asaas['netValue'];
    // dívidas e multas: a forma só é conhecida depois que o pagador escolhe
    if (($pag['billingType'] ?? '') === 'UNDEFINED' && !empty($asaas['billingType']) && $mesmaCobranca) {
        $upd['billingType'] = strtoupper((string) $asaas['billingType']);
    }

    if ($pagoAgora && !($pagoAntes && !empty($pag['dtFechado']))) {
        $data = $asaas['clientPaymentDate'] ?? $asaas['confirmedDate'] ?? $asaas['paymentDate'] ?? null;
        $upd['dtFechado'] = date('Y-m-d H:i:s', $data ? strtotime((string) $data) : time());
        $pag['dtFechado'] = $upd['dtFechado'];
    } elseif (in_array($novo, ['REFUNDED', 'DELETED'], true) && $novo !== $antigo) {
        $upd['dtFechado'] = date('Y-m-d H:i:s');
    }

    if (!atualizaPagamento((int) $pag['ID'], $upd)) {
        throw new RuntimeException('Falha ao gravar o pagamento #' . $pag['ID']);
    }

    if ($pagoAgora) {
        anuidade_aplicar($pag);
    } elseif ($pagoAntes && in_array($novo, ['REFUNDED', 'DELETED', 'PENDING'], true)) {
        anuidade_reverter($pag);
    }
    inscricoes_sincronizar((int) $pag['ID'], $novo);

    return $novo;
}

anuidade_expirar();
