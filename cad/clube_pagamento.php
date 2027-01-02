<?php
// =========================================================================
// /cad/clube_pagamento.php — Pagamentos do clube
//
// O clube pode inscrever integrantes em eventos pagos e pagar as
// inscrições. Fluxo:
//   - Botão "Inscrever Integrante" → dialog 1 (escolher evento + integrante)
//   - "Prosseguir" → dialog 2 (forma de pagamento + valor + desconto)
//   - PIX/Boleto → cria cobrança no Asaas e inscrição
//   - Cartão → dialog 3 (dados do cartão) → cria cobrança e inscrição
//
// Diferenças vs. pagamento do usuário:
//   - sys_pagamento.idClube = clube (e idUsuario = NULL)
//   - Descrição do pagamento tem prefixo "[sigla] "
//   - Customer no Asaas continua sendo o integrante (tem CPF)
//
// Lista de pagamentos:
//   - Ordenada por dtVencimento DESC (mais recente primeiro)
//   - Colunas: Integrante, Evento, Status, Link, Ações
//   - Cancelar só disponível para status PENDING
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../sys/fn_pagamento.php';
require_once __DIR__ . '/../sys/fn_debito.php';
require_once __DIR__ . '/../fin/fn_custa.php';
require_once __DIR__ . '/../evt/fn_evento.php';
require_once __DIR__ . '/fn_clube.php';

inicia_sessao();
exigir_clube();

$idClube = usuario_id();
if ($idClube === null) {
    header('Location: /index.php', true, 303);
    exit;
}

$clube = getClube((int) $idClube);
if ($clube === false) {
    sessao_encerrar();
    header('Location: /index.php', true, 303);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$isSandbox = (strpos(ASAAS_API_URL, 'sandbox') !== false);

// Sigla do clube (prefixo da descrição do pagamento)
$sigla = trim((string) ($clube['curto'] ?? ''));
if ($sigla === '') {
    $sigla = trim((string) ($clube['nome'] ?? 'Clube'));
    if (mb_strlen($sigla) > 15) $sigla = mb_substr($sigla, 0, 15);
}
$siglaPrefix = '[' . $sigla . '] ';

// =========================================================================
// Helpers
// =========================================================================

/**
 * Eventos com inscrições abertas HOJE e que tenham item de custa (idItem).
 * Retorna competições e cursos misturados.
 */
function _cp_eventosAbertos(): array
{
    $hoje = date('Y-m-d');
    $out  = [];
    try {
        $stmt = db()->prepare(
            "SELECT 'competicao' AS tipo, c.ID, c.nomeComp, c.nomeEtapa, c.idItem
               FROM evt_competicao c
               JOIN evt_agenda a ON a.tipo = 'competicao' AND a.idEvento = c.ID
              WHERE a.status = 'ativo'
                AND c.dataIniInsc IS NOT NULL
                AND c.datafimInsc IS NOT NULL
                AND c.dataIniInsc <= :h1
                AND c.datafimInsc >= :h2
                AND c.idItem IS NOT NULL
              ORDER BY c.nomeComp ASC"
        );
        $stmt->execute([':h1' => $hoje, ':h2' => $hoje]);
        while ($r = $stmt->fetch()) {
            $nome = trim((string) ($r['nomeComp'] ?? ''));
            if (!empty($r['nomeEtapa'])) {
                $nome .= ($nome !== '' ? ' — ' : '') . $r['nomeEtapa'];
            }
            if ($nome === '') $nome = 'Competição #' . $r['ID'];
            $out[] = [
                'tipo'   => 'competicao',
                'ID'     => (int) $r['ID'],
                'idItem' => (int) $r['idItem'],
                'nome'   => $nome,
                'label'  => '[COMPETIÇÃO] ' . $nome,
            ];
        }

        $stmt = db()->prepare(
            "SELECT 'curso' AS tipo, cu.ID, cu.descricao, cu.idItem
               FROM evt_curso cu
               JOIN evt_agenda a ON a.tipo = 'curso' AND a.idEvento = cu.ID
              WHERE a.status = 'ativo'
                AND cu.dataIniInsc IS NOT NULL
                AND cu.datafimInsc IS NOT NULL
                AND cu.dataIniInsc <= :h1
                AND cu.datafimInsc >= :h2
                AND cu.idItem IS NOT NULL
              ORDER BY cu.descricao ASC"
        );
        $stmt->execute([':h1' => $hoje, ':h2' => $hoje]);
        while ($r = $stmt->fetch()) {
            $desc = trim((string) ($r['descricao'] ?? ''));
            $linhas = preg_split('/\r?\n/', $desc);
            $nome = trim((string) ($linhas[0] ?? ''));
            if ($nome === '') $nome = 'Curso #' . $r['ID'];
            if (mb_strlen($nome) > 60) $nome = mb_substr($nome, 0, 57) . '...';
            $out[] = [
                'tipo'   => 'curso',
                'ID'     => (int) $r['ID'],
                'idItem' => (int) $r['idItem'],
                'nome'   => $nome,
                'label'  => '[CURSO] ' . $nome,
            ];
        }
    } catch (PDOException $e) {
        app_log('[clube_pagamento::_cp_eventosAbertos] ' . $e->getMessage(), 'ERRO');
    }
    usort($out, static fn($a, $b) => strcmp($a['label'], $b['label']));
    return $out;
}

/**
 * Integrantes do clube (cad_usuario com idClube = clube).
 */
function _cp_membrosClube(int $idClube): array
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, nome, curto, cpf, email
               FROM cad_usuario
              WHERE idClube = :c
              ORDER BY nome ASC'
        );
        $stmt->execute([':c' => $idClube]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[clube_pagamento::_cp_membrosClube] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}

/**
 * Lista pagamentos do clube (com info do integrante + evento via JOIN
 * nas tabelas de inscrição). Ordenado por dtVencimento DESC.
 */
function _cp_listarPagamentos(int $idClube): array
{
    $out = [];
    try {
        // Competições
        $stmt = db()->prepare(
            'SELECT p.ID AS pagId, p.status, p.invoiceUrl, p.dtVencimento,
                    p.valor, p.billingType, p.idCobrancaAsaas, p.msg AS pagMsg,
                    i.ID AS inscId, i.idUsuario AS membroId,
                    u.nome AS usuarioNome, u.curto AS usuarioCurto,
                    c.nomeComp, c.nomeEtapa, c.descricao AS compDescricao,
                    "competicao" AS tipoEvento
               FROM sys_pagamento p
               INNER JOIN evt_compet_inscricoes i ON i.idPagamento = p.ID
               INNER JOIN cad_usuario u ON u.ID = i.idUsuario
               INNER JOIN evt_competicao c ON c.ID = i.idEvento
              WHERE p.idClube = :c'
        );
        $stmt->execute([':c' => $idClube]);
        while ($r = $stmt->fetch()) $out[] = $r;

        // Cursos
        $stmt = db()->prepare(
            'SELECT p.ID AS pagId, p.status, p.invoiceUrl, p.dtVencimento,
                    p.valor, p.billingType, p.idCobrancaAsaas, p.msg AS pagMsg,
                    i.ID AS inscId, i.idUsuario AS membroId,
                    u.nome AS usuarioNome, u.curto AS usuarioCurto,
                    NULL AS nomeComp, NULL AS nomeEtapa, cu.descricao AS compDescricao,
                    "curso" AS tipoEvento
               FROM sys_pagamento p
               INNER JOIN evt_curso_inscricoes i ON i.idPagamento = p.ID
               INNER JOIN cad_usuario u ON u.ID = i.idUsuario
               INNER JOIN evt_curso cu ON cu.ID = i.idEvento
              WHERE p.idClube = :c'
        );
        $stmt->execute([':c' => $idClube]);
        while ($r = $stmt->fetch()) $out[] = $r;
    } catch (PDOException $e) {
        app_log('[clube_pagamento::_cp_listarPagamentos] ' . $e->getMessage(), 'ERRO');
    }

    // Ordena: dtVencimento DESC, pagId DESC
    usort($out, static function ($a, $b) {
        $cmp = strcmp((string) ($b['dtVencimento'] ?? ''), (string) ($a['dtVencimento'] ?? ''));
        if ($cmp !== 0) return $cmp;
        return (int) $b['pagId'] <=> (int) $a['pagId'];
    });

    return $out;
}

/**
 * Busca inscrição (comp OU curso) associada a um idPagamento.
 * Retorna ['tipo'=>'competicao'|'curso','ID'=>int,'status'=>string] ou null.
 */
function _cp_buscarInscricaoPorPagamento(int $pagId): ?array
{
    try {
        $stmt = db()->prepare(
            "SELECT 'competicao' AS tipo, ID, status
               FROM evt_compet_inscricoes
              WHERE idPagamento = :p
              LIMIT 1"
        );
        $stmt->execute([':p' => $pagId]);
        $r = $stmt->fetch();
        if ($r !== false) {
            return ['tipo' => 'competicao', 'ID' => (int) $r['ID'], 'status' => (string) ($r['status'] ?? '')];
        }

        $stmt = db()->prepare(
            "SELECT 'curso' AS tipo, ID, status
               FROM evt_curso_inscricoes
              WHERE idPagamento = :p
              LIMIT 1"
        );
        $stmt->execute([':p' => $pagId]);
        $r = $stmt->fetch();
        if ($r !== false) {
            return ['tipo' => 'curso', 'ID' => (int) $r['ID'], 'status' => (string) ($r['status'] ?? '')];
        }
        return null;
    } catch (PDOException $e) {
        app_log('[clube_pagamento::_cp_buscarInscricaoPorPagamento] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

/**
 * Verifica se o integrante já tem inscrição ATIVA (não cancelada) no evento.
 * Retorna a inscrição (['ID', 'status', 'idPagamento']) ou null.
 */
function _cp_membroJaInscrito(int $membroId, int $idEvento, string $tipoEvento): ?array
{
    $tabela = ($tipoEvento === 'competicao') ? 'evt_compet_inscricoes' : 'evt_curso_inscricoes';
    try {
        $stmt = db()->prepare(
            "SELECT ID, status, idPagamento
               FROM $tabela
              WHERE idUsuario = :u AND idEvento = :e
              ORDER BY ID DESC
              LIMIT 1"
        );
        $stmt->execute([':u' => $membroId, ':e' => $idEvento]);
        $row = $stmt->fetch();
        if ($row === false) return null;
        return [
            'ID'          => (int) $row['ID'],
            'status'      => (string) ($row['status'] ?? ''),
            'idPagamento' => ($row['idPagamento'] !== null) ? (int) $row['idPagamento'] : null,
        ];
    } catch (PDOException $e) {
        app_log('[clube_pagamento::_cp_membroJaInscrito] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

function _cp_maxParcelas(float $valor): int
{
    if ($valor <= 0) return 1;
    $n = (int) floor($valor / 10);
    if ($n < 1) $n = 1;
    if ($n > 6) $n = 6;
    return $n;
}

function _cp_statusLabel(string $status): string
{
    $map = [
        'PENDING'       => 'Pendente',
        'RECEIVED'      => 'Pago',
        'CONFIRMED'     => 'Confirmado',
        'OVERDUE'       => 'Vencido',
        'DECLINED'      => 'Recusado',
        'DELETED'       => 'Cancelado',
        'REFUNDED'      => 'Estornado',
    ];
    return $map[strtoupper($status)] ?? strtoupper($status);
}

function _cp_statusClass(string $status): string
{
    $st = strtoupper($status);
    if (in_array($st, ['RECEIVED', 'CONFIRMED'], true)) return 'lay-badge-received';
    if ($st === 'OVERDUE' || in_array($st, ['DECLINED', 'DECLINED_BY_ISSUER'], true)) return 'lay-badge-overdue';
    if ($st === 'DELETED') return 'lay-badge-deleted';
    return 'lay-badge-pending';
}

// =========================================================================
// POST
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /cad/clube_pagamento.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    // -------- Pagar dívida ou multa (abre o ASAAS em nova aba) --------
    if ($action === 'pagar_debito') {
        $r = debitoLinkPagamento((int) ($_POST['id'] ?? 0), 'idClube', (int) $idClube);
        if (!$r['ok']) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => $r['erro']];
        }
        header('Location: ' . ($r['ok'] ? $r['url'] : '/cad/clube_pagamento.php'), true, 303);
        exit;
    }

    // -------- Confirmar inscrição (cria pagamento + inscrição) --------
    if ($action === 'confirmar_inscricao') {
        $evRaw       = trim((string) ($_POST['evento'] ?? ''));
        $membroId    = (int) ($_POST['membro'] ?? 0);
        $billingType = strtoupper(trim((string) ($_POST['billing_type'] ?? '')));

        // Parse do evento ("tipo:ID")
        if (strpos($evRaw, ':') === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Evento inválido.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }
        [$tipoEvento, $idEvStr] = explode(':', $evRaw, 2);
        if (!in_array($tipoEvento, ['competicao', 'curso'], true) || !ctype_digit($idEvStr)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Evento inválido.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }
        $idEvento = (int) $idEvStr;

        if ($membroId <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Selecione um integrante.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }
        if (!in_array($billingType, ['PIX', 'BOLETO', 'CREDIT_CARD'], true)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Forma de pagamento inválida.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        // Confirma que o integrante é do clube
        $stmtM = db()->prepare('SELECT ID, nome, email, cpf FROM cad_usuario WHERE ID = :id AND idClube = :c LIMIT 1');
        $stmtM->execute([':id' => $membroId, ':c' => $idClube]);
        $membro = $stmtM->fetch();
        if ($membro === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Integrante não pertence ao clube.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        // Busca o evento
        $evento = null;
        if ($tipoEvento === 'competicao') {
            $evento = getCompeticao($idEvento);
        } else {
            $evento = getCurso($idEvento);
        }
        if ($evento === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Evento não encontrado.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        // Verifica janela de inscrição
        $hoje = date('Y-m-d');
        $dataIni = (string) ($evento['dataIniInsc'] ?? '');
        $dataFim = (string) ($evento['datafimInsc'] ?? '');
        if ($dataIni === '' || $dataFim === '') {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Este evento não tem janela de inscrição configurada.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }
        if ($hoje < $dataIni || $hoje > $dataFim) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Fora do prazo de inscrição para este evento.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        // Verifica idItem
        $idItem = (int) ($evento['idItem'] ?? 0);
        if ($idItem <= 0) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Este evento não tem taxa configurada.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }
        $custa = getCusta($idItem);
        if ($custa === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Item de custa não encontrado.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        // Competição: somente Competidor com anuidade em dia
        if ($tipoEvento === 'competicao') {
            $stmtC = db()->prepare('SELECT acessFiliado, regularidade FROM cad_usuario WHERE ID = :id LIMIT 1');
            $stmtC->execute([':id' => $membroId]);
            $dadosMembro = $stmtC->fetch();
            if (($dadosMembro['acessFiliado'] ?? '') !== 'Competidor' || ($dadosMembro['regularidade'] ?? '') !== 'Ativo') {
                $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Somente integrantes Competidores com anuidade em dia podem se inscrever em competições.'];
                header('Location: /cad/clube_pagamento.php', true, 303);
                exit;
            }
        }

        // Verifica se já existe inscrição ativa
        $jaInscrito = _cp_membroJaInscrito($membroId, $idEvento, $tipoEvento);
        if ($jaInscrito !== null
            && !in_array(strtoupper((string) $jaInscrito['status']), ['CANCELADO', 'CANCELADA', 'DELETED'], true)
        ) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Este integrante já está inscrito neste evento.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        // Calcula valor com desconto
        $aVista = in_array($billingType, ['PIX', 'BOLETO'], true);
        $calc = calcularTaxaParaUsuario($idItem, $membroId, $aVista);
        if (!$calc['ok']) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao calcular valor: ' . ($calc['erro'] ?? 'erro')];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }
        $valor = $calc['valor_final'];
        if ($valor <= 0) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Valor zerado após descontos. Contate a administração.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        // Monta cardData se for cartão
        $cardData = null;
        if ($billingType === 'CREDIT_CARD') {
            $erros = [];
            $number = preg_replace('/\D/', '', (string) ($_POST['cc_number'] ?? ''));
            if (strlen($number) < 13 || strlen($number) > 19) $erros[] = 'Número do cartão inválido.';
            $holder = trim((string) ($_POST['cc_holder'] ?? ''));
            if (mb_strlen($holder) < 3) $erros[] = 'Nome do titular inválido.';
            $month = (int) ($_POST['cc_expiry_month'] ?? 0);
            if ($month < 1 || $month > 12) $erros[] = 'Mês de validade inválido.';
            $year = (int) ($_POST['cc_expiry_year'] ?? 0);
            if ($year < (int) date('Y') || $year > 2099) $erros[] = 'Ano de validade inválido.';
            $cvv = preg_replace('/\D/', '', (string) ($_POST['cc_cvv'] ?? ''));
            if (strlen($cvv) < 3 || strlen($cvv) > 4) $erros[] = 'CVV inválido.';
            $cpfTit = validarCpf((string) ($_POST['cc_cpf'] ?? ''));
            if (!$cpfTit['ok']) $erros[] = 'CPF do titular inválido: ' . ($cpfTit['erro'] ?? 'erro');
            $postal = preg_replace('/\D/', '', (string) ($_POST['cc_postal'] ?? ''));
            if (strlen($postal) !== 8) $erros[] = 'CEP inválido.';
            $addrNum = trim((string) ($_POST['cc_address_number'] ?? ''));
            if ($addrNum === '') $erros[] = 'Número do endereço obrigatório.';
            $phone = preg_replace('/\D/', '', (string) ($_POST['cc_phone'] ?? ''));
            if (strlen($phone) < 10 || strlen($phone) > 11) $erros[] = 'Telefone inválido.';

            if (!empty($erros)) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Cartão: ' . implode(' ', $erros)];
                header('Location: /cad/clube_pagamento.php', true, 303);
                exit;
            }

            $parcelas    = (int) ($_POST['installments'] ?? 1);
            $maxParcelas = _cp_maxParcelas($valor);
            if ($parcelas < 1 || $parcelas > $maxParcelas) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Parcelas inválidas (mínimo 1x, máximo {$maxParcelas}x)."];
                header('Location: /cad/clube_pagamento.php', true, 303);
                exit;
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
                    'email'         => (string) ($membro['email'] ?? ''),
                    'cpfCnpj'       => $cpfTit['cpf'],
                    'postalCode'    => $postal,
                    'addressNumber' => $addrNum,
                    'phone'         => $phone,
                ],
                'installmentCount' => $parcelas,
            ];
        }

        // Monta descrição com sigla do clube
        $eventoNome = '';
        if ($tipoEvento === 'competicao') {
            $eventoNome = trim((string) ($evento['nomeComp'] ?? ''));
            if (!empty($evento['nomeEtapa'])) {
                $eventoNome .= ($eventoNome !== '' ? ' — ' : '') . $evento['nomeEtapa'];
            }
        } else {
            $desc = trim((string) ($evento['descricao'] ?? ''));
            $linhas = preg_split('/\r?\n/', $desc);
            $eventoNome = trim((string) ($linhas[0] ?? ''));
        }
        if ($eventoNome === '') $eventoNome = 'Evento #' . $idEvento;

        $descricao = $siglaPrefix
                   . 'Inscrição ' . $eventoNome
                   . ' - ' . $membro['nome']
                   . ' - R$ ' . number_format($valor, 2, ',', '.');
        if ($calc['desconto_pct'] > 0) {
            $descricao .= " (desconto {$calc['desconto_pct']}%)";
        }
        if (mb_strlen($descricao) > 250) {
            $descricao = mb_substr($descricao, 0, 247) . '...';
        }

        // Cria cobrança no Asaas (customer = integrante)
        $r = criarCobrancaAsaas((int) $membroId, $valor, 'evento', $descricao, $billingType, $cardData);
        if (!$r['ok']) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao gerar cobrança: ' . ($r['erro'] ?? 'erro desconhecido')];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        $idPagLocal  = (int) $r['id'];
        $statusAsaas = strtoupper((string) ($r['pagamento']['status'] ?? 'PENDING'));

        // Recusa de cartão → não cria inscrição
        if (in_array($statusAsaas, ['DECLINED', 'DECLINED_BY_ISSUER'], true)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Cartão recusado pelo emissor. Tente novamente.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        // Atribui o pagamento ao clube (idClube) e limpa idUsuario
        try {
            db()->prepare('UPDATE sys_pagamento SET idUsuario = NULL, idClube = :c WHERE ID = :id')
                ->execute([':c' => $idClube, ':id' => $idPagLocal]);
        } catch (PDOException $e) {
            app_log('[clube_pagamento::reatribuir_clube] ' . $e->getMessage(), 'ERRO');
        }

        // Cria inscrição
        $statusInsc = in_array($statusAsaas, ['CONFIRMED', 'RECEIVED', 'RECEIVED_IN_CASH'], true)
            ? 'Pago'
            : 'Pendente';

        $idInsc = false;
        if ($tipoEvento === 'competicao') {
            $idInsc = gravaCompetInscricao([
                'idEvento'    => $idEvento,
                'idUsuario'   => $membroId,
                'idPagamento' => $idPagLocal,
                'sessao'      => null,
                'idClube'     => $idClube,
                'sexo'        => null,
                'divisao'     => null,
                'classe'      => null,
                'status'      => $statusInsc,
            ]);
        } else {
            $idInsc = gravaCursoInscricao([
                'idEvento'    => $idEvento,
                'idUsuario'   => $membroId,
                'idPagamento' => $idPagLocal,
                'idClube'     => $idClube,
                'status'      => $statusInsc,
            ]);
        }

        if ($idInsc === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Cobrança criada (ID $idPagLocal), mas falhou gravar a inscrição. Contate a administração."];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        @gravaLog(null, $idClube, 'INSC_CLB', "Inscreveu integrante $membroId no evento $tipoEvento:$idEvento (pag $idPagLocal)");

        $temInvoiceUrl = !empty($r['invoiceUrl']);
        $msg = "Inscrição gerada (R$ " . number_format($valor, 2, ',', '.') . ").";
        if ($temInvoiceUrl) {
            $msg .= ' A página de pagamento foi aberta em nova aba.';
        } else {
            $msg .= " Pagamento processado ($statusInsc).";
        }
        $_SESSION['flash'] = ['tipo' => 'success', 'texto' => $msg];

        $redirect = '/cad/clube_pagamento.php' . ($temInvoiceUrl ? '?open=' . (int) $idPagLocal : '');
        header('Location: ' . $redirect, true, 303);
        exit;
    }

    // -------- Cancelar pagamento --------
    if ($action === 'cancelar') {
        $pagId = (int) ($_POST['id'] ?? 0);
        if ($pagId <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        // Busca pagamento e valida que é do clube
        try {
            $stmt = db()->prepare(
                "SELECT ID, status, idCobrancaAsaas FROM sys_pagamento
                  WHERE ID = :id AND idClube = :c AND tipo NOT IN ('divida', 'multa') LIMIT 1"
            );
            $stmt->execute([':id' => $pagId, ':c' => $idClube]);
            $pag = $stmt->fetch();
        } catch (PDOException $e) {
            app_log('[clube_pagamento::cancelar/busca] ' . $e->getMessage(), 'ERRO');
            $pag = false;
        }

        if ($pag === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Pagamento não encontrado.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }
        if (strtoupper((string) $pag['status']) !== 'PENDING') {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Só é possível cancelar cobranças com status PENDENTE.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }
        if (empty($pag['idCobrancaAsaas'])) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Cobrança sem ID ASAAS — não é possível cancelar.'];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        $r = cancelarCobrancaAsaas((string) $pag['idCobrancaAsaas']);
        if (!$r['ok']) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao cancelar: ' . ($r['erro'] ?? 'erro desconhecido')];
            header('Location: /cad/clube_pagamento.php', true, 303);
            exit;
        }

        atualizaPagamento($pagId, [
            'status'    => 'DELETED',
            'evento'    => 'PAYMENT_DELETED',
            'dtFechado' => date('Y-m-d H:i:s'),
        ]);

        // Cancela inscrição associada (se houver)
        $insc = _cp_buscarInscricaoPorPagamento($pagId);
        if ($insc !== null) {
            if ($insc['tipo'] === 'competicao') {
                atualizaCompetInscricao($insc['ID'], ['status' => 'Cancelado']);
            } else {
                atualizaCursoInscricao($insc['ID'], ['status' => 'Cancelado']);
            }
        }

        @gravaLog(null, $idClube, 'PAG_CANC', "Cancelou pagamento ID $pagId");
        $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Pagamento cancelado.'];
        header('Location: /cad/clube_pagamento.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /cad/clube_pagamento.php', true, 303);
    exit;
}

// =========================================================================
// GET
// =========================================================================

// ?open=ID → abre invoiceUrl
$urlParaAbrir = null;
if (!empty($_GET['open']) && ctype_digit((string) $_GET['open'])) {
    try {
        $stmt = db()->prepare(
            'SELECT idClube, invoiceUrl FROM sys_pagamento WHERE ID = :id LIMIT 1'
        );
        $stmt->execute([':id' => (int) $_GET['open']]);
        $row = $stmt->fetch();
        if ($row !== false
            && (int) ($row['idClube'] ?? 0) === (int) $idClube
            && !empty($row['invoiceUrl'])
        ) {
            $urlParaAbrir = (string) $row['invoiceUrl'];
        }
    } catch (PDOException $e) {
        app_log('[clube_pagamento::open] ' . $e->getMessage(), 'ERRO');
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Eventos abertos + membros do clube
$eventos = _cp_eventosAbertos();
$membros = _cp_membrosClube($idClube);

// Mapa de combos (evento+membro) → valores calculados
$comboMap = [];
if (!empty($eventos) && !empty($membros)) {
    $custasMap = [];
    foreach ($eventos as $ev) {
        if (!isset($custasMap[$ev['idItem']])) {
            $c = getCusta((int) $ev['idItem']);
            if ($c !== false) $custasMap[$ev['idItem']] = $c;
        }
    }
    $ctxMap = [];
    foreach ($membros as $m) {
        $ctx = contextoUsuario((int) $m['ID'], false);
        if ($ctx !== false) $ctxMap[(int) $m['ID']] = $ctx;
    }
    foreach ($eventos as $ev) {
        $custa = $custasMap[$ev['idItem']] ?? null;
        if ($custa === null) continue;
        foreach ($membros as $m) {
            $mId = (int) $m['ID'];
            $ctx = $ctxMap[$mId] ?? null;
            if ($ctx === null) continue;
            $calcSem = calcularTaxaCusta($custa, array_merge($ctx, ['aVista' => false]));
            $calcCom = calcularTaxaCusta($custa, array_merge($ctx, ['aVista' => true]));
            $key = $ev['tipo'] . ':' . $ev['ID'] . ':' . $mId;
            $comboMap[$key] = [
                'base'            => $calcSem['base'],
                'pct_sem_vista'   => $calcSem['desconto_pct'],
                'pct_com_vista'   => $calcCom['desconto_pct'],
                'valor_sem_vista' => $calcSem['valor_final'],
                'valor_com_vista' => $calcCom['valor_final'],
                'eventoNome'      => $ev['nome'],
                'membroNome'      => (string) $m['nome'],
            ];
        }
    }
}

// Lista de pagamentos do clube
$pagamentos = _cp_listarPagamentos($idClube);

$pageTitle = 'Pagamentos — FBAF';
$activeNav = '';
$layCssExtra = ['layout_cad', 'layout_debitos'];
$debitos = debitosAbertos('idClube', (int) $idClube);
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
            <h1 class="c-page-header__title">Pagamentos do Clube</h1>
            <p class="muted c-page-header__subtitle">
                Cobranças geradas pelo clube para seus integrantes.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/clube_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </header>

    <div class="c-action-bar u-mt-8">
        <button type="button" class="btn" data-abrir-inscricao>➕ Inscrever Integrante</button>
    </div>
</section>

<!-- ============================ LISTA DE PAGAMENTOS ============================ -->
<?php require __DIR__ . '/../lay/bloco_debitos.php'; ?>

<section class="card">
    <?php if (empty($pagamentos)): ?>
        <p class="muted u-m-0">Nenhum pagamento gerado pelo clube.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Integrante</th>
                    <th>Evento</th>
                    <th class="u-w-130">Status</th>
                    <th class="u-w-100">Link</th>
                    <th class="u-w-100 u-text-right">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pagamentos as $p):
                    $st = strtoupper((string) ($p['status'] ?? ''));
                    $stLabel = _cp_statusLabel($st);
                    $stClass = _cp_statusClass($st);

                    $nomeIntegrante = !empty($p['usuarioCurto'])
                        ? (string) $p['usuarioCurto']
                        : (string) ($p['usuarioNome'] ?? '—');

                    $eventoDesc = '';
                    if (($p['tipoEvento'] ?? '') === 'competicao') {
                        $eventoDesc = trim((string) ($p['nomeComp'] ?? ''));
                        if (!empty($p['nomeEtapa'])) {
                            $eventoDesc .= ($eventoDesc !== '' ? ' — ' : '') . $p['nomeEtapa'];
                        }
                    } else {
                        $d = trim((string) ($p['compDescricao'] ?? ''));
                        $linhas = preg_split('/\r?\n/', $d);
                        $eventoDesc = trim((string) ($linhas[0] ?? ''));
                        if (mb_strlen($eventoDesc) > 60) $eventoDesc = mb_substr($eventoDesc, 0, 57) . '...';
                    }
                    if ($eventoDesc === '') $eventoDesc = '—';

                    $invoiceUrl = (string) ($p['invoiceUrl'] ?? '');
                    $temLink    = ($invoiceUrl !== '' && $st !== 'DELETED');
                    $cancelavel = ($st === 'PENDING') && !empty($p['idCobrancaAsaas']);

                    $confirmCancel = 'Cancelar o pagamento ID ' . (int) $p['pagId']
                                   . "?\n\nA cobrança será removida no ASAAS e a inscrição será marcada como cancelada.";
                ?>
                    <tr>
                        <td><?= htmlspecialchars($nomeIntegrante, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($eventoDesc, ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <span class="lay-badge <?= $stClass ?>">
                                <?= htmlspecialchars($stLabel, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td>
                            <?php if ($temLink): ?>
                                <a href="<?= htmlspecialchars($invoiceUrl, ENT_QUOTES, 'UTF-8') ?>"
                                   target="_blank" rel="noopener" class="cp-link"
                                   title="Abrir página de pagamento">🔗 Abrir</a>
                            <?php else: ?>
                                <span class="muted u-fs-xxs">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="u-text-right">
                            <?php if ($cancelavel): ?>
                                <form method="post" class="u-inline"
                                      data-confirm="<?= htmlspecialchars($confirmCancel, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="cancelar">
                                    <input type="hidden" name="id" value="<?= (int) $p['pagId'] ?>">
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
    <?php endif; ?>
</section>

<!-- ============================ DIALOG 1: ESCOLHER EVENTO + INTEGRANTE ============================ -->
<dialog id="cp-dialog-evm" class="lay-dialogo">
    <form method="dialog" id="cp-form-evm">
        <h2>Inscrever integrante</h2>

        <div class="form-field">
            <label for="cp-evento">Evento (inscrições abertas) *</label>
            <select id="cp-evento" required>
                <option value="">— Selecione —</option>
                <?php foreach ($eventos as $ev): ?>
                    <option value="<?= htmlspecialchars($ev['tipo'] . ':' . $ev['ID'], ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($ev['label'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (empty($eventos)): ?>
                <p class="c-hint">
                    Nenhum evento com inscrições abertas e taxa configurada.
                </p>
            <?php endif; ?>
        </div>

        <div class="form-field">
            <label for="cp-membro">Integrante do clube *</label>
            <select id="cp-membro" required>
                <option value="">— Selecione —</option>
                <?php foreach ($membros as $m):
                    $labelM = !empty($m['curto'])
                        ? $m['curto'] . ' — ' . $m['nome']
                        : (string) $m['nome'];
                ?>
                    <option value="<?= (int) $m['ID'] ?>">
                        <?= htmlspecialchars($labelM, ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (empty($membros)): ?>
                <p class="c-hint">
                    Nenhum integrante cadastrado no clube.
                </p>
            <?php endif; ?>
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="cp-dialog-evm">Cancelar</button>
            <button type="button" class="btn" data-prosseguir-evm
                    <?= (empty($eventos) || empty($membros)) ? 'disabled' : '' ?>>
                Prosseguir →
            </button>
        </div>
    </form>
</dialog>

<!-- ============================ DIALOG 2: MÉTODO DE PAGAMENTO ============================ -->
<dialog id="cp-dialog-metodo" class="lay-dialogo">
    <form method="post" id="cp-form-metodo" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_inscricao">
        <input type="hidden" name="evento" id="cp-met-evento" value="">
        <input type="hidden" name="membro" id="cp-met-membro" value="">

        <h2 id="cp-met-titulo">Forma de pagamento</h2>

        <div class="lay-dialogo-valor-box" id="cp-valor-box">
            <div class="lay-dialogo-valor-linha">
                <span id="cp-val-nome">—</span>
                <span id="cp-val-base">—</span>
            </div>
            <div class="lay-dialogo-valor-linha">
                <span>Desconto</span>
                <span id="cp-val-pct">—</span>
            </div>
            <div class="lay-dialogo-valor-linha lay-dialogo-valor-final">
                <span>Valor com Desconto</span>
                <span id="cp-val-final">—</span>
            </div>
        </div>

        <div class="form-field u-mt-14">
            <label>Forma de pagamento *</label>
            <div class="lay-dialogo-metodo-grid">
                <label class="lay-dialogo-metodo-card" id="cp-met-pix">
                    <input type="radio" name="billing_type" value="PIX" checked>
                    <span class="icone" aria-hidden="true">🟢</span>
                    PIX
                </label>
                <label class="lay-dialogo-metodo-card" id="cp-met-boleto">
                    <input type="radio" name="billing_type" value="BOLETO">
                    <span class="icone" aria-hidden="true">📄</span>
                    Boleto
                </label>
                <label class="lay-dialogo-metodo-card" id="cp-met-cartao">
                    <input type="radio" name="billing_type" value="CREDIT_CARD">
                    <span class="icone" aria-hidden="true">💳</span>
                    Cartão
                </label>
            </div>
        </div>

        <div class="form-field u-hidden" id="cp-parcelas-wrap">
            <label for="cp-installments">Parcelamento *</label>
            <select id="cp-installments" name="installments">
                <option value="1">1x (à vista)</option>
            </select>
            <p class="c-hint">Máximo conforme o valor — cada parcela mínima de R$ 10,00 (limite de 6x).</p>
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-voltar-evm>← Voltar</button>
            <button type="button" class="btn" data-prosseguir-metodo>Prosseguir →</button>
        </div>
    </form>
</dialog>

<!-- ============================ DIALOG 3: CARTÃO ============================ -->
<dialog id="cp-dialog-cartao" class="lay-dialogo">
    <form method="post" id="cp-form-cartao" autocomplete="off" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_inscricao">
        <input type="hidden" name="billing_type" value="CREDIT_CARD">
        <input type="hidden" name="evento" id="cp-card-evento" value="">
        <input type="hidden" name="membro" id="cp-card-membro" value="">
        <input type="hidden" name="installments" id="cp-card-installments" value="1">

        <h2>Cartão de Crédito</h2>

        <p class="c-info-box">
            <span id="cp-card-info">—</span>
        </p>

        <p class="muted c-hint c-hint--md">
            Os dados do cartão são enviados diretamente ao Asaas e
            <strong>não são armazenados</strong> em nosso sistema.
        </p>

        <?php if ($isSandbox): ?>
            <div class="lay-dialogo-cc-aviso">
                <strong>Ambiente de teste (sandbox).</strong>
                Use o cartão <code>4000 0000 0000 0010</code>,
                validade futura (ex.: <code>12/2030</code>) e CVV <code>123</code>.
            </div>
        <?php endif; ?>

        <div class="form-field">
            <label for="cc-number-cp">Número do cartão *</label>
            <input type="text" id="cc-number-cp" name="cc_number" required
                   inputmode="numeric" autocomplete="cc-number"
                   maxlength="19" placeholder="0000 0000 0000 0000">
        </div>
        <div class="form-field">
            <label for="cc-holder-cp">Nome do titular (como impresso no cartão) *</label>
            <input type="text" id="cc-holder-cp" name="cc_holder" required
                   autocomplete="cc-name" maxlength="80">
        </div>
        <div class="lay-dialogo-cc-grid-3">
            <div class="form-field">
                <label for="cc-expiry-month-cp">Mês *</label>
                <input type="text" id="cc-expiry-month-cp" name="cc_expiry_month" required
                       inputmode="numeric" autocomplete="cc-exp-month"
                       maxlength="2" placeholder="MM">
            </div>
            <div class="form-field">
                <label for="cc-expiry-year-cp">Ano *</label>
                <input type="text" id="cc-expiry-year-cp" name="cc_expiry_year" required
                       inputmode="numeric" autocomplete="cc-exp-year"
                       maxlength="4" placeholder="AAAA">
            </div>
            <div class="form-field">
                <label for="cc-cvv-cp">CVV *</label>
                <input type="text" id="cc-cvv-cp" name="cc_cvv" required
                       inputmode="numeric" autocomplete="cc-csc"
                       maxlength="4" placeholder="123">
            </div>
        </div>
        <div class="form-field">
            <label for="cc-cpf-cp">CPF do titular *</label>
            <input type="text" id="cc-cpf-cp" name="cc_cpf" required
                   inputmode="numeric" maxlength="14"
                   placeholder="000.000.000-00">
        </div>
        <div class="lay-dialogo-cc-grid-2">
            <div class="form-field">
                <label for="cc-postal-cp">CEP *</label>
                <input type="text" id="cc-postal-cp" name="cc_postal" required
                       inputmode="numeric" maxlength="9" placeholder="00000-000">
            </div>
            <div class="form-field">
                <label for="cc-address-number-cp">Número do endereço *</label>
                <input type="text" id="cc-address-number-cp" name="cc_address_number" required
                       maxlength="10" placeholder="Ex.: 123">
            </div>
        </div>
        <div class="form-field">
            <label for="cc-phone-cp">Telefone *</label>
            <input type="text" id="cc-phone-cp" name="cc_phone" required
                   inputmode="numeric" maxlength="15"
                   placeholder="(71) 99999-9999">
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-voltar-metodo>← Voltar</button>
            <button type="submit" class="btn">Pagar Inscrição</button>
        </div>
    </form>
</dialog>

<script type="application/json" id="cp-combos"><?= json_encode($comboMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php if ($urlParaAbrir !== null): ?>
<script type="application/json" id="cp-url-abrir"><?= json_encode($urlParaAbrir, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>

<?php
$layJsExtra = ['layout_cad_clube_pagamento'];
require_once __DIR__ . '/../lay/rodape.php';
