<?php
// =========================================================================
// /cad/usuario_pagamento.php — Pagamentos do filiado (via ASAAS)
//
// - Valida CPF do usuário antes de gerar cobrança
// - Botão "Atualizar" + botão "Pagar Anuidade"
//
// Descontos à vista (seVista) são aplicados em PIX E Boleto.
// Cartão não recebe esse desconto (parcelado).
//
// Fluxo "Pagar Anuidade":
//   1) Verifica anuidade existente (Filiado, Competidor ou legado)
//      - pago/confirmado  → flash "Anuidade já paga"
//      - pendente         → diálogo com status + link
//      - vencido/cancelado/recusado → diálogo para cancelar e gerar nova
//      - nenhum           → diálogo "Escolher Anuidade"
//   2) Diálogo "Escolher Anuidade":
//      - Rádio: Anuidade de Competidor¹ (default) / Anuidade de Filiado²
//      - Valores calculados dinamicamente (base / % desconto / final)
//      - Método: PIX / Boleto / Cartão
//      - Parcelas (só Cartão): max(1, min(6, floor(valor/10)))
//      - Rodapé com 2 notas explicativas
//   3) Prosseguir:
//      - PIX/Boleto → cria cobrança → volta
//      - Cartão     → abre diálogo com dados do cartão → cria cobrança
//
// CSS específico: /lay/layout_cad_pagamento.css (via $layCssExtra)
// JS específico:  /lay/layout_cad_pagamento.js  (via $layJsExtra)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../sys/fn_pagamento.php';
require_once __DIR__ . '/../sys/fn_debito.php';
require_once __DIR__ . '/../fin/fn_custa.php';

inicia_sessao();
exigir_usuario();

$idUsuario = usuario_id();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$isSandbox = (strpos(ASAAS_API_URL, 'sandbox') !== false);

const PAG_TIPOS_DISPLAY = [
    'anuidade'            => 'Anuidade',
    'anuidade_filiado'    => 'Anuidade Filiado',
    'anuidade_competidor' => 'Anuidade Competidor',
    'compra'              => 'Compras',
    'curso'               => 'Inscrição em Cursos',
    'divida'              => 'Dívidas',
    'doacao'              => 'Doações',
    'evento'              => 'Inscrições em Eventos',
    'multa'               => 'Multas',
    'operacao'            => 'Operações Bancárias',
    'outros'              => 'Outras Operações Financeiras',
    'teste'               => 'Teste',
    'torneio'             => 'Inscrições em Torneios',
];

const PAG_ITEM_ANUIDADE_FILIADO    = 'Anuidade Filiado';
const PAG_ITEM_ANUIDADE_COMPETIDOR = 'Anuidade Competidor';

// -------------------------------------------------------------------------
// Helpers de status
// -------------------------------------------------------------------------
function _pag_status_label(string $status): string
{
    $map = [
        'PENDING'                     => 'PENDENTE',
        'RECEIVED'                    => 'PAGO',
        'CONFIRMED'                   => 'CONFIRMADO',
        'OVERDUE'                     => 'VENCIDO',
        'REFUNDED'                    => 'ESTORNADO',
        'RECEIVED_IN_CASH'            => 'PAGO EM DINHEIRO',
        'CHARGEBACK_REQUESTED'        => 'CHARGEBACK SOLICITADO',
        'CHARGEBACK_DISPUTE'          => 'CHARGEBACK EM DISPUTA',
        'AWAITING_CHARGEBACK_REVERSAL'=> 'AGUARDANDO REVERSÃO',
        'DUNNING_REQUESTED'           => 'EM COBRANÇA',
        'DUNNING_RECEIVED'            => 'COBRANÇA RECEBIDA',
        'AWAITING_RISK_ANALYSIS'      => 'EM ANÁLISE',
        'DELETED'                     => 'CANCELADO',
        'DECLINED'                    => 'RECUSADO',
        'DECLINED_BY_ISSUER'          => 'RECUSADO PELO EMISSOR',
    ];
    $key = strtoupper($status);
    return $map[$key] ?? $key;
}

function _pag_status_class(string $status): string
{
    $st = strtoupper($status);
    if (in_array($st, ['RECEIVED', 'RECEIVED_IN_CASH'], true)) return 'pag-status-received';
    if ($st === 'CONFIRMED')                                 return 'pag-status-confirmed';
    if ($st === 'OVERDUE')                                   return 'pag-status-overdue';
    if ($st === 'DELETED')                                   return 'pag-status-deleted';
    if (in_array($st, ['DECLINED', 'DECLINED_BY_ISSUER'], true)) return 'pag-status-overdue';
    if (in_array($st, ['REFUNDED', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL'], true)) return 'pag-status-refunded';
    return 'pag-status-pending';
}

// -------------------------------------------------------------------------
// Helpers de anuidade
// -------------------------------------------------------------------------
function _pag_ehTipoAnuidade(string $tipo): bool
{
    $t = strtolower(trim($tipo));
    return in_array($t, ['anuidade', 'anuidade_filiado', 'anuidade_competidor'], true);
}

function _pag_buscarAnuidadeExistente(int $idUsuario): ?array
{
    $todos = listaPagamento($idUsuario, null, null, null);
    if ($todos === false || empty($todos)) return null;
    foreach ($todos as $p) {
        // só interessam as cobranças do ano corrente
        if (_pag_ehTipoAnuidade((string) ($p['tipo'] ?? ''))
            && substr((string) ($p['dtAberto'] ?? ''), 0, 4) === date('Y')) {
            return $p;
        }
    }
    return null;
}

function _pag_anuidadePaga(?array $pag): bool
{
    if ($pag === null) return false;
    $st = strtoupper((string) ($pag['status'] ?? ''));
    return in_array($st, ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH'], true);
}

function _pag_anuidadePendente(?array $pag): bool
{
    if ($pag === null) return false;
    return strtoupper((string) ($pag['status'] ?? '')) === 'PENDING';
}

function _pag_anuidadeCancelavel(?array $pag): bool
{
    if ($pag === null) return false;
    $st = strtoupper((string) ($pag['status'] ?? ''));
    return in_array($st, ['OVERDUE', 'DELETED', 'DECLINED', 'DECLINED_BY_ISSUER'], true);
}

function _pag_maxParcelas(float $valor): int
{
    if ($valor < 50.00) {
        return 1;
    }
    if ($valor < 90.00) {
        return 2;
    }
    return 6;
}

function _pag_valoresAnuidade(int $idUsuario): array
{
    $out = [];
    foreach (['Filiado', 'Competidor'] as $tipo) {
        $itemNome = 'Anuidade ' . $tipo;
        $custa = getCustaPorItem($itemNome);
        if ($custa === null) {
            $out[$tipo] = null;
            continue;
        }
        $sem = calcularTaxaParaUsuario((int) $custa['ID'], $idUsuario, false);
        $com = calcularTaxaParaUsuario((int) $custa['ID'], $idUsuario, true);
        if (!$sem['ok']) {
            $out[$tipo] = null;
            continue;
        }
        $out[$tipo] = [
            'base'            => $sem['base'],
            'pct_sem_vista'   => $sem['desconto_pct'],
            'pct_com_vista'   => $com['ok'] ? $com['desconto_pct'] : $sem['desconto_pct'],
            'valor_sem_vista' => $sem['valor_final'],
            'valor_com_vista' => $com['ok'] ? $com['valor_final'] : $sem['valor_final'],
        ];
    }
    return $out;
}

// -------------------------------------------------------------------------
// Helpers de cartão (não persiste nada)
// -------------------------------------------------------------------------
function _pag_montarCardData(array $post, string $emailTitular): array
{
    $erros = [];

    $number = preg_replace('/\D/', '', (string) ($post['cc_number'] ?? ''));
    if (strlen($number) < 13 || strlen($number) > 19) {
        $erros[] = 'Número do cartão inválido.';
    }

    $holder = trim((string) ($post['cc_holder'] ?? ''));
    if (mb_strlen($holder) < 3) {
        $erros[] = 'Nome do titular inválido.';
    }

    $month = (int) ($post['cc_expiry_month'] ?? 0);
    if ($month < 1 || $month > 12) {
        $erros[] = 'Mês de validade inválido.';
    }

    $year = (int) ($post['cc_expiry_year'] ?? 0);
    if ($year < (int) date('Y') || $year > 2099) {
        $erros[] = 'Ano de validade inválido.';
    }

    $cvv = preg_replace('/\D/', '', (string) ($post['cc_cvv'] ?? ''));
    if (strlen($cvv) < 3 || strlen($cvv) > 4) {
        $erros[] = 'CVV inválido (3 ou 4 dígitos).';
    }

    $cpfRaw = trim((string) ($post['cc_cpf'] ?? ''));
    $cpfCheck = validarCpf($cpfRaw);
    if (!$cpfCheck['ok']) {
        $erros[] = 'CPF do titular inválido: ' . ($cpfCheck['erro'] ?? 'erro');
    }

    $postal = preg_replace('/\D/', '', (string) ($post['cc_postal'] ?? ''));
    if (strlen($postal) !== 8) {
        $erros[] = 'CEP inválido (deve ter 8 dígitos).';
    }

    $addrNum = trim((string) ($post['cc_address_number'] ?? ''));
    if ($addrNum === '') {
        $erros[] = 'Número do endereço obrigatório.';
    }

    $phone = preg_replace('/\D/', '', (string) ($post['cc_phone'] ?? ''));
    if (strlen($phone) < 10 || strlen($phone) > 11) {
        $erros[] = 'Telefone inválido (DDD + número).';
    }

    if (!empty($erros)) {
        return [$erros, null];
    }

    $cardData = [
        'creditCard' => [
            'holderName'  => mb_strtoupper($holder),
            'number'      => $number,
            'expiryMonth' => str_pad((string) $month, 2, '0', STR_PAD_LEFT),
            'expiryYear'  => (string) $year,
            'ccv'         => $cvv,
        ],
        'creditCardHolderInfo' => [
            'name'          => $holder,
            'email'         => $emailTitular,
            'cpfCnpj'       => $cpfCheck['cpf'],
            'postalCode'    => $postal,
            'addressNumber' => $addrNum,
            'phone'         => $phone,
        ],
    ];

    return [[], $cardData];
}

// -------------------------------------------------------------------------
// Valida CPF do usuário logado
// -------------------------------------------------------------------------
$cpfCheck = validarCpfUsuario((int) $idUsuario);
$cpfOk    = (bool) $cpfCheck['ok'];

// -------------------------------------------------------------------------
// POST
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /cad/usuario_pagamento.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    // =====================================================================
    // PAGAR DÍVIDA OU MULTA (abre o ASAAS em nova aba)
    // =====================================================================
    if ($action === 'pagar_debito') {
        $r = debitoLinkPagamento((int) ($_POST['id'] ?? 0), 'idUsuario', (int) $idUsuario);
        if (!$r['ok']) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => $r['erro']];
        }
        header('Location: ' . ($r['ok'] ? $r['url'] : '/cad/usuario_pagamento.php'), true, 303);
        exit;
    }

    // Com dívida ou multa em aberto, não se renova a anuidade
    if (in_array($action, ['pagar_anuidade', 'confirmar_anuidade', 'cancelar_e_gerar_nova_anuidade'], true)
        && !empty(debitosAbertos('idUsuario', (int) $idUsuario))
    ) {
        $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Não é possível renovar a anuidade até que todas as dívidas e multas sejam quitadas.'];
        header('Location: /cad/usuario_pagamento.php', true, 303);
        exit;
    }

    // =====================================================================
    // PAGAR ANUIDADE — dispara checagem
    // =====================================================================
    if ($action === 'pagar_anuidade') {
        if (!$cpfOk) {
            $_SESSION['flash'] = [
                'tipo'  => 'danger',
                'texto' => 'Não é possível gerar cobrança: ' . ($cpfCheck['erro'] ?? 'CPF inválido') .
                           ' Atualize seu CPF no perfil antes de continuar.',
            ];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $temFiliado    = getCustaPorItem(PAG_ITEM_ANUIDADE_FILIADO)    !== null;
        $temCompetidor = getCustaPorItem(PAG_ITEM_ANUIDADE_COMPETIDOR) !== null;
        if (!$temFiliado && !$temCompetidor) {
            $_SESSION['flash'] = [
                'tipo'  => 'danger',
                'texto' => 'Nenhum item de anuidade cadastrado em Regime de Custas ("Anuidade Filiado" e/ou "Anuidade Competidor"). Contate a administração.',
            ];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $existente = _pag_buscarAnuidadeExistente((int) $idUsuario);

        if (anuidade_paga_no_ano((int) $idUsuario, (int) date('Y')) || _pag_anuidadePaga($existente)) {
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Anuidade ' . date('Y') . ' já paga.'];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        if (_pag_anuidadePendente($existente)) {
            $_SESSION['anuidade_pendente'] = [
                'id'         => (int) $existente['ID'],
                'tipo'       => (string) $existente['tipo'],
                'status'     => (string) $existente['status'],
                'invoiceUrl' => (string) ($existente['invoiceUrl'] ?? ''),
                'valor'      => (float) $existente['valor'],
                'dtVenc'     => (string) ($existente['dtVencimento'] ?? ''),
            ];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        if (_pag_anuidadeCancelavel($existente)) {
            $_SESSION['anuidade_para_cancelar'] = [
                'id'     => (int) $existente['ID'],
                'tipo'   => (string) $existente['tipo'],
                'status' => (string) $existente['status'],
                'valor'  => (float) $existente['valor'],
            ];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $_SESSION['anuidade_nova'] = true;
        header('Location: /cad/usuario_pagamento.php', true, 303);
        exit;
    }

    // =====================================================================
    // CANCELAR ANUIDADE ANTIGA E GERAR NOVA
    // =====================================================================
    if ($action === 'cancelar_e_gerar_nova_anuidade') {
        $idAnuidade = (int) ($_POST['id_anuidade'] ?? 0);
        if ($idAnuidade <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $pag = getPagamento($idAnuidade);
        if ($pag === false || (int) ($pag['idUsuario'] ?? 0) !== (int) $idUsuario) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Anuidade não encontrada.'];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $st = strtoupper((string) ($pag['status'] ?? ''));
        if (!in_array($st, ['OVERDUE', 'DELETED', 'DECLINED', 'DECLINED_BY_ISSUER'], true)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => "Anuidade com status '{$st}' não pode ser cancelada por este fluxo."];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        if (!in_array($st, ['DELETED', 'DECLINED', 'DECLINED_BY_ISSUER'], true)
            && !empty($pag['idCobrancaAsaas'])
        ) {
            $r = cancelarCobrancaAsaas((string) $pag['idCobrancaAsaas']);
            if (!$r['ok']) {
                app_log('[anuidade] Falha ao cancelar ID ' . $idAnuidade . ' no Asaas: ' . ($r['erro'] ?? '?'), 'AVISO');
            }
        }

        atualizaPagamento($idAnuidade, [
            'status'    => 'DELETED',
            'evento'    => 'PAYMENT_DELETED',
            'dtFechado' => date('Y-m-d H:i:s'),
        ]);
        @gravaLog((int) $idUsuario, null, 'PAG_CANC', "Cancelou anuidade ID $idAnuidade");

        $_SESSION['anuidade_nova'] = true;
        $_SESSION['flash'] = [
            'tipo'  => 'info',
            'texto' => 'Anuidade antiga cancelada. Escolha a nova anuidade.',
        ];
        header('Location: /cad/usuario_pagamento.php', true, 303);
        exit;
    }

    // =====================================================================
    // CONFIRMAR ANUIDADE — cria cobrança
    // =====================================================================
    if ($action === 'confirmar_anuidade') {
        if (anuidade_paga_no_ano((int) $idUsuario, (int) date('Y'))) {
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Anuidade ' . date('Y') . ' já paga.'];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $tipoAnuidade = trim((string) ($_POST['tipo_anuidade'] ?? ''));
        if (!in_array($tipoAnuidade, ['Filiado', 'Competidor'], true)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Escolha o tipo de anuidade.'];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $billingType = strtoupper(trim((string) ($_POST['billing_type'] ?? '')));
        if (!in_array($billingType, ['PIX', 'BOLETO', 'CREDIT_CARD'], true)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Forma de pagamento inválida.'];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        if (!$cpfOk) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'CPF inválido. Atualize seu perfil antes de pagar.'];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $itemNome = 'Anuidade ' . $tipoAnuidade;
        $custaAnuidade = getCustaPorItem($itemNome);
        if ($custaAnuidade === null) {
            $_SESSION['flash'] = [
                'tipo'  => 'danger',
                'texto' => "Item \"$itemNome\" não está cadastrado em Regime de Custas. Contate a administração.",
            ];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        // À vista = PIX ou Boleto (ambos recebem seVista)
        $aVista = ($billingType === 'PIX' || $billingType === 'BOLETO');
        $calc = calcularTaxaParaUsuario((int) $custaAnuidade['ID'], (int) $idUsuario, $aVista);
        if (!$calc['ok']) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao calcular valor: ' . ($calc['erro'] ?? 'erro')];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $valor = $calc['valor_final'];
        if ($valor <= 0) {
            $_SESSION['flash'] = [
                'tipo'  => 'warning',
                'texto' => 'Valor zerado após descontos (isenção total). Entre em contato com a administração para registrar a anuidade.',
            ];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $descricao = "Anuidade $tipoAnuidade " . date('Y') . " - R$ " . number_format($valor, 2, ',', '.');
        if ($calc['desconto_pct'] > 0) {
            $descricao .= " (desconto {$calc['desconto_pct']}%)";
        }

        $cardData = null;

        if ($billingType === 'CREDIT_CARD') {
            $stmtU = db()->prepare('SELECT email FROM cad_usuario WHERE ID = :id LIMIT 1');
            $stmtU->execute([':id' => $idUsuario]);
            $uRow = $stmtU->fetch();
            if ($uRow === false || empty($uRow['email'])) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Usuário sem email cadastrado.'];
                header('Location: /cad/usuario_pagamento.php', true, 303);
                exit;
            }

            [$erros, $cardData] = _pag_montarCardData($_POST, (string) $uRow['email']);
            if (!empty($erros)) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Cartão: ' . implode(' ', $erros)];
                header('Location: /cad/usuario_pagamento.php', true, 303);
                exit;
            }

            $parcelas    = (int) ($_POST['installments'] ?? 1);
            $maxParcelas = _pag_maxParcelas($valor);
            if ($parcelas < 1 || $parcelas > $maxParcelas) {
                $_SESSION['flash'] = [
                    'tipo'  => 'danger',
                    'texto' => "Número de parcelas inválido (mínimo 1x, máximo {$maxParcelas}x para R$ " . number_format($valor, 2, ',', '.') . ").",
                ];
                header('Location: /cad/usuario_pagamento.php', true, 303);
                exit;
            }
            $cardData['installmentCount'] = $parcelas;
        }

        $tipoDb = ($tipoAnuidade === 'Filiado') ? 'anuidade_filiado' : 'anuidade_competidor';
        $r = criarCobrancaAsaas((int) $idUsuario, $valor, $tipoDb, $descricao, $billingType, $cardData);

        if ($r['ok']) {
            $temInvoiceUrl = !empty($r['invoiceUrl']);
            $statusAsaas   = strtoupper((string) ($r['pagamento']['status'] ?? ''));

            if (in_array($statusAsaas, ['DECLINED', 'DECLINED_BY_ISSUER'], true)) {
                $_SESSION['flash'] = [
                    'tipo'  => 'warning',
                    'texto' => 'Cartão recusado pelo emissor. Tente novamente com outro cartão.',
                ];
            } else {
                $msg = "Anuidade $tipoAnuidade gerada (R$ " . number_format($valor, 2, ',', '.') . ").";
                if ($temInvoiceUrl) {
                    $msg .= ' A página de pagamento foi aberta em nova aba.';
                } else {
                    $msg .= ' Pagamento processado (' . _pag_status_label($statusAsaas) . ').';
                }
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => $msg];
            }

            @gravaLog((int) $idUsuario, null, 'PAG_NEW', "Anuidade $tipoAnuidade / $billingType criada ID " . $r['id']);
            $redirect = '/cad/usuario_pagamento.php' . ($temInvoiceUrl ? '?open=' . (int) $r['id'] : '');
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Falha ao gerar anuidade: " . ($r['erro'] ?? 'erro desconhecido')];
            $redirect = '/cad/usuario_pagamento.php';
        }
        header('Location: ' . $redirect, true, 303);
        exit;
    }

    // =====================================================================
    // ATUALIZAR TODOS
    // =====================================================================
    if ($action === 'atualizar_todos') {
        $todos = listaPagamento((int) $idUsuario, null, null, null);
        if ($todos === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Erro ao carregar pagamentos.'];
            header('Location: /cad/usuario_pagamento.php', true, 303);
            exit;
        }

        $atualizados = 0;
        $verificados = 0;
        $erros       = 0;
        $maxVerificar = 30;

        foreach ($todos as $p) {
            if ($verificados >= $maxVerificar) break;

            $st = strtoupper((string) ($p['status'] ?? ''));
            if (!in_array($st, ['PENDING', 'OVERDUE', 'CONFIRMED'], true)) continue;
            if (empty($p['idCobrancaAsaas'])) continue;

            $verificados++;
            $r = consultaStatusCobranca((string) $p['idCobrancaAsaas']);
            if (!$r['ok']) {
                $erros++;
                continue;
            }

            try {
                if (pagamento_sincronizar($p, $r['body']) !== $st) $atualizados++;
            } catch (Throwable $e) {
                app_log('[usuario_pagamento::atualizar] ' . $e->getMessage(), 'ERRO');
                $erros++;
            }
        }

        if ($atualizados > 0) {
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "$atualizados pagamento(s) atualizado(s)."];
            @gravaLog((int) $idUsuario, null, 'PAG_UPD', "Atualizou $atualizados pagamento(s)");
        } elseif ($erros > 0) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => "Nenhuma mudança. $erros erro(s) ao consultar."];
        } elseif ($verificados === 0) {
            $_SESSION['flash'] = ['tipo' => 'info', 'texto' => 'Nenhum pagamento pendente para atualizar.'];
        } else {
            $_SESSION['flash'] = ['tipo' => 'info', 'texto' => 'Nenhuma mudança de status.'];
        }
        header('Location: /cad/usuario_pagamento.php', true, 303);
        exit;
    }

    // =====================================================================
    // CANCELAR (botão da lista)
    // =====================================================================
    if ($action === 'cancelar') {
        $idLocal = (int) ($_POST['id'] ?? 0);
        $pag = getPagamento($idLocal);
        if ($pag === false || (int) ($pag['idUsuario'] ?? 0) !== (int) $idUsuario) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Pagamento não encontrado.'];
        } elseif (in_array(strtolower((string) $pag['tipo']), DEBITO_TIPOS, true)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Dívidas e multas não podem ser canceladas.'];
        } elseif (strtoupper((string) $pag['status']) !== 'PENDING') {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Só é possível cancelar cobranças com status PENDENTE.'];
        } elseif (empty($pag['idCobrancaAsaas'])) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Cobrança sem ID ASAAS — não é possível cancelar.'];
        } else {
            $r = cancelarCobrancaAsaas((string) $pag['idCobrancaAsaas']);
            if ($r['ok']) {
                atualizaPagamento($idLocal, [
                    'status'    => 'DELETED',
                    'evento'    => 'PAYMENT_DELETED',
                    'dtFechado' => date('Y-m-d H:i:s'),
                ]);
                @gravaLog((int) $idUsuario, null, 'PAG_CANC', 'Cancelou cobrança local ID ' . $idLocal);
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Cobrança cancelada.'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao cancelar: ' . ($r['erro'] ?? 'erro desconhecido')];
            }
        }
        header('Location: /cad/usuario_pagamento.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /cad/usuario_pagamento.php', true, 303);
    exit;
}

// -------------------------------------------------------------------------
// GET — trata ?open=<ID>
// -------------------------------------------------------------------------
$urlParaAbrir = null;
if (!empty($_GET['open']) && ctype_digit((string) $_GET['open'])) {
    $pagAbrir = getPagamento((int) $_GET['open']);
    if ($pagAbrir !== false
        && (int) ($pagAbrir['idUsuario'] ?? 0) === (int) $idUsuario
        && !empty($pagAbrir['invoiceUrl'])
    ) {
        $urlParaAbrir = (string) $pagAbrir['invoiceUrl'];
    }
}

// -------------------------------------------------------------------------
// Estados de diálogo (one-shot)
// -------------------------------------------------------------------------
$anuidadePendente     = $_SESSION['anuidade_pendente']      ?? null;
$anuidadeParaCancelar = $_SESSION['anuidade_para_cancelar'] ?? null;
$anuidadeNova         = !empty($_SESSION['anuidade_nova']);
unset($_SESSION['anuidade_pendente'], $_SESSION['anuidade_para_cancelar'], $_SESSION['anuidade_nova']);

$valoresAnuidade = [];
if ($anuidadeNova) {
    $valoresAnuidade = _pag_valoresAnuidade((int) $idUsuario);
    $temAlgum = ($valoresAnuidade['Filiado'] !== null) || ($valoresAnuidade['Competidor'] !== null);
    if (!$temAlgum) {
        $anuidadeNova = false;
        $_SESSION['flash'] = [
            'tipo'  => 'danger',
            'texto' => 'Nenhum item de anuidade cadastrado. Contate a administração.',
        ];
        header('Location: /cad/usuario_pagamento.php', true, 303);
        exit;
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pagamentos = listaPagamento((int) $idUsuario, null, null, null);

$debitos = debitosAbertos('idUsuario', (int) $idUsuario);

$porTipo = [];
if (is_array($pagamentos)) {
    foreach ($pagamentos as $p) {
        if (debitoAberto($p)) continue; // já aparece no bloco de pendentes
        $t = strtolower(trim((string) ($p['tipo'] ?? '')));
        if ($t === '') $t = 'outros';
        if (!isset($porTipo[$t])) $porTipo[$t] = [];
        $porTipo[$t][] = $p;
    }
}

$pageTitle = 'Pagamentos — FBAF';
$activeNav = 'inicio';
$layCssExtra = ['layout_cad_pagamento', 'layout_debitos'];
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<!-- ============================ TOPO ============================ -->
<section class="card">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Meus Pagamentos</h1>
            <p class="muted c-page-header__subtitle">Cobranças geradas pelo sistema (ASAAS).</p>
        </div>
        <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
    </header>

    <?php if (!$cpfOk): ?>
        <div class="alert alert-warning" role="alert">
            <strong>CPF inválido ou não cadastrado.</strong>
            <?= htmlspecialchars((string) ($cpfCheck['erro'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
            Para gerar cobranças, atualize seu CPF no
            <a href="/cad/usuario_perfil.php">perfil</a>.
        </div>
    <?php endif; ?>

    <form method="post">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

        <div class="c-action-bar">
            <button type="submit" name="action" value="atualizar_todos" class="btn btn-secondary">
                🔄 Atualizar
            </button>
            <?php if (!empty($debitos)): ?>
                <button type="button" class="btn deb-bloqueado" aria-disabled="true"
                        onclick="document.getElementById('dlg-debito-aviso').showModal()">
                    💳 Pagar Anuidade
                </button>
            <?php else: ?>
                <button type="submit" name="action" value="pagar_anuidade" class="btn"
                        <?= !$cpfOk ? 'disabled title="Corrija o CPF no perfil para poder gerar cobranças"' : '' ?>>
                    💳 Pagar Anuidade
                </button>
            <?php endif; ?>
        </div>
    </form>
</section>

<!-- ============================ DÍVIDAS E MULTAS ============================ -->
<?php require __DIR__ . '/../lay/bloco_debitos.php'; ?>

<?php if (!empty($debitos)): ?>
<dialog id="dlg-debito-aviso" class="lay-dialogo lay-dialogo--sm">
    <h2>Anuidade bloqueada</h2>
    <p>Não é possível renovar a anuidade até que todas as dívidas e multas sejam quitadas.</p>
    <div class="lay-dialogo-acoes">
        <button type="button" class="btn" data-dialog-close="dlg-debito-aviso">Entendi</button>
    </div>
</dialog>
<?php endif; ?>

<!-- ============================ HISTÓRICO POR TIPO ============================ -->
<?php
if ($pagamentos === false) {
    echo '<section class="card"><div class="alert alert-danger">Erro ao carregar pagamentos. Verifique /log/app.log.</div></section>';
} elseif (empty($pagamentos)) {
    echo '<section class="card"><p class="muted">Você ainda não possui pagamentos. Use o botão acima para gerar uma cobrança.</p></section>';
} else {
    foreach (PAG_TIPOS_DISPLAY as $tipoKey => $titulo):
        if (empty($porTipo[$tipoKey])) continue;
        $itens = $porTipo[$tipoKey];
?>
        <section class="card">
            <h2 class="pag-grupo-titulo"><?= htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8') ?></h2>

            <div class="pag-lista-wrap">
                <table class="pag-lista">
                    <colgroup>
                        <col class="c-1">
                        <col class="c-2">
                        <col class="c-3">
                    </colgroup>
                    <tbody>
                        <?php foreach ($itens as $p):
                            $st         = strtoupper((string) ($p['status'] ?? 'PENDING'));
                            $stLabel    = _pag_status_label($st);
                            $stClass    = _pag_status_class($st);
                            $valor      = (float) ($p['valor'] ?? 0);
                            $billing    = (string) ($p['billingType'] ?? '—');
                            if ($billing === 'UNDEFINED') $billing = '—';
                            $dtVenc     = (string) ($p['dtVencimento'] ?? '');
                            $msg        = trim((string) ($p['msg'] ?? ''));

                            $cancelavel = ($st === 'PENDING') && !empty($p['idCobrancaAsaas'])
                                && !in_array(strtolower((string) ($p['tipo'] ?? '')), DEBITO_TIPOS, true);
                            $invoiceUrl = (string) ($p['invoiceUrl'] ?? '');
                            $temLink    = ($invoiceUrl !== '' && $st !== 'DELETED');

                            $confirmMsg = 'Cancelar a cobrança ID ' . (int) $p['ID']
                                        . "?\n\nA cobrança será removida no ASAAS.";
                        ?>
                            <tr>
                                <td colspan="2" class="pag-desc-cell">
                                    <span class="pag-msg-label">Descrição:</span><?= $msg !== '' ? htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') : '<span class="muted">—</span>' ?>
                                </td>
                                <td rowspan="3" class="pag-link-cell">
                                    <?php if ($temLink): ?>
                                        <a href="<?= htmlspecialchars($invoiceUrl, ENT_QUOTES, 'UTF-8') ?>"
                                           target="_blank" rel="noopener" class="pag-link-btn"
                                           title="Abrir página de pagamento no Asaas">🔗</a>
                                    <?php else: ?>
                                        <span class="muted u-fs-xxs">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>

                            <tr class="pag-row-2">
                                <td>
                                    <span class="pag-status <?= $stClass ?>"><?= htmlspecialchars($stLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td>
                                    <span class="pag-valor-inline">R$ <?= number_format($valor, 2, ',', '.') ?></span>
                                    <span class="pag-billing-inline">· <?= htmlspecialchars($billing, ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                            </tr>

                            <tr class="pag-row-3">
                                <td>
                                    <?php if ($dtVenc !== ''): ?>
                                        <small class="muted">Venc: <?= htmlspecialchars(date('d/m/Y', strtotime($dtVenc)), ENT_QUOTES, 'UTF-8') ?></small>
                                    <?php else: ?>
                                        <span class="muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="u-text-right">
                                    <?php if ($cancelavel): ?>
                                        <form method="post" class="u-inline"
                                              data-confirm="<?= htmlspecialchars($confirmMsg, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="cancelar">
                                            <input type="hidden" name="id" value="<?= (int) $p['ID'] ?>">
                                            <button type="submit" class="btn btn-sm btn-danger">Cancelar</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="muted u-fs-xxs">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
<?php
    endforeach;
}
?>

<!-- ============================ DIÁLOGO: ANUIDADE PENDENTE ============================ -->
<?php if ($anuidadePendente !== null): ?>
<dialog id="dialog-anuidade-pendente" class="pag-dialog" data-auto-open="1">
    <h2>Anuidade Pendente</h2>

    <p>
        Você já tem uma anuidade com status
        <strong><?= htmlspecialchars(_pag_status_label($anuidadePendente['status']), ENT_QUOTES, 'UTF-8') ?></strong>.
    </p>
    <p>
        Valor: <strong>R$ <?= number_format($anuidadePendente['valor'], 2, ',', '.') ?></strong>
        <?php if (!empty($anuidadePendente['dtVenc'])): ?>
            · Vencimento: <strong><?= htmlspecialchars(date('d/m/Y', strtotime($anuidadePendente['dtVenc'])), ENT_QUOTES, 'UTF-8') ?></strong>
        <?php endif; ?>
    </p>

    <?php if ($anuidadePendente['invoiceUrl'] !== ''): ?>
        <p class="u-mt-16">
            <a href="<?= htmlspecialchars($anuidadePendente['invoiceUrl'], ENT_QUOTES, 'UTF-8') ?>"
               target="_blank" rel="noopener" class="btn">
                🔗 Abrir pagamento
            </a>
        </p>
        <p class="muted u-fs-sm2 u-mt-8">
            A página será aberta em nova aba. Se não abrir, verifique o bloqueador de pop-ups
            ou clique novamente.
        </p>
    <?php else: ?>
        <p class="muted u-fs-md u-mt-12">
            Esta cobrança não possui link de pagamento (invoiceUrl). Consulte a lista abaixo
            ou cancele e gere uma nova.
        </p>
    <?php endif; ?>

    <div class="c-dialog-footer">
        <button type="button" class="btn btn-secondary" data-dialog-close="dialog-anuidade-pendente">
            Fechar
        </button>
    </div>
</dialog>
<?php endif; ?>

<!-- ============================ DIÁLOGO: CANCELAR ANUIDADE ANTIGA ============================ -->
<?php if ($anuidadeParaCancelar !== null): ?>
<dialog id="dialog-anuidade-cancelar" class="pag-dialog" data-auto-open="1">
    <form method="post">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="cancelar_e_gerar_nova_anuidade">
        <input type="hidden" name="id_anuidade" value="<?= (int) $anuidadeParaCancelar['id'] ?>">

        <h2>Anuidade <?= htmlspecialchars(_pag_status_label($anuidadeParaCancelar['status']), ENT_QUOTES, 'UTF-8') ?></h2>

        <p>
            Você tem uma anuidade com status
            <strong><?= htmlspecialchars(_pag_status_label($anuidadeParaCancelar['status']), ENT_QUOTES, 'UTF-8') ?></strong>
            no valor de <strong>R$ <?= number_format($anuidadeParaCancelar['valor'], 2, ',', '.') ?></strong>.
        </p>
        <p>
            Deseja cancelar a cobrança antiga e gerar uma nova?
        </p>

        <div class="c-dialog-footer">
            <button type="button" class="btn btn-secondary"
                    data-dialog-close="dialog-anuidade-cancelar">
                Não, voltar
            </button>
            <button type="submit" class="btn">
                Sim, cancelar e gerar nova
            </button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<!-- ============================ DIÁLOGO: ESCOLHER ANUIDADE ============================ -->
<?php if ($anuidadeNova): ?>
<script type="application/json" id="pag-valores-anuidade"><?= json_encode($valoresAnuidade, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

<dialog id="dialog-anuidade-metodo" class="pag-dialog" data-auto-open="1">
    <form method="post" id="form-anuidade-metodo">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_anuidade">

        <h2>Pagar Anuidade <?= date('Y') ?></h2>

        <div class="anu-bloco">
            <p class="anu-bloco-titulo">Tipo de anuidade *</p>
            <div class="anu-tipo-grid">
                <?php
                $dispFiliado    = $valoresAnuidade['Filiado']    !== null;
                $dispCompetidor = $valoresAnuidade['Competidor'] !== null;
                ?>
                <label class="anu-tipo-option <?= $dispCompetidor ? '' : 'disabled' ?>" id="opt-competidor">
                    <input type="radio" name="tipo_anuidade" value="Competidor"
                           <?= $dispCompetidor ? '' : 'disabled' ?>>
                    <span>Anuidade de Competidor<sup>1</sup></span>
                </label>

                <label class="anu-tipo-option <?= $dispFiliado ? '' : 'disabled' ?>" id="opt-filiado">
                    <input type="radio" name="tipo_anuidade" value="Filiado"
                           <?= $dispFiliado ? '' : 'disabled' ?>>
                    <span>Anuidade de Filiado<sup>2</sup></span>
                </label>
            </div>
        </div>

        <div class="anu-bloco u-hidden" id="anu-valor-box">
            <p class="anu-bloco-titulo">Valor</p>
            <div class="anu-valor-linha">
                <span>Anuidade</span>
                <span id="anu-val-base">—</span>
            </div>
            <div class="anu-valor-linha">
                <span>Desconto</span>
                <span id="anu-val-pct">—</span>
            </div>
            <div class="anu-valor-linha anu-valor-final">
                <span>Anuidade com Desconto</span>
                <span id="anu-val-final">—</span>
            </div>
        </div>

        <div class="anu-bloco">
            <p class="anu-bloco-titulo">Forma de pagamento *</p>
            <div class="metodo-grid">
                <label class="metodo-card" id="met-pix">
                    <input type="radio" name="billing_type" value="PIX">
                    <span class="icone" aria-hidden="true">🟢</span>
                    PIX
                </label>
                <label class="metodo-card" id="met-boleto">
                    <input type="radio" name="billing_type" value="BOLETO">
                    <span class="icone" aria-hidden="true">📄</span>
                    Boleto
                </label>
                <label class="metodo-card" id="met-cartao">
                    <input type="radio" name="billing_type" value="CREDIT_CARD">
                    <span class="icone" aria-hidden="true">💳</span>
                    Cartão
                </label>
            </div>
        </div>

        <div class="form-field u-hidden" id="anu-parcelas-wrap">
            <label for="anu-installments">Parcelamento *</label>
            <select id="anu-installments" name="installments">
                <option value="1">1x (à vista)</option>
            </select>
            <p class="muted c-hint">Máximo conforme o valor da anuidade.</p>
        </div>

        <div class="anu-nota-rodape">
            <p><sup>1</sup> <strong>Anuidade de Competidor</strong> deixa o filiado ativo, pode votar e ser votado e permite se inscrever em competições e ter seus resultados validados.</p>
            <p><sup>2</sup> <strong>Anuidade de Filiado</strong> deixa o filiado ativo, pode votar e ser votado, mas não pode se inscrever em competições.</p>
        </div>

        <div class="anu-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-anuidade-metodo">
                Cancelar
            </button>
            <button type="button" class="btn" data-prosseguir-anuidade>
                Prosseguir →
            </button>
        </div>
    </form>
</dialog>

<!-- ============================ DIÁLOGO: CARTÃO ANUIDADE ============================ -->
<dialog id="dialog-anuidade-cartao" class="pag-dialog">
    <form method="post" id="form-anuidade-cartao" autocomplete="off" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_anuidade">
        <input type="hidden" name="billing_type" value="CREDIT_CARD">
        <input type="hidden" name="tipo_anuidade" id="card-anu-tipo" value="Competidor">
        <input type="hidden" name="installments" id="card-anu-installments" value="1">

        <h2 id="card-anu-titulo">Cartão — Anuidade</h2>

        <p class="c-info-box">
            <span id="card-anu-info">—</span>
        </p>

        <p class="muted c-hint c-hint--md">
            Os dados do cartão são enviados diretamente ao Asaas e
            <strong>não são armazenados</strong> em nosso sistema.
        </p>

        <?php if ($isSandbox): ?>
            <div class="cc-aviso">
                <strong>Ambiente de teste (sandbox).</strong>
                Use o cartão <code>4000 0000 0000 0010</code>,
                validade futura (ex.: <code>12/2030</code>) e CVV <code>123</code>.
            </div>
        <?php endif; ?>

        <div class="form-field">
            <label for="cc-number-anu">Número do cartão *</label>
            <input type="text" id="cc-number-anu" name="cc_number" required
                   inputmode="numeric" autocomplete="cc-number"
                   maxlength="19" placeholder="0000 0000 0000 0000">
        </div>

        <div class="form-field">
            <label for="cc-holder-anu">Nome do titular (como impresso no cartão) *</label>
            <input type="text" id="cc-holder-anu" name="cc_holder" required
                   autocomplete="cc-name" maxlength="80">
        </div>

        <div class="cc-grid-3">
            <div class="form-field">
                <label for="cc-expiry-month-anu">Mês *</label>
                <input type="text" id="cc-expiry-month-anu" name="cc_expiry_month" required
                       inputmode="numeric" autocomplete="cc-exp-month"
                       maxlength="2" placeholder="MM">
            </div>
            <div class="form-field">
                <label for="cc-expiry-year-anu">Ano *</label>
                <input type="text" id="cc-expiry-year-anu" name="cc_expiry_year" required
                       inputmode="numeric" autocomplete="cc-exp-year"
                       maxlength="4" placeholder="AAAA">
            </div>
            <div class="form-field">
                <label for="cc-cvv-anu">CVV *</label>
                <input type="text" id="cc-cvv-anu" name="cc_cvv" required
                       inputmode="numeric" autocomplete="cc-csc"
                       maxlength="4" placeholder="123">
            </div>
        </div>

        <div class="form-field">
            <label for="cc-cpf-anu">CPF do titular *</label>
            <input type="text" id="cc-cpf-anu" name="cc_cpf" required
                   inputmode="numeric" maxlength="14"
                   placeholder="000.000.000-00"
                   value="<?= $cpfOk ? htmlspecialchars((string) ($cpfCheck['cpf'] ?? ''), ENT_QUOTES, 'UTF-8') : '' ?>">
        </div>

        <div class="cc-grid-2">
            <div class="form-field">
                <label for="cc-postal-anu">CEP *</label>
                <input type="text" id="cc-postal-anu" name="cc_postal" required
                       inputmode="numeric" maxlength="9"
                       placeholder="00000-000">
            </div>
            <div class="form-field">
                <label for="cc-address-number-anu">Número do endereço *</label>
                <input type="text" id="cc-address-number-anu" name="cc_address_number" required
                       maxlength="10" placeholder="Ex.: 123">
            </div>
        </div>

        <div class="form-field">
            <label for="cc-phone-anu">Telefone *</label>
            <input type="text" id="cc-phone-anu" name="cc_phone" required
                   inputmode="numeric" maxlength="15"
                   placeholder="(71) 99999-9999">
        </div>

        <div class="c-dialog-footer">
            <button type="button" class="btn btn-secondary" data-voltar-metodo-anuidade>← Voltar</button>
            <button type="submit" class="btn">Pagar Anuidade</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php if ($urlParaAbrir !== null): ?>
<script type="application/json" id="pag-url-abrir"><?= json_encode($urlParaAbrir, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>

<?php
$layJsExtra = ['layout_cad_pagamento'];
require_once __DIR__ . '/../lay/rodape.php';