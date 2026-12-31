<?php
// =========================================================================
// /cad/usuario_agenda.php — Agenda do filiado
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../sys/fn_pagamento.php';
require_once __DIR__ . '/../fin/fn_custa.php';
require_once __DIR__ . '/../evt/fn_evento.php';
require_once __DIR__ . '/../evt/fn_regras.php';

inicia_sessao();
exigir_usuario();

if (eh_visitante()) {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'A Agenda é restrita a filiados. Aguarde a aprovação do seu cadastro.'];
    header('Location: /cad/usuario_index.php', true, 303);
    exit;
}

$idUsuario = usuario_id();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$isSandbox        = (strpos(ASAAS_API_URL, 'sandbox') !== false);
$regularidadeAtiva = tem_regularidade_ativa();

// =========================================================================
// Helpers
// =========================================================================

function _ag_buscarInscricao(int $idUsuario, int $idEvento): ?array
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, status, idPagamento, divisao, classe, sexo
               FROM evt_compet_inscricoes
              WHERE idUsuario = :u AND idEvento = :e
              ORDER BY ID DESC
              LIMIT 1'
        );
        $stmt->execute([':u' => $idUsuario, ':e' => $idEvento]);
        $row = $stmt->fetch();
        if ($row === false) return null;
        return [
            'ID'          => (int) $row['ID'],
            'status'      => (string) ($row['status'] ?? ''),
            'idPagamento' => ($row['idPagamento'] !== null) ? (int) $row['idPagamento'] : null,
            'divisao'     => (string) ($row['divisao'] ?? ''),
            'classe'      => (string) ($row['classe'] ?? ''),
            'sexo'        => (string) ($row['sexo'] ?? ''),
        ];
    } catch (PDOException $e) {
        app_log('[usuario_agenda::_buscarInscricao] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

function _ag_buscarPagamento(int $idPagamento): ?array
{
    if ($idPagamento <= 0) return null;
    try {
        $stmt = db()->prepare(
            'SELECT ID, status, invoiceUrl, valor, dtVencimento, tipo
               FROM sys_pagamento
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $idPagamento]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    } catch (PDOException $e) {
        app_log('[usuario_agenda::_buscarPagamento] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

function _ag_maxParcelas(float $valor): int
{
    if ($valor < 50.00) return 1;
    if ($valor < 90.00) return 2;
    return 6;
}

function _ag_dadosUsuario(int $idUsuario): array
{
    $out = [
        'sexo' => '', 'dtNasc' => '', 'classificacao' => '',
        'projeto' => '', 'acessDiretoria' => 'Não',
        'divBare' => '', 'divComp' => '', 'divRec' => '',
    ];
    try {
        $stmt = db()->prepare(
            'SELECT sexo, dtNasc, classificacao, projeto, acessDiretoria,
                    divBare, divComp, divRec
               FROM cad_usuario
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $idUsuario]);
        $row = $stmt->fetch();
        if ($row !== false) {
            $out = [
                'sexo'           => (string) ($row['sexo'] ?? ''),
                'dtNasc'         => (string) ($row['dtNasc'] ?? ''),
                'classificacao'  => (string) ($row['classificacao'] ?? ''),
                'projeto'        => (string) ($row['projeto'] ?? ''),
                'acessDiretoria' => (string) ($row['acessDiretoria'] ?? 'Não'),
                'divBare'        => (string) ($row['divBare'] ?? ''),
                'divComp'        => (string) ($row['divComp'] ?? ''),
                'divRec'         => (string) ($row['divRec'] ?? ''),
            ];
        }
    } catch (PDOException $e) {
        app_log('[usuario_agenda::_ag_dadosUsuario] ' . $e->getMessage(), 'ERRO');
    }
    return $out;
}

function _ag_idadeNoAno(string $dtNasc): ?int
{
    if (trim($dtNasc) === '') return null;
    $ts = strtotime($dtNasc);
    if ($ts === false) return null;
    return ((int) date('Y')) - ((int) date('Y', $ts));
}

function _ag_divisoesDisponiveis(array $competicao, array $u): array
{
    $habilitadas = regras_divisoesHabilitadas($competicao);
    $disponiveis = [];
    $classif = strtoupper(trim((string) $u['classificacao']));

    foreach (['B', 'C', 'R'] as $d) {
        if (in_array($d, $habilitadas, true)) $disponiveis[] = $d;
    }

    $paraOk = (!empty($competicao['paraAdulto']) || !empty($competicao['parasub21']))
              && in_array($classif, ['ST', 'W2'], true);
    if ($paraOk) {
        foreach (['PB', 'PC', 'PR'] as $d) {
            if (in_array($d, $habilitadas, true)) $disponiveis[] = $d;
        }
    }

    if (!empty($competicao['w1']) && $classif === 'W1') {
        if (in_array('W1', $habilitadas, true)) $disponiveis[] = 'W1';
    }
    if (!empty($competicao['vi']) && $classif === 'VI') {
        if (in_array('VI', $habilitadas, true)) $disponiveis[] = 'VI';
    }
    if (!empty($competicao['ini'])) {
        if (in_array('I', $habilitadas, true)) $disponiveis[] = 'I';
        if ($classif !== '' && $classif !== 'NULL' && in_array('PI', $habilitadas, true)) {
            $disponiveis[] = 'PI';
        }
    }

    return array_values(array_unique($disponiveis));
}

function _ag_classesDisponiveis(array $competicao, array $u): array
{
    $habilitadas = regras_classesHabilitadas($competicao);
    $disponiveis = [];

    if (in_array('', $habilitadas, true)) $disponiveis[] = '';

    $idade = _ag_idadeNoAno((string) ($u['dtNasc'] ?? ''));
    if ($idade === null) return $disponiveis;

    if (!empty($competicao['sub15']) && $idade <= 14) $disponiveis[] = 'S15';
    if (!empty($competicao['sub18']) && $idade <= 17) $disponiveis[] = 'S18';
    if (!empty($competicao['sub21']) && $idade <= 20) $disponiveis[] = 'S21';
    if (!empty($competicao['mais50']) && $idade >= 50) $disponiveis[] = '50';
    if (!empty($competicao['mais65']) && $idade >= 65) $disponiveis[] = '65';

    return array_values(array_unique($disponiveis));
}

function _ag_vagasPorCategoria(array $comp, array $modalidade, array $inscPagas, array $divs, array $classes, string $sexo): array
{
    $map = [];
    foreach ($divs as $d) {
        foreach ($classes as $c) {
            $cat = regras_montarCategoria($d, $c, $sexo);
            if ($cat === '') continue;
            $map[$d . '|' . $c] = regras_vagasRestantesCategoria($cat, $comp, $modalidade, $inscPagas);
        }
    }
    return $map;
}

function _ag_estadoInscricao(int $idUsuario, array $ev, bool $regularidadeAtiva): array
{
    $idEvento      = (int) ($ev['idEvento'] ?? 0);
    $dataIniInsc   = trim((string) ($ev['extra']['dataIniInsc'] ?? ''));
    $dataFimInsc   = trim((string) ($ev['extra']['datafimInsc'] ?? ''));
    $hoje          = date('Y-m-d');

    $inscricao = $idEvento > 0 ? _ag_buscarInscricao($idUsuario, $idEvento) : null;

    if ($inscricao !== null) {
        $st = strtoupper(trim((string) $inscricao['status']));
        if (in_array($st, ['PAGO', 'CONFIRMADO', 'CONFIRMADA', 'CONFIRMED', 'RECEIVED'], true)) {
            return ['acao' => 'confirmado', 'texto' => 'Confirmado', 'inscricao' => $inscricao, 'pagamento' => null];
        }
        if (in_array($st, ['VENCIDO', 'OVERDUE'], true)) {
            return ['acao' => 'vencido', 'texto' => 'Vencido', 'inscricao' => $inscricao, 'pagamento' => null];
        }
        if (in_array($st, ['PENDENTE', 'PENDING'], true)) {
            if (!$regularidadeAtiva) {
                return ['acao' => 'bloqueado', 'texto' => 'Inscrição Bloqueada', 'inscricao' => $inscricao, 'pagamento' => null];
            }
            $pag = $inscricao['idPagamento'] !== null
                ? _ag_buscarPagamento((int) $inscricao['idPagamento']) : null;
            return ['acao' => 'abrir', 'texto' => 'Abrir pagamento', 'inscricao' => $inscricao, 'pagamento' => $pag];
        }
    }

    if (!$regularidadeAtiva) {
        return ['acao' => 'bloqueado', 'texto' => 'Inscrição Bloqueada', 'inscricao' => $inscricao, 'pagamento' => null];
    }
    if ((usuario_acessos()['acessFiliado'] ?? '') !== 'Competidor') {
        return ['acao' => 'bloqueado', 'texto' => 'Somente para Competidor', 'inscricao' => $inscricao, 'pagamento' => null];
    }
    if ($dataIniInsc !== '' && $hoje < $dataIniInsc) {
        return ['acao' => 'em_breve', 'texto' => 'Inscrições em breve', 'inscricao' => $inscricao, 'pagamento' => null];
    }
    if ($dataFimInsc !== '' && $hoje > $dataFimInsc) {
        return ['acao' => 'nada', 'texto' => '', 'inscricao' => $inscricao, 'pagamento' => null];
    }
    return ['acao' => 'inscrever', 'texto' => 'Inscrever-se', 'inscricao' => $inscricao, 'pagamento' => null];
}

function _ag_podeVotarNaVotacao(int $idUsuario, array $votacao): bool
{
    $acesso = strtolower(trim((string) ($votacao['acesso'] ?? 'aberto')));
    if ($acesso === 'aberto' || $acesso === '') return true;
    try {
        $stmt = db()->prepare(
            'SELECT acessFiliado, acessDiretoria, regularidade
               FROM cad_usuario WHERE ID = :id LIMIT 1'
        );
        $stmt->execute([':id' => $idUsuario]);
        $u = $stmt->fetch();
        if ($u === false) return false;
        if ($acesso === 'atleta') {
            $filiado = (string) ($u['acessFiliado'] ?? '');
            $reg     = (string) ($u['regularidade'] ?? '');
            return in_array($filiado, ['Competidor'], true) && $reg === 'Ativo';
        }
        if ($acesso === 'diretoria') {
            $dir = (string) ($u['acessDiretoria'] ?? 'Não');
            return $dir !== '' && $dir !== 'Não';
        }
    } catch (PDOException $e) {
        app_log('[usuario_agenda::_ag_podeVotarNaVotacao] ' . $e->getMessage(), 'ERRO');
    }
    return false;
}

function _ag_statusVotacao(int $idUsuario, int $idEvento): array
{
    $pode = false; $jaVotou = false;
    try {
        $stmt = db()->prepare('SELECT ID, acesso FROM evt_votacao WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $idEvento]);
        $vot = $stmt->fetch();
        if ($vot !== false) $pode = _ag_podeVotarNaVotacao($idUsuario, $vot);

        $stmt2 = db()->prepare(
            'SELECT 1 FROM evt_votacao_registro WHERE idUsuario = :u AND idEvento = :e LIMIT 1'
        );
        $stmt2->execute([':u' => $idUsuario, ':e' => $idEvento]);
        $jaVotou = ($stmt2->fetch() !== false);
    } catch (PDOException $e) {
        app_log('[usuario_agenda::_ag_statusVotacao] ' . $e->getMessage(), 'ERRO');
    }
    return ['pode' => $pode, 'jaVotou' => $jaVotou];
}

function _ag_inscricoesPagasDoEvento(int $idEvento): array
{
    try {
        $stmt = db()->prepare(
            "SELECT i.ID, i.divisao, i.classe, i.sexo, i.idPagamento,
                    p.dtFechado
               FROM evt_compet_inscricoes i
               LEFT JOIN sys_pagamento p ON p.ID = i.idPagamento
              WHERE i.idEvento = :e
                AND UPPER(i.status) = 'PAGO'
              ORDER BY COALESCE(p.dtFechado, '9999-12-31 23:59:59') ASC,
                       i.ID ASC"
        );
        $stmt->execute([':e' => $idEvento]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[usuario_agenda::_ag_inscricoesPagasDoEvento] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}

/**
 * Sincroniza o status das inscrições PENDENTES do usuário com o ASAAS
 * para eventos em aberto. Se virar PAGO, atualiza evt_compet_inscricoes
 * e recalcula qtdVagas.
 */
function _ag_sincronizarPagamentosEmAberto(int $idUsuario): void
{
    try {
        $hoje = date('Y-m-d');
        $stmt = db()->prepare(
            "SELECT DISTINCT i.idEvento
               FROM evt_compet_inscricoes i
               JOIN evt_competicao c ON c.ID = i.idEvento
              WHERE i.idUsuario = :u
                AND UPPER(i.status) = 'PENDENTE'
                AND (c.datafimInsc IS NULL OR c.datafimInsc >= :hoje1)
                AND (c.dtFim IS NULL OR c.dtFim >= :hoje2)"
        );
        $stmt->execute([':u' => $idUsuario, ':hoje1' => $hoje, ':hoje2' => $hoje]);
        $eventos = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($eventos as $idEvento) {
            $stmt2 = db()->prepare(
                "SELECT i.ID, i.idPagamento, p.idCobrancaAsaas
                   FROM evt_compet_inscricoes i
                   LEFT JOIN sys_pagamento p ON p.ID = i.idPagamento
                  WHERE i.idEvento = :e AND i.idUsuario = :u
                    AND UPPER(i.status) = 'PENDENTE'"
            );
            $stmt2->execute([':e' => $idEvento, ':u' => $idUsuario]);
            $pendentes = $stmt2->fetchAll();

            $mudou = false;
            foreach ($pendentes as $insc) {
                if (empty($insc['idCobrancaAsaas'])) continue;
                $r = consultaStatusCobranca((string) $insc['idCobrancaAsaas']);
                if (!$r['ok']) continue;
                $novoStatus = strtoupper((string) ($r['body']['status'] ?? ''));

                if (in_array($novoStatus, ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH'], true)) {
                    atualizaCompetInscricao((int) $insc['ID'], ['status' => 'Pago']);
                    $mudou = true;
                } elseif ($novoStatus === 'OVERDUE') {
                    atualizaCompetInscricao((int) $insc['ID'], ['status' => 'Vencido']);
                    $mudou = true;
                } elseif (in_array($novoStatus, ['DELETED', 'REFUNDED'], true)) {
                    atualizaCompetInscricao((int) $insc['ID'], ['status' => 'Cancelado']);
                    $mudou = true;
                }
            }

            if ($mudou) {
                $inscPagas = _ag_inscricoesPagasDoEvento((int) $idEvento);
                regras_atualizarQtdVagas((int) $idEvento, $inscPagas);
            }
        }
    } catch (PDOException $e) {
        app_log('[usuario_agenda::_ag_sincronizarPagamentosEmAberto] ' . $e->getMessage(), 'ERRO');
    }
}

// =========================================================================
// POST — criar inscrição
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /cad/usuario_agenda.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'confirmar_inscricao') {
        if (!tem_regularidade_ativa()) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Sua regularidade financeira não está ativa. Regularize antes de se inscrever.'];
            header('Location: /cad/usuario_agenda.php', true, 303);
            exit;
        }

        if ((usuario_acessos()['acessFiliado'] ?? '') !== 'Competidor') {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Somente filiados com anuidade de Competidor podem se inscrever em competições.'];
            header('Location: /cad/usuario_agenda.php', true, 303);
            exit;
        }

        $idEvento    = (int) ($_POST['id_evento'] ?? 0);
        $billingType = strtoupper(trim((string) ($_POST['billing_type'] ?? '')));
        $divisao     = strtoupper(trim((string) ($_POST['divisao'] ?? '')));
        $classe      = strtoupper(trim((string) ($_POST['classe'] ?? '')));
        $sexo        = strtoupper(trim((string) ($_POST['sexo'] ?? '')));

        if ($idEvento <= 0) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Evento inválido.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }
        if (!in_array($billingType, ['PIX', 'BOLETO', 'CREDIT_CARD'], true)) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Forma de pagamento inválida.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }
        if ($divisao === '' || !in_array($divisao, array_keys(REGRAS_DIVISOES), true)) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Divisão inválida.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }
        if ($classe !== '' && !in_array($classe, ['S15', 'S18', 'S21', '50', '65'], true)) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Classe inválida.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }
        if (!in_array($sexo, ['F', 'M'], true)) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sexo inválido.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        $cpfCheck = validarCpfUsuario((int) $idUsuario);
        if (!$cpfCheck['ok']) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'CPF inválido: ' . ($cpfCheck['erro'] ?? 'erro') . ' Atualize no perfil antes de se inscrever.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        $comp = getCompeticao($idEvento);
        if ($comp === false) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Competição não encontrada.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        if (!regras_podeSelecionarCategoria($comp, $divisao, $classe, $sexo)) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Categoria não permitida nesta competição.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        $hoje = date('Y-m-d');
        if (!empty($comp['dataIniInsc']) && $hoje < $comp['dataIniInsc']) { $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'As inscrições para este evento ainda não começaram.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }
        if (!empty($comp['datafimInsc']) && $hoje > $comp['datafimInsc']) { $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'O prazo de inscrição para este evento já encerrou.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        $inscExistente = _ag_buscarInscricao((int) $idUsuario, $idEvento);
        if ($inscExistente !== null) {
            $st = strtoupper(trim((string) $inscExistente['status']));
            if (in_array($st, ['PAGO', 'CONFIRMADO', 'CONFIRMADA', 'CONFIRMED', 'RECEIVED'], true)) {
                $_SESSION['flash'] = ['tipo' => 'info', 'texto' => 'Você já está inscrito e com pagamento confirmado.']; header('Location: /cad/usuario_agenda.php', true, 303); exit;
            }
            if (in_array($st, ['PENDENTE', 'PENDING'], true)) {
                $_SESSION['flash'] = ['tipo' => 'info', 'texto' => 'Você já tem uma inscrição pendente. Abra o pagamento para concluir.']; header('Location: /cad/usuario_agenda.php', true, 303); exit;
            }
        }

        $idMod = $comp['idModalidade'] ?? null;
        $modalidade = [];
        if ($idMod !== null && (int) $idMod > 0) {
            $mod = getCompetModalidade((int) $idMod);
            if ($mod !== false) $modalidade = $mod;
        }
        $inscPagas = _ag_inscricoesPagasDoEvento($idEvento);
        $categoria = regras_montarCategoria($divisao, $classe, $sexo);

        if (!regras_podeSeInscrever($categoria, $comp, $modalidade, $inscPagas)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => "Infelizmente não há mais vagas para a categoria $categoria."];
            header('Location: /cad/usuario_agenda.php', true, 303);
            exit;
        }

        $idItem = ($comp['idItem'] !== null) ? (int) $comp['idItem'] : 0;
        if ($idItem <= 0) { $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Este evento não tem taxa configurada. Contate a administração.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }
        $custa = getCusta($idItem);
        if ($custa === false) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Item de custa do evento não existe mais. Contate a administração.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        $aVista = in_array($billingType, ['PIX', 'BOLETO'], true);
        $calc = calcularTaxaParaUsuario($idItem, (int) $idUsuario, $aVista);
        if (!$calc['ok']) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao calcular valor: ' . ($calc['erro'] ?? 'erro')]; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        $valor = $calc['valor_final'];
        if ($valor <= 0) { $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Valor zerado após descontos (isenção total). Contate a administração.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        $cardData = null;
        if ($billingType === 'CREDIT_CARD') {
            $stmtU = db()->prepare('SELECT nome, email FROM cad_usuario WHERE ID = :id LIMIT 1');
            $stmtU->execute([':id' => $idUsuario]);
            $uRow = $stmtU->fetch();
            if ($uRow === false || empty($uRow['email'])) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Usuário sem email cadastrado. Atualize o perfil.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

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

            if (!empty($erros)) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Cartão: ' . implode(' ', $erros)]; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

            $parcelas    = (int) ($_POST['installments'] ?? 1);
            $maxParcelas = _ag_maxParcelas($valor);
            if ($parcelas < 1 || $parcelas > $maxParcelas) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Parcelas inválidas (mínimo 1x, máximo {$maxParcelas}x para R$ " . number_format($valor, 2, ',', '.') . ")."]; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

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
                    'email'         => (string) $uRow['email'],
                    'cpfCnpj'       => $cpfTit['cpf'],
                    'postalCode'    => $postal,
                    'addressNumber' => $addrNum,
                    'phone'         => $phone,
                ],
                'installmentCount' => $parcelas,
            ];
        }

        $nomeComp = trim((string) ($comp['nomeComp'] ?? ''));
        if ($nomeComp === '') $nomeComp = 'Competição #' . $idEvento;
        $descricao = 'Inscrição - ' . $nomeComp . ' - ' . $categoria . ' - R$ ' . number_format($valor, 2, ',', '.');
        if ($calc['desconto_pct'] > 0) $descricao .= " (desconto {$calc['desconto_pct']}%)";

        $r = criarCobrancaAsaas((int) $idUsuario, $valor, 'evento', $descricao, $billingType, $cardData);
        if (!$r['ok']) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao gerar cobrança: ' . ($r['erro'] ?? 'erro desconhecido')]; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        $idPagLocal  = (int) $r['id'];
        $statusAsaas = strtoupper((string) ($r['pagamento']['status'] ?? 'PENDING'));

        if (in_array($statusAsaas, ['DECLINED', 'DECLINED_BY_ISSUER'], true)) { $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Cartão recusado pelo emissor. Tente novamente.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        $statusInscricao = in_array($statusAsaas, ['CONFIRMED', 'RECEIVED', 'RECEIVED_IN_CASH'], true) ? 'Pago' : 'Pendente';

        $idInsc = gravaCompetInscricao([
            'idEvento'    => $idEvento,
            'idUsuario'   => (int) $idUsuario,
            'idPagamento' => $idPagLocal,
            'sessao'      => null,
            'idClube'     => null,
            'sexo'        => $sexo !== '' ? $sexo : null,
            'divisao'     => $divisao !== '' ? $divisao : null,
            'classe'      => $classe !== '' ? $classe : null,
            'status'      => $statusInscricao,
        ]);

        if ($idInsc === false) { $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Cobrança criada (ID ' . $idPagLocal . '), mas falhou gravar a inscrição. Contate a administração.']; header('Location: /cad/usuario_agenda.php', true, 303); exit; }

        @gravaLog((int) $idUsuario, null, 'INSC_NEW', "Inscrição criada ID $idInsc (evento $idEvento, pagamento $idPagLocal, categoria $categoria)");

        // Se a inscrição já nasceu PAGA (cartão confirmado), recalcula qtdVagas
        if ($statusInscricao === 'Pago') {
            $inscPagasAtual = _ag_inscricoesPagasDoEvento($idEvento);
            regras_atualizarQtdVagas($idEvento, $inscPagasAtual);
        }

        $temInvoiceUrl = !empty($r['invoiceUrl']);
        $msg = 'Inscrição criada (R$ ' . number_format($valor, 2, ',', '.') . ').';
        if ($temInvoiceUrl) $msg .= ' A página de pagamento foi aberta em nova aba.';
        else $msg .= ' Pagamento processado (' . $statusInscricao . ').';
        $_SESSION['flash'] = ['tipo' => 'success', 'texto' => $msg];

        $redirect = '/cad/usuario_agenda.php' . ($temInvoiceUrl ? '?open=' . (int) $idPagLocal : '');
        header('Location: ' . $redirect, true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /cad/usuario_agenda.php', true, 303);
    exit;
}

// =========================================================================
// GET — sincroniza pagamentos + seletor de ano / tipo + ?open
// =========================================================================
_ag_sincronizarPagamentosEmAberto((int) $idUsuario);

$urlParaAbrir = null;
if (!empty($_GET['open']) && ctype_digit((string) $_GET['open'])) {
    $pagAbrir = _ag_buscarPagamento((int) $_GET['open']);
    if ($pagAbrir !== null && !empty($pagAbrir['invoiceUrl'])) {
        $stmtChk = db()->prepare('SELECT idUsuario FROM sys_pagamento WHERE ID = :id LIMIT 1');
        $stmtChk->execute([':id' => (int) $_GET['open']]);
        $chk = $stmtChk->fetch();
        if ($chk !== false && (int) ($chk['idUsuario'] ?? 0) === (int) $idUsuario) {
            $urlParaAbrir = (string) $pagAbrir['invoiceUrl'];
        }
    }
}

$anoAtual = (int) date('Y');
$anoParam = $_GET['ano'] ?? '';
if (ctype_digit((string) $anoParam) && (int) $anoParam >= 2000 && (int) $anoParam <= 2100) {
    $anoSel = (int) $anoParam;
} else {
    $anoSel = $anoAtual;
}

$tipoFiltro = $_GET['tipo'] ?? 'todos';
if ($tipoFiltro !== 'todos' && !isset(EVT_TIPOS[$tipoFiltro])) {
    $tipoFiltro = 'todos';
}

$anos    = anosAgendaDisponiveis();
$eventos = listaAgendaPorAno($anoSel, $tipoFiltro === 'todos' ? null : $tipoFiltro);

$porMes = [];
if (is_array($eventos)) {
    foreach ($eventos as $ev) {
        if (empty($ev['dtIni'])) continue;
        $ts = strtotime($ev['dtIni']);
        if ($ts === false) continue;
        if ((int) date('Y', $ts) !== $anoSel) continue;
        $m = (int) date('n', $ts);
        if (!isset($porMes[$m])) $porMes[$m] = [];
        $porMes[$m][] = $ev;
    }
}
ksort($porMes);

$meses = [
    1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
    5 => 'Maio',    6 => 'Junho',     7 => 'Julho', 8 => 'Agosto',
    9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
];

$cpfCheck = validarCpfUsuario((int) $idUsuario);
$cpfOk    = (bool) $cpfCheck['ok'];

$dadosU = _ag_dadosUsuario((int) $idUsuario);

$estadoInscricao = [];
if (is_array($eventos)) {
    foreach ($eventos as $ev) {
        if ($ev['tipo'] === 'competicao') {
            $estadoInscricao[(int) $ev['idEvento']] = _ag_estadoInscricao((int) $idUsuario, $ev, $regularidadeAtiva);
        }
    }
}

$votosRegistrados = [];
$podeVotarEvento  = [];
if (is_array($eventos)) {
    foreach ($eventos as $ev) {
        if ($ev['tipo'] === 'votacao') {
            $st = _ag_statusVotacao((int) $idUsuario, (int) $ev['idEvento']);
            $votosRegistrados[(int) $ev['idEvento']] = $st['jaVotou'];
            $podeVotarEvento[(int) $ev['idEvento']]  = $st['pode'];
        }
    }
}

$modalidadesMap = [];
if (is_array($eventos)) {
    $temCompeticao = false;
    foreach ($eventos as $ev) {
        if ($ev['tipo'] === 'competicao' && !empty($ev['extra']['idModalidade'])) {
            $temCompeticao = true; break;
        }
    }
    if ($temCompeticao) {
        $comboMod = listaCompetModalidadesParaCombo();
        foreach ($comboMod as $m) {
            $modalidadesMap[(int) $m['ID']] = [
                'nome' => (string) $m['nome'],
                'tipo' => (string) $m['tipo'],
            ];
        }
    }
}

$vagasRestantesEvento = [];
$compInfoDialog = [];
$itensEvento = [];

if (is_array($eventos)) {
    foreach ($eventos as $ev) {
        if ($ev['tipo'] !== 'competicao') continue;
        $idEvento = (int) $ev['idEvento'];
        $comp = getCompeticao($idEvento);
        if ($comp === false) continue;

        $idMod = $comp['idModalidade'] ?? null;
        $modalidade = [];
        if ($idMod !== null && (int) $idMod > 0) {
            $mod = getCompetModalidade((int) $idMod);
            if ($mod !== false) $modalidade = $mod;
        }

        $inscPagas = _ag_inscricoesPagasDoEvento($idEvento);
        $vagasRest = empty($inscPagas)
            ? regras_vagasBase($comp)
            : regras_vagasRestantesTotal($comp, $modalidade, $inscPagas);

        $vagasRestantesEvento[$idEvento] = $vagasRest;

        $est = $estadoInscricao[$idEvento] ?? null;
        if ($est !== null && $est['acao'] === 'inscrever') {
            $divs = _ag_divisoesDisponiveis($comp, $dadosU);
            $classes = _ag_classesDisponiveis($comp, $dadosU);
            $sexoU = $dadosU['sexo'];

            $vagasPorCat = _ag_vagasPorCategoria($comp, $modalidade, $inscPagas, $divs, $classes, $sexoU);

            $compInfoDialog[$idEvento] = [
                'vagasRestantes'    => $vagasRest,
                'divisoes'          => $divs,
                'classes'           => $classes,
                'sexo'              => $sexoU,
                'modalidade'        => $modalidade,
                'vagasPorCategoria' => $vagasPorCat,
            ];

            $idItem = (int) ($comp['idItem'] ?? 0);
            if ($idItem > 0) {
                $custa = getCusta($idItem);
                if ($custa !== false) {
                    $sem = calcularTaxaParaUsuario($idItem, (int) $idUsuario, false);
                    $com = calcularTaxaParaUsuario($idItem, (int) $idUsuario, true);
                    if ($sem['ok']) {
                        $itensEvento[$idEvento] = [
                            'idItem'          => $idItem,
                            'nome'            => (string) ($custa['item'] ?? ''),
                            'base'            => $sem['base'],
                            'pct_sem_vista'   => $sem['desconto_pct'],
                            'pct_com_vista'   => $com['ok'] ? $com['desconto_pct'] : $sem['desconto_pct'],
                            'valor_sem_vista' => $sem['valor_final'],
                            'valor_com_vista' => $com['ok'] ? $com['valor_final'] : $sem['valor_final'],
                            'nomeComp'        => (string) ($ev['titulo'] ?? ''),
                        ];
                    }
                }
            }
        }
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Agenda — FBAF';
$activeNav = 'inicio';
$layCssExtra = ['layout_cad'];
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<?php if (!$regularidadeAtiva): ?>
    <div class="alert alert-warning" role="alert">
        <strong>Sua regularidade financeira não está ativa.</strong>
        Você pode visualizar a agenda e as atas já publicadas, mas não pode se inscrever em competições.
        <a href="/cad/usuario_pagamento.php">Regularizar</a>
    </div>
<?php endif; ?>

<section class="card">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Agenda</h1>
            <p class="muted c-page-header__subtitle">
                Eventos de <strong><?= (int) $anoSel ?></strong>. Passe o mouse sobre a data para ver a nota do evento.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm" title="Voltar à área do filiado">← Voltar</a>
        </div>
    </header>

    <form method="get" action="/cad/usuario_agenda.php" class="ag-filtros u-mt-14">
        <div class="form-field">
            <label for="f-ano">Ano</label>
            <select id="f-ano" name="ano" data-auto-submit>
                <?php foreach ($anos as $a): ?>
                    <option value="<?= (int) $a ?>" <?= ((int) $a === $anoSel) ? 'selected' : '' ?>><?= (int) $a ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-field">
            <label for="f-tipo">Tipo</label>
            <select id="f-tipo" name="tipo" data-auto-submit>
                <option value="todos" <?= $tipoFiltro === 'todos' ? 'selected' : '' ?>>Todos</option>
                <?php foreach (EVT_TIPOS as $k => $v): ?>
                    <option value="<?= htmlspecialchars($k, ENT_QUOTES, 'UTF-8') ?>" <?= $tipoFiltro === $k ? 'selected' : '' ?>><?= htmlspecialchars($v, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <noscript><button type="submit" class="btn btn-sm">Filtrar</button></noscript>
            <a href="/cad/usuario_agenda.php" class="btn btn-secondary btn-sm">Limpar</a>
        </div>
    </form>
</section>

<?php if ($eventos === false): ?>
    <section class="card"><div class="alert alert-danger">Erro ao carregar a agenda. Verifique /log/app.log.</div></section>
<?php elseif (empty($porMes)): ?>
    <section class="card"><p class="muted">Nenhum evento em <?= (int) $anoSel ?><?= $tipoFiltro !== 'todos' ? ' do tipo "' . htmlspecialchars(EVT_TIPOS[$tipoFiltro], ENT_QUOTES, 'UTF-8') . '"' : '' ?>.</p></section>
<?php else: ?>
    <?php foreach ($porMes as $mesNum => $eventosDoMes): ?>
        <section class="card">
            <h2 class="lay-secao-titulo"><?= htmlspecialchars($meses[$mesNum], ENT_QUOTES, 'UTF-8') ?> <?= (int) $anoSel ?></h2>
            <?php foreach ($eventosDoMes as $ev):
                $nota = trim((string) $ev['nota']);
                $dateLabel = evt_date_badge($ev['dtIni'], $ev['dtFim']);
                $tipo = (string) $ev['tipo'];
                $descCurta = $ev['descricao'];
                $descLinhas = preg_split('/\r?\n/', trim($descCurta));
                $descShow   = implode("\n", array_slice($descLinhas, 0, 3));
                if (mb_strlen($descShow) > 280) $descShow = mb_substr($descShow, 0, 280) . '…';
                $idEvento = (int) $ev['idEvento'];
                $estado = ($tipo === 'competicao' && isset($estadoInscricao[$idEvento])) ? $estadoInscricao[$idEvento] : null;
                $votacaoJaVotou = ($tipo === 'votacao' && isset($votosRegistrados[$idEvento])) ? $votosRegistrados[$idEvento] : false;
                $idMod = ($tipo === 'competicao' && !empty($ev['extra']['idModalidade'])) ? (int) $ev['extra']['idModalidade'] : null;
                $modNome = ''; $modTipo = '';
                if ($idMod !== null && isset($modalidadesMap[$idMod])) { $modNome = $modalidadesMap[$idMod]['nome']; $modTipo = $modalidadesMap[$idMod]['tipo']; }
                $vagasRest = $vagasRestantesEvento[$idEvento] ?? null;
                $ehIni = ((int) ($ev['extra']['ini'] ?? 0)) === 1;
            ?>
                <div class="ag-item">
                    <div class="ag-date" <?php if ($nota !== ''): ?>title="<?= htmlspecialchars($nota, ENT_QUOTES, 'UTF-8') ?>"<?php endif; ?>><?= htmlspecialchars($dateLabel, ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="ag-body">
                        <div class="ag-head">
                            <span class="lay-badge lay-badge-<?= htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $ev['tipoLabel'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="ag-title"><?= htmlspecialchars((string) $ev['titulo'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <?php if ($tipo === 'competicao'):
                            $temMod = ($modNome !== '');
                            $temInsc = (!empty($ev['extra']['dataIniInsc']) || !empty($ev['extra']['datafimInsc']));
                        ?>
                            <?php if ($temMod || $temInsc): ?>
                                <div class="ag-meta">
                                    <?php if ($temMod): ?>
                                        Modalidade: <?= htmlspecialchars($modNome, ENT_QUOTES, 'UTF-8') ?>
                                        <?php if ($modTipo !== ''): ?><span class="ag-mod-tipo"><?= htmlspecialchars($modTipo, ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($temInsc): ?>
                                        <?php if ($temMod) echo ' · '; ?>
                                        Inscrições: <?= !empty($ev['extra']['dataIniInsc']) ? date('d/m/Y', strtotime($ev['extra']['dataIniInsc'])) : '—' ?> a <?= !empty($ev['extra']['datafimInsc']) ? date('d/m/Y', strtotime($ev['extra']['datafimInsc'])) : '—' ?>
                                    <?php endif; ?>
                                    <br><?= $ehIni ? 'Possui Categoria Iniciante' : 'Não possui Categoria Iniciante' ?>
                                </div>
                            <?php endif; ?>
                        <?php elseif ($tipo === 'curso' && (!empty($ev['extra']['dataIniInsc']) || !empty($ev['extra']['datafimInsc']))): ?>
                            <div class="ag-meta">Inscrições: <?= !empty($ev['extra']['dataIniInsc']) ? date('d/m/Y', strtotime($ev['extra']['dataIniInsc'])) : '—' ?> a <?= !empty($ev['extra']['datafimInsc']) ? date('d/m/Y', strtotime($ev['extra']['datafimInsc'])) : '—' ?></div>
                        <?php endif; ?>
                        <?php if ($descShow !== ''): ?><div class="ag-desc"><?= nl2br(htmlspecialchars($descShow, ENT_QUOTES, 'UTF-8')) ?></div><?php endif; ?>
                        <?php if (!empty($ev['link'])): ?><a class="ag-link" href="<?= htmlspecialchars((string) $ev['link'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">🔗 Mais informações</a><?php endif; ?>
                        <?php if ($tipo === 'votacao'): ?>
                            <div class="ag-insc-wrap">
                                <?php if (isset($podeVotarEvento[$idEvento]) && !$podeVotarEvento[$idEvento]): ?>
                                    <span class="ag-insc-btn bloqueado" title="Você não tem permissão para votar nesta votação">🔒 Voto não permitido</span>
                                <?php elseif ($votacaoJaVotou): ?>
                                    <span class="ag-voto-registrado">✓ Voto Registrado</span>
                                <?php else: ?>
                                    <a href="/evt/votacao.php?idEvento=<?= $idEvento ?>" class="ag-voto-btn">🗳️ Votar</a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($estado !== null && $estado['acao'] !== 'nada'): ?>
                            <div class="ag-insc-wrap">
                                <?php if ($estado['acao'] === 'inscrever'):
                                    $semVagas = ($vagasRest !== null && (int) $vagasRest <= 0);
                                    $temDialog = isset($compInfoDialog[$idEvento]);
                                ?>
                                    <?php if ($semVagas): ?>
                                        <button type="button" class="ag-insc-btn inscrever disabled" disabled title="Sem vagas restantes">📝 Inscrever-se</button>
                                        <span class="ag-insc-texto u-ml-6">Sem vagas restantes</span>
                                    <?php elseif ($temDialog): ?>
                                        <button type="button" class="ag-insc-btn inscrever"
                                                data-abrir-inscricao
                                                data-evento-id="<?= (int) $idEvento ?>">📝 Inscrever-se</button>
                                    <?php else: ?>
                                        <span class="ag-insc-texto">Inscrição indisponível (item de custa não configurado)</span>
                                    <?php endif; ?>
                                <?php elseif ($estado['acao'] === 'abrir'): ?>
                                    <?php if (!empty($estado['pagamento']['invoiceUrl'])): ?>
                                        <a href="<?= htmlspecialchars((string) $estado['pagamento']['invoiceUrl'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" class="ag-insc-btn abrir">🔗 Abrir pagamento</a>
                                    <?php else: ?>
                                        <span class="ag-insc-texto">Inscrição pendente — abra a página de pagamentos</span>
                                    <?php endif; ?>
                                <?php elseif ($estado['acao'] === 'confirmado'): ?>
                                    <span class="ag-insc-btn confirmado">✓ Confirmado</span>
                                <?php elseif ($estado['acao'] === 'vencido'): ?>
                                    <span class="ag-insc-btn vencido">⚠ Vencido</span>
                                <?php elseif ($estado['acao'] === 'bloqueado'): ?>
                                    <span class="ag-insc-btn bloqueado" title="É preciso anuidade de Competidor em dia para se inscrever">🔒 <?= htmlspecialchars((string) $estado['texto'], ENT_QUOTES, 'UTF-8') ?></span>
                                <?php elseif ($estado['acao'] === 'em_breve'): ?>
                                    <span class="ag-insc-texto">Inscrições em breve</span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>

<!-- ============================ DIÁLOGO 1: CATEGORIA ============================ -->
<dialog id="dialog-categoria" class="lay-dialogo lay-dialogo--sm">
    <form method="post" id="form-categoria">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_inscricao">
        <input type="hidden" name="id_evento" id="cat-id-evento" value="">
        <h2 id="cat-titulo">Selecionar Categoria</h2>
        <div class="form-field">
            <label for="cat-divisao">Divisão *</label>
            <select id="cat-divisao" name="divisao" required><option value="">— Selecione —</option></select>
        </div>
        <div class="form-field">
            <label for="cat-classe">Classe de idade *</label>
            <select id="cat-classe" name="classe" required><option value="">— Selecione —</option></select>
        </div>
        <div class="form-field">
            <label>Sexo (do cadastro)</label>
            <input type="text" id="cat-sexo-display" readonly class="ag-input-readonly">
            <input type="hidden" name="sexo" id="cat-sexo" value="">
        </div>
        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-categoria">Cancelar</button>
            <button type="button" class="btn" id="cat-btn-prosseguir" data-prosseguir-categoria disabled>Prosseguir para Pagamento →</button>
        </div>
    </form>
</dialog>

<!-- ============================ DIÁLOGO 2: PAGAMENTO ============================ -->
<dialog id="dialog-inscricao" class="lay-dialogo">
    <form method="post" id="form-inscricao">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_inscricao">
        <input type="hidden" name="id_evento" id="insc-id-evento" value="">
        <input type="hidden" name="divisao" id="insc-divisao" value="">
        <input type="hidden" name="classe" id="insc-classe" value="">
        <input type="hidden" name="sexo" id="insc-sexo" value="">
        <h2 id="insc-titulo">Inscrição</h2>
        <div id="insc-vagas-box" class="lay-dialogo-aviso ok u-hidden">
            Vagas restantes para esta categoria: <strong id="insc-vagas-num">—</strong>
        </div>
        <div class="lay-dialogo-valor-box" id="insc-valor-box">
            <div class="lay-dialogo-valor-linha"><span id="insc-item-nome">—</span><span id="insc-val-base">—</span></div>
            <div class="lay-dialogo-valor-linha"><span>Desconto</span><span id="insc-val-pct">—</span></div>
            <div class="lay-dialogo-valor-linha lay-dialogo-valor-final"><span>Valor com Desconto</span><span id="insc-val-final">—</span></div>
        </div>
        <div class="form-field u-mt-14">
            <label>Forma de pagamento *</label>
            <div class="lay-dialogo-metodo-grid">
                <label class="lay-dialogo-metodo-card" id="insc-met-pix"><input type="radio" name="billing_type" value="PIX" checked><span class="icone" aria-hidden="true">🟢</span>PIX</label>
                <label class="lay-dialogo-metodo-card" id="insc-met-boleto"><input type="radio" name="billing_type" value="BOLETO"><span class="icone" aria-hidden="true">📄</span>Boleto</label>
                <label class="lay-dialogo-metodo-card" id="insc-met-cartao"><input type="radio" name="billing_type" value="CREDIT_CARD"><span class="icone" aria-hidden="true">💳</span>Cartão</label>
            </div>
        </div>
        <div class="form-field u-hidden" id="insc-parcelas-wrap">
            <label for="insc-installments">Parcelamento *</label>
            <select id="insc-installments" name="installments"><option value="1">1x (à vista)</option></select>
            <p class="c-hint">Máximo conforme o valor.</p>
        </div>
        <div id="insc-erro-vaga" class="lay-dialogo-aviso err u-hidden u-mt-12">
            Infelizmente não há mais vagas para a categoria <strong id="insc-erro-cat">—</strong>.
        </div>
        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-voltar-categoria>← Voltar</button>
            <button type="submit" class="btn" id="insc-btn-finalizar">Finalizar Inscrição</button>
        </div>
    </form>
</dialog>

<!-- ============================ DIÁLOGO 3: CARTÃO ============================ -->
<dialog id="dialog-insc-cartao" class="lay-dialogo">
    <form method="post" id="form-insc-cartao" autocomplete="off" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_inscricao">
        <input type="hidden" name="billing_type" value="CREDIT_CARD">
        <input type="hidden" name="id_evento" id="card-insc-id-evento" value="">
        <input type="hidden" name="divisao" id="card-insc-divisao" value="">
        <input type="hidden" name="classe" id="card-insc-classe" value="">
        <input type="hidden" name="sexo" id="card-insc-sexo" value="">
        <input type="hidden" name="installments" id="card-insc-installments" value="1">
        <h2 id="card-insc-titulo">Cartão — Inscrição</h2>
        <p class="c-info-box"><span id="card-insc-info">—</span></p>
        <p class="muted c-hint c-hint--md">Os dados do cartão são enviados diretamente ao Asaas e <strong>não são armazenados</strong> em nosso sistema.</p>
        <?php if ($isSandbox): ?>
            <div class="lay-dialogo-cc-aviso"><strong>Ambiente de teste (sandbox).</strong> Use o cartão <code>4000 0000 0000 0010</code>, validade futura (ex.: <code>12/2030</code>) e CVV <code>123</code>.</div>
        <?php endif; ?>
        <div class="form-field"><label for="cc-number-insc">Número do cartão *</label><input type="text" id="cc-number-insc" name="cc_number" required inputmode="numeric" autocomplete="cc-number" maxlength="19" placeholder="0000 0000 0000 0000"></div>
        <div class="form-field"><label for="cc-holder-insc">Nome do titular (como impresso no cartão) *</label><input type="text" id="cc-holder-insc" name="cc_holder" required autocomplete="cc-name" maxlength="80"></div>
        <div class="lay-dialogo-cc-grid-3">
            <div class="form-field"><label for="cc-expiry-month-insc">Mês *</label><input type="text" id="cc-expiry-month-insc" name="cc_expiry_month" required inputmode="numeric" autocomplete="cc-exp-month" maxlength="2" placeholder="MM"></div>
            <div class="form-field"><label for="cc-expiry-year-insc">Ano *</label><input type="text" id="cc-expiry-year-insc" name="cc_expiry_year" required inputmode="numeric" autocomplete="cc-exp-year" maxlength="4" placeholder="AAAA"></div>
            <div class="form-field"><label for="cc-cvv-insc">CVV *</label><input type="text" id="cc-cvv-insc" name="cc_cvv" required inputmode="numeric" autocomplete="cc-csc" maxlength="4" placeholder="123"></div>
        </div>
        <div class="form-field"><label for="cc-cpf-insc">CPF do titular *</label><input type="text" id="cc-cpf-insc" name="cc_cpf" required inputmode="numeric" maxlength="14" placeholder="000.000.000-00" value="<?= $cpfOk ? htmlspecialchars((string) ($cpfCheck['cpf'] ?? ''), ENT_QUOTES, 'UTF-8') : '' ?>"></div>
        <div class="lay-dialogo-cc-grid-2">
            <div class="form-field"><label for="cc-postal-insc">CEP *</label><input type="text" id="cc-postal-insc" name="cc_postal" required inputmode="numeric" maxlength="9" placeholder="00000-000"></div>
            <div class="form-field"><label for="cc-address-number-insc">Número do endereço *</label><input type="text" id="cc-address-number-insc" name="cc_address_number" required maxlength="10" placeholder="Ex.: 123"></div>
        </div>
        <div class="form-field"><label for="cc-phone-insc">Telefone *</label><input type="text" id="cc-phone-insc" name="cc_phone" required inputmode="numeric" maxlength="15" placeholder="(71) 99999-9999"></div>
        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-voltar-inscricao>← Voltar</button>
            <button type="submit" class="btn">Pagar Inscrição</button>
        </div>
    </form>
</dialog>

<!-- ==== JSON blobs para o JS ==== -->
<script type="application/json" id="ag-itens"><?= json_encode($itensEvento, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?></script>
<script type="application/json" id="ag-comp-info"><?= json_encode($compInfoDialog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?></script>
<script type="application/json" id="ag-div-texto"><?= json_encode(REGRAS_DIVISOES, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?></script>
<script type="application/json" id="ag-cls-texto"><?= json_encode(REGRAS_CLASSES, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?></script>
<script type="application/json" id="ag-sexo-texto"><?= json_encode(REGRAS_SEXOS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?></script>
<?php if ($urlParaAbrir !== null): ?>
<script type="application/json" id="ag-url-abrir"><?= json_encode($urlParaAbrir, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>

<?php
$layJsExtra = ['layout_cad_usuario_agenda'];
require_once __DIR__ . '/../lay/rodape.php';