<?php
// =========================================================================
// /sys/fn_pagamento.php — Pagamentos via ASAAS
//
// Este arquivo fica em /sys (bloqueado via .htaccess) e só deve ser
// incluído por outros scripts PHP via require_once.
//
// IMPORTANTE — dados de cartão de crédito:
//   - São recebidos em memória (array $cardData) e enviados imediatamente
//     ao ASAAS via HTTPS. NÃO são gravados em disco, log ou banco.
//   - Se o ASAAS recusar/rejeitar, a mensagem de erro é logada sem o
//     payload. Nenhum dado sensível do cartão entra no app.log.
//   - Para produção, considere futuramente tokenização (o ASAAS suporta
//     armazenar apenas o token do cartão, não o PAN).
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/fn_anuidade.php';

// =========================================================================
// CRUD básico (sys_pagamento)
// =========================================================================

function getPagamento(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT idUsuario, idClube, idCobrancaAsaas, idEventoAsaas, externalReference,
                    tipo, status, invoiceUrl, evento, billingType, valor, valorLiquido,
                    dtAberto, dtVencimento, dtFechado, msg
               FROM sys_pagamento
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_pagamento::getPagamento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function listaPagamento(?int $idUsuario = null, ?int $idClube = null, ?string $status = null, ?string $tipo = null)
{
    try {
        $sql = 'SELECT ID, idUsuario, idClube, idCobrancaAsaas, idEventoAsaas, externalReference,
                       tipo, status, invoiceUrl, evento, billingType, valor, valorLiquido,
                       dtAberto, dtVencimento, dtFechado, msg
                  FROM sys_pagamento
                 WHERE 1=1';
        $params = [];

        if ($idUsuario !== null) {
            $sql .= ' AND idUsuario = :u';
            $params[':u'] = $idUsuario;
        }
        if ($idClube !== null) {
            $sql .= ' AND idClube = :c';
            $params[':c'] = $idClube;
        }
        if ($status !== null && $status !== '') {
            $sql .= ' AND status = :s';
            $params[':s'] = $status;
        }
        if ($tipo !== null && $tipo !== '') {
            $sql .= ' AND tipo = :t';
            $params[':t'] = $tipo;
        }

        $sql .= ' ORDER BY dtAberto DESC, ID DESC';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_pagamento::listaPagamento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Insere uma cobrança nova em sys_pagamento.
 * Retorna o ID local (int) ou false. Em caso de erro, registra o motivo
 * no /log/app.log e devolve uma mensagem amigável em $erroSaida.
 *
 * @param  array<string,mixed> $dados
 * @param  string|null         $erroSaida  (por referência) recebe a mensagem do erro
 * @return int|false
 */
function gravaPagamento(array $dados, ?string &$erroSaida = null)
{
    try {
        $cols = array_keys($dados);
        $ph   = array_map(static fn($c) => ':' . $c, $cols);
        $sql  = 'INSERT INTO sys_pagamento (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

        $pdo  = db();
        $stmt = $pdo->prepare($sql);

        $params = [];
        foreach ($dados as $c => $v) {
            $params[':' . $c] = $v;
        }
        $stmt->execute($params);

        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        app_log(
            '[fn_pagamento::gravaPagamento] ' . $msg
            . ' | SQLSTATE=' . $e->getCode()
            . ' | campos=' . json_encode(array_keys($dados), JSON_UNESCAPED_UNICODE)
            . ' | valores=' . json_encode($dados, JSON_UNESCAPED_UNICODE),
            'ERRO'
        );
        if ($erroSaida !== null) {
            if (strpos($msg, 'Data too long') !== false) {
                $erroSaida = 'Algum campo excedeu o tamanho máximo da coluna.';
            } elseif (strpos($msg, 'Duplicate entry') !== false) {
                $erroSaida = 'Já existe um pagamento com esse identificador.';
            } else {
                $erroSaida = 'Erro ao gravar o pagamento localmente.';
            }
        }
        return false;
    }
}

function atualizaPagamento(int $id, array $dados): bool
{
    try {
        if (empty($dados)) return true;
        $sets   = [];
        $params = [':ID' => $id];
        foreach ($dados as $c => $v) {
            $sets[] = "$c = :$c";
            $params[":$c"] = $v;
        }
        $sql  = 'UPDATE sys_pagamento SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_pagamento::atualizaPagamento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function apagaPagamento(int $id): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM sys_pagamento WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_pagamento::apagaPagamento] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function getPagamentoPorCobranca(string $idCobranca)
{
    try {
        $stmt = db()->prepare('SELECT * FROM sys_pagamento WHERE idCobrancaAsaas = :c LIMIT 1');
        $stmt->execute([':c' => $idCobranca]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_pagamento::getPagamentoPorCobranca] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// Validação de CPF
// =========================================================================

function _cpf_so_digitos(string $cpf): string
{
    return preg_replace('/\D+/', '', $cpf);
}

/**
 * Valida um CPF brasileiro (formato + dígitos verificadores).
 *
 * @return array{ok:bool,cpf:?string,erro:?string}
 */
function validarCpf(?string $cpf): array
{
    $raw = trim((string) ($cpf ?? ''));

    if ($raw === '') {
        return ['ok' => false, 'cpf' => null, 'erro' => 'CPF não informado.'];
    }

    $num = _cpf_so_digitos($raw);
    if (strlen($num) !== 11) {
        return ['ok' => false, 'cpf' => null, 'erro' => 'CPF deve ter 11 dígitos.'];
    }

    if (preg_match('/^(\d)\1{10}$/', $num)) {
        return ['ok' => false, 'cpf' => null, 'erro' => 'CPF inválido.'];
    }

    $soma = 0;
    for ($i = 0; $i < 9; $i++) {
        $soma += (int) $num[$i] * (10 - $i);
    }
    $dv1 = 11 - ($soma % 11);
    if ($dv1 >= 10) $dv1 = 0;

    if ($dv1 !== (int) $num[9]) {
        return ['ok' => false, 'cpf' => null, 'erro' => 'CPF inválido (dígitos verificadores incorretos).'];
    }

    $soma = 0;
    for ($i = 0; $i < 10; $i++) {
        $soma += (int) $num[$i] * (11 - $i);
    }
    $dv2 = 11 - ($soma % 11);
    if ($dv2 >= 10) $dv2 = 0;

    if ($dv2 !== (int) $num[10]) {
        return ['ok' => false, 'cpf' => null, 'erro' => 'CPF inválido (dígitos verificadores incorretos).'];
    }

    return ['ok' => true, 'cpf' => $num, 'erro' => null];
}

/**
 * Valida o CPF do usuário antes de gerar cobrança.
 *
 * @return array{ok:bool,cpf:?string,erro:?string}
 */
function validarCpfUsuario(int $idUsuario): array
{
    try {
        $stmt = db()->prepare('SELECT cpf FROM cad_usuario WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $idUsuario]);
        $row = $stmt->fetch();
        if ($row === false) {
            return ['ok' => false, 'cpf' => null, 'erro' => 'Usuário não encontrado.'];
        }
        return validarCpf($row['cpf'] ?? '');
    } catch (PDOException $e) {
        app_log('[fn_pagamento::validarCpfUsuario] ' . $e->getMessage(), 'ERRO');
        return ['ok' => false, 'cpf' => null, 'erro' => 'Erro ao consultar o CPF.'];
    }
}

// =========================================================================
// HTTP — comunicação com a API do ASAAS
// =========================================================================

function asaas_request(string $method, string $path, ?array $body = null): array
{
    $url = rtrim(ASAAS_API_URL, '/') . $path;

    $headers = [
        'access_token: ' . ASAAS_API_KEY,
        'Content-Type: application/json',
        'User-Agent: FBAF-MIRA/1.0',
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    if ($body !== null && in_array(strtoupper($method), ['POST','PUT'], true)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    $raw  = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        app_log('[fn_pagamento::asaas_request] cURL erro: ' . $err, 'ERRO');
        return ['ok' => false, 'http' => 0, 'body' => null, 'raw' => '', 'erro' => $err ?: 'cURL error'];
    }

    $decoded = json_decode($raw, true);
    $ok = ($http >= 200 && $http < 300);

    if (!$ok) {
        $msgErr = is_array($decoded) && !empty($decoded['errors'][0]['description'])
            ? $decoded['errors'][0]['description']
            : ('HTTP ' . $http);
        app_log("[fn_pagamento::asaas_request] $method $path → HTTP $http: $msgErr", 'ERRO');
        return ['ok' => false, 'http' => $http, 'body' => is_array($decoded) ? $decoded : null, 'raw' => $raw, 'erro' => $msgErr];
    }

    return ['ok' => true, 'http' => $http, 'body' => is_array($decoded) ? $decoded : null, 'raw' => $raw, 'erro' => null];
}

// =========================================================================
// Operações de alto nível
// =========================================================================

/**
 * Cria uma cobrança no ASAAS e grava em sys_pagamento.
 *
 * Parâmetros:
 *   - $billingType: 'PIX' | 'BOLETO' | 'CREDIT_CARD'
 *   - $cardData (obrigatório só para CREDIT_CARD):
 *       [
 *         'creditCard'           => ['holderName','number','expiryMonth','expiryYear','ccv'],
 *         'creditCardHolderInfo' => ['name','email','cpfCnpj','postalCode','addressNumber','phone'],
 *         'installmentCount'     => int (>1 para parcelar; opcional)
 *       ]
 *
 * ATENÇÃO — dados do cartão ($cardData):
 *   - Não são gravados em sys_pagamento.
 *   - Não são gravados em app.log.
 *   - São usados APENAS para o POST ao ASAAS e descartados.
 *
 * Retorno:
 *   sucesso: ['ok'=>true, 'id'=>int, 'pagamento'=>array, 'invoiceUrl'=>?string]
 *     - PIX/BOLETO: invoiceUrl preenchido (link onde cliente paga)
 *     - CREDIT_CARD: invoiceUrl normalmente null (processado na hora);
 *       cheque 'pagamento'['status'] para saber se foi CONFIRMED ou DECLINED
 *   erro: ['ok'=>false, 'erro'=>'...']
 */
function criarCobrancaAsaas(
    int $idUsuario,
    float $valor,
    string $tipo,
    string $descricao,
    string $billingType = 'PIX',
    ?array $cardData = null
): array {
    $stmt = db()->prepare('SELECT ID, nome, email, cpf FROM cad_usuario WHERE ID = :id LIMIT 1');
    $stmt->execute([':id' => $idUsuario]);
    $u = $stmt->fetch();
    if ($u === false) {
        return ['ok' => false, 'erro' => 'Usuário não encontrado.'];
    }
    if (empty($u['email'])) {
        return ['ok' => false, 'erro' => 'Usuário sem email cadastrado.'];
    }

    // Valida CPF antes de chamar o ASAAS
    $cpfCheck = validarCpf($u['cpf'] ?? '');
    if (!$cpfCheck['ok']) {
        return [
            'ok'   => false,
            'erro' => 'CPF inválido: ' . $cpfCheck['erro']
                    . ' Atualize seu CPF no perfil antes de gerar cobranças.',
        ];
    }

    // 1) Cria/reutiliza customer no ASAAS
    $customerId = _asaas_find_or_create_customer($u, $cpfCheck['cpf']);
    if ($customerId === null) {
        return ['ok' => false, 'erro' => 'Não foi possível criar/obter cliente no ASAAS.'];
    }

    // 2) Monta o payload conforme o billingType
    $billingType = strtoupper($billingType);
    $vencimento  = date('Y-m-d', strtotime('+3 days'));

    if ($billingType === 'CREDIT_CARD') {
        if (empty($cardData) || empty($cardData['creditCard']) || empty($cardData['creditCardHolderInfo'])) {
            return ['ok' => false, 'erro' => 'Pagamento com cartão requer dados do cartão e do titular.'];
        }
        $payload = [
            'customer'             => $customerId,
            'billingType'          => 'CREDIT_CARD',
            'dueDate'              => $vencimento,
            'description'          => mb_substr($descricao, 0, 100),
            'externalReference'    => 'usuario:' . $idUsuario,
            'creditCard'           => $cardData['creditCard'],
            'creditCardHolderInfo' => $cardData['creditCardHolderInfo'],
        ];
        if (!empty($cardData['installmentCount']) && (int) $cardData['installmentCount'] > 1) {
            $payload['installmentCount'] = (int) $cardData['installmentCount'];
            $payload['totalValue']       = round($valor, 2);
        } else {
            $payload['value'] = round($valor, 2);
        }
    } else {
        // PIX ou BOLETO
        $payload = [
            'customer'          => $customerId,
            'billingType'       => $billingType,
            'value'             => round($valor, 2),
            'dueDate'           => $vencimento,
            'description'       => mb_substr($descricao, 0, 100),
            'externalReference' => 'usuario:' . $idUsuario,
        ];
    }

    $r = asaas_request('POST', '/payments', $payload);
    if (!$r['ok'] || !is_array($r['body']) || empty($r['body']['id'])) {
        return ['ok' => false, 'erro' => $r['erro'] ?? 'Falha ao criar cobrança.'];
    }

    $p = $r['body'];
    $invoiceUrl = !empty($p['invoiceUrl']) ? (string) $p['invoiceUrl'] : null;

    // 3) Grava em sys_pagamento — sem dados do cartão
    $status    = strtoupper((string) ($p['status'] ?? 'PENDING'));
    $dtFechado = null;
    if (!empty($p['paymentDate']) && in_array($status, ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH'], true)) {
        $dtFechado = date('Y-m-d H:i:s', strtotime((string) $p['paymentDate']));
    }
    $valorLiquido = isset($p['netValue']) ? (float) $p['netValue'] : null;

    $erroLocal = null;
    $idLocal = gravaPagamento([
        'idUsuario'        => $idUsuario,
        'idClube'          => null,
        'idCobrancaAsaas'  => (string) $p['id'],
        'idParcelamentoAsaas' => !empty($p['installment']) ? (string) $p['installment'] : null,
        'idEventoAsaas'    => null,
        'externalReference'=> 'usuario:' . $idUsuario,
        'tipo'             => $tipo,
        'status'           => $status,
        'invoiceUrl'       => $invoiceUrl,
        'evento'           => 'PAYMENT_CREATED',
        'billingType'      => strtoupper((string) ($p['billingType'] ?? $billingType)),
        'valor'            => $valor,
        'valorLiquido'     => $valorLiquido,
        'dtAberto'         => date('Y-m-d H:i:s'),
        'dtVencimento'     => $vencimento,
        'dtFechado'        => $dtFechado,
        'msg'              => mb_substr($descricao, 0, 255),
    ], $erroLocal);

    if ($idLocal === false) {
        return [
            'ok'   => false,
            'erro' => 'Cobrança criada no ASAAS (id ' . $p['id'] . '), mas falhou gravar localmente: '
                    . ($erroLocal ?: 'erro desconhecido') . ' — verifique /log/app.log.',
        ];
    }

    // Cartão pode ser aprovado na hora: já libera a anuidade
    if (in_array($status, ANU_STATUS_PAGOS, true)) {
        try {
            anuidade_aplicar(['idUsuario' => $idUsuario, 'tipo' => $tipo, 'dtFechado' => $dtFechado]);
        } catch (PDOException $e) {
            app_log('[fn_pagamento::anuidade] ' . $e->getMessage(), 'ERRO');
        }
    }

    return ['ok' => true, 'id' => $idLocal, 'pagamento' => $p, 'invoiceUrl' => $invoiceUrl];
}

/**
 * Busca um customer ASAAS pelo email; se não existir, cria.
 * O CPF recebido já vem validado (só dígitos) de criarCobrancaAsaas().
 *
 * @return string|null  ID do customer no ASAAS
 */
function _asaas_find_or_create_customer(array $u, string $cpfDigitos): ?string
{
    $email = trim((string) $u['email']);

    $r = asaas_request('GET', '/customers?email=' . urlencode($email));
    if ($r['ok'] && is_array($r['body']) && !empty($r['body']['data'][0]['id'])) {
        return (string) $r['body']['data'][0]['id'];
    }

    $payload = [
        'name'    => mb_substr((string) $u['nome'], 0, 100),
        'email'   => $email,
        'cpfCnpj' => $cpfDigitos,
    ];
    $r2 = asaas_request('POST', '/customers', $payload);
    if ($r2['ok'] && is_array($r2['body']) && !empty($r2['body']['id'])) {
        return (string) $r2['body']['id'];
    }
    return null;
}

function cancelarCobrancaAsaas(string $idCobranca): array
{
    $r = asaas_request('DELETE', '/payments/' . urlencode($idCobranca));
    if (!$r['ok']) {
        return ['ok' => false, 'erro' => $r['erro'] ?? 'Falha ao cancelar.'];
    }
    return ['ok' => true];
}

function consultaStatusCobranca(string $idCobranca): array
{
    $r = asaas_request('GET', '/payments/' . urlencode($idCobranca));
    if (!$r['ok'] || !is_array($r['body'])) {
        return ['ok' => false, 'erro' => $r['erro'] ?? 'Falha ao consultar.'];
    }
    return ['ok' => true, 'body' => $r['body']];
}

function getPixQrCode(string $idCobranca): array
{
    $r = asaas_request('GET', '/payments/' . urlencode($idCobranca) . '/pixQrCode');
    if (!$r['ok'] || !is_array($r['body'])) {
        return ['ok' => false, 'erro' => $r['erro'] ?? 'Falha ao obter QR Code.'];
    }
    return ['ok' => true, 'body' => $r['body']];
}