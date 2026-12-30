<?php
// =========================================================================
// /fin/webhook_asaas.php — Endpoint do webhook ASAAS
//
// Configure no painel do ASAAS:
//   URL:     https://seudominio/fin/webhook_asaas.php
//   Token:   valor de ASAAS_WEBHOOK_TOKEN (em /sys/config.php)
//   Eventos: PAYMENT_CREATED, PAYMENT_CONFIRMED, PAYMENT_RECEIVED,
//            PAYMENT_OVERDUE, PAYMENT_DELETED, PAYMENT_REFUNDED
//
// O ASAAS envia o header "asaas-access-token" com o token configurado.
// Validamos esse header para garantir autenticidade.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_pagamento.php';

// 1) Verifica token
$tokenRecebido = $_SERVER['HTTP_ASAAS_ACCESS_TOKEN'] ?? '';
if (!defined('ASAAS_WEBHOOK_TOKEN') || $tokenRecebido === '' || !hash_equals(ASAAS_WEBHOOK_TOKEN, $tokenRecebido)) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'erro' => 'token invalido']);
    exit;
}

// 2) Lê o corpo
$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'erro' => 'json invalido']);
    exit;
}

$idEvento = (string) ($data['id'] ?? '');
$evento   = (string) ($data['event'] ?? '');
$payment  = $data['payment'] ?? null;

if ($evento === '' || !is_array($payment) || empty($payment['id'])) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'erro' => 'payload inesperado']);
    exit;
}

$idCobranca = (string) $payment['id'];
$novoStatus = strtoupper((string) ($payment['status'] ?? ''));

// 3) Idempotência: se o idEvento já foi processado, ignora
if ($idEvento !== '') {
    try {
        $stmt = db()->prepare('SELECT ID FROM sys_pagamento WHERE idEventoAsaas = :e LIMIT 1');
        $stmt->execute([':e' => $idEvento]);
        if ($stmt->fetch() !== false) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'ignorado' => true]);
            exit;
        }
    } catch (PDOException $e) {
        app_log('[webhook_asaas] ' . $e->getMessage(), 'ERRO');
    }
}

// 4) Localiza pagamento pelo idCobrancaAsaas
$pag = getPagamentoPorCobranca($idCobranca);
if ($pag === false) {
    // Evento de uma cobrança que não temos — pode ser de outra app/ambiente.
    // Registra no log e retorna 200 (para o ASAAS não ficar reenviando).
    app_log("[webhook_asaas] Cobrança $idCobranca não encontrada localmente (evento $evento)", 'AVISO');
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'ignorado' => true]);
    exit;
}

// 5) Atualiza o pagamento
$upd = [
    'status'        => $novoStatus,
    'evento'        => $evento,
    'idEventoAsaas' => $idEvento !== '' ? $idEvento : null,
    'payload'       => $raw,
];

if (isset($payment['netValue'])) {
    $upd['valorLiquido'] = (float) $payment['netValue'];
}
if (!empty($payment['paymentDate']) && in_array($novoStatus, ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH'], true)) {
    $upd['dtFechado'] = date('Y-m-d H:i:s', strtotime((string) $payment['paymentDate']));
} elseif (in_array($novoStatus, ['REFUNDED', 'DELETED'], true)) {
    $upd['dtFechado'] = date('Y-m-d H:i:s');
}

atualizaPagamento((int) $pag['ID'], $upd);
app_log("[webhook_asaas] $evento → pagamento #{$pag['ID']} status=$novoStatus", 'INFO');

header('Content-Type: application/json');
echo json_encode(['ok' => true]);