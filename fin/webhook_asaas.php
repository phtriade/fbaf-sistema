<?php
// =========================================================================
// /fin/webhook_asaas.php — Endpoint do webhook ASAAS
//
// Configure no painel do ASAAS:
//   URL:     https://seudominio/fin/webhook_asaas.php
//   Token:   valor de ASAAS_WEBHOOK_TOKEN (em /sys/config.php)
//   Eventos: todos os de COBRANÇA (PAYMENT_*)
//
// Respostas:
//   200 = processado (ou não interessa) → o ASAAS não reenvia
//   500 = falhou ao gravar              → o ASAAS tenta de novo
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_pagamento.php';

function _wh_responder(int $codigo, array $corpo): void
{
    http_response_code($codigo);
    header('Content-Type: application/json');
    echo json_encode($corpo);
    exit;
}

// 1) Verifica token
$tokenRecebido = $_SERVER['HTTP_ASAAS_ACCESS_TOKEN'] ?? '';
if (!defined('ASAAS_WEBHOOK_TOKEN') || $tokenRecebido === '' || !hash_equals(ASAAS_WEBHOOK_TOKEN, $tokenRecebido)) {
    _wh_responder(401, ['ok' => false, 'erro' => 'token invalido']);
}

// 2) Lê o corpo
$raw  = (string) file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    _wh_responder(400, ['ok' => false, 'erro' => 'json invalido']);
}

$idEvento = (string) ($data['id'] ?? '');
$evento   = (string) ($data['event'] ?? '');
$payment  = $data['payment'] ?? null;

if ($evento === '' || !is_array($payment) || empty($payment['id'])) {
    // Evento que não é de cobrança: confirma para não travar a fila
    app_log("[webhook_asaas] Evento ignorado: " . ($evento !== '' ? $evento : '(sem nome)'), 'AVISO');
    _wh_responder(200, ['ok' => true, 'ignorado' => true]);
}

$idCobranca = (string) $payment['id'];

try {
    // 3) Idempotência: cada evento é processado uma única vez
    if ($idEvento !== '') {
        $stmt = db()->prepare('SELECT 1 FROM sys_webhook_evento WHERE idEventoAsaas = :e LIMIT 1');
        $stmt->execute([':e' => $idEvento]);
        if ($stmt->fetch() !== false) {
            _wh_responder(200, ['ok' => true, 'repetido' => true]);
        }
    }

    // 4) Localiza o pagamento (pela cobrança ou, no cartão, pelo parcelamento)
    $stmt = db()->prepare('SELECT * FROM sys_pagamento WHERE idCobrancaAsaas = :c LIMIT 1');
    $stmt->execute([':c' => $idCobranca]);
    $pag = $stmt->fetch();

    if ($pag === false && !empty($payment['installment'])) {
        $stmt = db()->prepare('SELECT * FROM sys_pagamento WHERE idParcelamentoAsaas = :i LIMIT 1');
        $stmt->execute([':i' => (string) $payment['installment']]);
        $pag = $stmt->fetch();
    }

    // 5) Aplica: pagamento, anuidade do filiado e inscrições
    $status = strtoupper((string) ($payment['status'] ?? ''));
    if ($pag !== false) {
        $status = pagamento_sincronizar($pag, $payment, $evento);
        if ($idEvento !== '') {
            atualizaPagamento((int) $pag['ID'], ['idEventoAsaas' => $idEvento, 'payload' => mb_strcut($raw, 0, 65000)]);
        }
        app_log("[webhook_asaas] $evento → pagamento #{$pag['ID']} status=$status", 'INFO');
    } else {
        app_log("[webhook_asaas] Cobrança $idCobranca não encontrada localmente (evento $evento)", 'AVISO');
    }

    // 6) Só registra o evento depois que tudo deu certo
    if ($idEvento !== '') {
        db()->prepare(
            'INSERT INTO sys_webhook_evento (idEventoAsaas, idCobrancaAsaas, evento, status, dtRecebido)
             VALUES (:e, :c, :ev, :s, :d)'
        )->execute([
            ':e' => $idEvento, ':c' => $idCobranca, ':ev' => $evento,
            ':s' => $status, ':d' => date('Y-m-d H:i:s'),
        ]);
    }

    _wh_responder(200, ['ok' => true, 'ignorado' => $pag === false]);
} catch (Throwable $e) {
    app_log("[webhook_asaas] ERRO em $evento ($idCobranca): " . $e->getMessage(), 'ERRO');
    _wh_responder(500, ['ok' => false, 'erro' => 'falha ao processar']);
}
