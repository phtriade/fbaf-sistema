<?php
// =========================================================================
// /cad/clube_integrantes.php — Integrantes do clube
//
// Acesso: exigir_clube() — apenas o clube logado.
//
// Lista integrantes do clube (cad_usuario.idClube = clube), em ordem
// alfabética de nome. Colunas:
//   - Matrícula (cad_usuario.ID)
//   - Nome
//   - Acesso (acessClube — Integrante ou Gestor), clicável para alternar
//   - Regularidade (Pendente / Ativo / Inativo):
//       * Ativo           → texto estático (não clicável)
//       * Pendente/Inativo → clicável; abre diálogo de pagamento de anuidade
//                             (Filiado/Competidor, PIX/Boleto/Cartão,
//                              desconto, parcelamento no cartão)
//
// Pagamentos de anuidade gerados pelo clube ficam em sys_pagamento com
// idClube = clube (idUsuario = NULL). A descrição leva o prefixo
// "[<sigla>] " do clube.
//
// CSS específico: /lay/layout_cad.css  (via $layCssExtra = ['layout_cad'])
// JS específico:  /lay/layout_cad_integrantes.js (via $js = ['layout_cad_integrantes'])
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/../sys/fn_pagamento.php';
require_once __DIR__ . '/../fin/fn_custa.php';
require_once __DIR__ . '/fn_usuario.php';
require_once __DIR__ . '/fn_clube.php';

inicia_sessao();
exigir_clube();

$idClube = usuario_id();
if ($idClube === null) {
    header('Location: /cad/login.php', true, 303);
    exit;
}

$clube = getClube((int) $idClube);
if ($clube === false) {
    sessao_encerrar();
    header('Location: /cad/login.php', true, 303);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// Sigla do clube (prefixo da descrição do pagamento)
$sigla = trim((string) ($clube['curto'] ?? ''));
if ($sigla === '') {
    $sigla = trim((string) ($clube['nome'] ?? 'Clube'));
    if (mb_strlen($sigla) > 15) $sigla = mb_substr($sigla, 0, 15);
}
$siglaPrefix = '[' . $sigla . '] ';

$isSandbox = (strpos(ASAAS_API_URL, 'sandbox') !== false);

// =========================================================================
// Helpers
// =========================================================================

function _int_maxParcelas(float $valor): int
{
    if ($valor <= 0) return 1;
    $n = (int) floor($valor / 10);
    if ($n < 1) $n = 1;
    if ($n > 6) $n = 6;
    return $n;
}

// =========================================================================
// POST
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /cad/clube_integrantes.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    // -------- Alternar acessClube (Integrante ↔ Gestor) --------
    if ($action === 'alternar_acesso') {
        $alvoId = (int) ($_POST['id'] ?? 0);
        if ($alvoId <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        try {
            $stmt = db()->prepare(
                'SELECT ID, nome, acessClube
                   FROM cad_usuario
                  WHERE ID = :id AND idClube = :c
                  LIMIT 1'
            );
            $stmt->execute([':id' => $alvoId, ':c' => $idClube]);
            $alvo = $stmt->fetch();
        } catch (PDOException $e) {
            app_log('[clube_integrantes::busca] ' . $e->getMessage(), 'ERRO');
            $alvo = false;
        }

        if ($alvo === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Integrante não pertence a este clube.'];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        $atual = (string) ($alvo['acessClube'] ?? '');
        $novo  = ($atual === 'Gestor') ? 'Integrante' : 'Gestor';

        if (!atualizaUsuario($alvoId, ['acessClube' => $novo])) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível alterar o acesso. Tente novamente.'];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        $nomeAlvo = (string) ($alvo['nome'] ?? "ID $alvoId");
        @gravaLog(null, $idClube, 'INT_ACESSO', "Alterou acessClube de '$nomeAlvo' (ID $alvoId) para $novo");
        $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "'$nomeAlvo' agora é $novo."];

        header('Location: /cad/clube_integrantes.php', true, 303);
        exit;
    }

    // -------- Confirmar anuidade (cria cobrança via Asaas) --------
    if ($action === 'confirmar_anuidade') {
        $membroId    = (int) ($_POST['membro_id'] ?? 0);
        $tipoAnuidade = trim((string) ($_POST['tipo_anuidade'] ?? ''));
        $billingType = strtoupper(trim((string) ($_POST['billing_type'] ?? '')));

        if ($membroId <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Integrante inválido.'];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }
        if (!in_array($tipoAnuidade, ['Filiado', 'Competidor'], true)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Escolha o tipo de anuidade.'];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }
        if (!in_array($billingType, ['PIX', 'BOLETO', 'CREDIT_CARD'], true)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Forma de pagamento inválida.'];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        // Valida que o integrante pertence ao clube
        try {
            $stmtM = db()->prepare('SELECT ID, nome, email, cpf FROM cad_usuario WHERE ID = :id AND idClube = :c LIMIT 1');
            $stmtM->execute([':id' => $membroId, ':c' => $idClube]);
            $membro = $stmtM->fetch();
        } catch (PDOException $e) {
            app_log('[clube_integrantes::membro] ' . $e->getMessage(), 'ERRO');
            $membro = false;
        }
        if ($membro === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Integrante não pertence a este clube.'];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        if (anuidade_paga_no_ano($membroId, (int) date('Y'))) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Este integrante já pagou a anuidade ' . date('Y') . '.'];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        // Busca o item de custa
        $itemNome = 'Anuidade ' . $tipoAnuidade;
        $custa = getCustaPorItem($itemNome);
        if ($custa === null) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Item \"$itemNome\" não está cadastrado em Regime de Custas. Contate a administração."];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        // Calcula valor (aVista = PIX ou Boleto; cartão não recebe seVista)
        $aVista = in_array($billingType, ['PIX', 'BOLETO'], true);
        $calc = calcularTaxaParaUsuario((int) $custa['ID'], $membroId, $aVista);
        if (!$calc['ok']) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao calcular valor: ' . ($calc['erro'] ?? 'erro')];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        $valor = $calc['valor_final'];
        if ($valor <= 0) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Valor zerado após descontos (isenção total). Contate a administração.'];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        // Cartão — valida campos e monta cardData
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
                header('Location: /cad/clube_integrantes.php', true, 303);
                exit;
            }

            $parcelas    = (int) ($_POST['installments'] ?? 1);
            $maxParcelas = _int_maxParcelas($valor);
            if ($parcelas < 1 || $parcelas > $maxParcelas) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => "Parcelas inválidas (mínimo 1x, máximo {$maxParcelas}x para R$ " . number_format($valor, 2, ',', '.') . ")."];
                header('Location: /cad/clube_integrantes.php', true, 303);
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

        // Monta descrição: "[SIGLA] Anuidade <Tipo> <Ano> - <Nome> - R$ X (desconto Y%)"
        $nomeMembro = trim((string) ($membro['nome'] ?? 'Integrante'));
        $descricao = $siglaPrefix
                   . 'Anuidade ' . $tipoAnuidade . ' ' . date('Y')
                   . ' - ' . $nomeMembro
                   . ' - R$ ' . number_format($valor, 2, ',', '.');
        if ($calc['desconto_pct'] > 0) {
            $descricao .= " (desconto {$calc['desconto_pct']}%)";
        }

        // Cria cobrança (customer = integrante; tem CPF válido)
        $tipoDb = ($tipoAnuidade === 'Filiado') ? 'anuidade_filiado' : 'anuidade_competidor';
        $r = criarCobrancaAsaas($membroId, $valor, $tipoDb, $descricao, $billingType, $cardData);
        if (!$r['ok']) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao gerar cobrança: ' . ($r['erro'] ?? 'erro desconhecido')];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        $idPagLocal  = (int) $r['id'];
        $statusAsaas = strtoupper((string) ($r['pagamento']['status'] ?? 'PENDING'));

        // Cartão recusado → flash e sai
        if (in_array($statusAsaas, ['DECLINED', 'DECLINED_BY_ISSUER'], true)) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Cartão recusado pelo emissor. Tente novamente.'];
            header('Location: /cad/clube_integrantes.php', true, 303);
            exit;
        }

        // Atribui o pagamento ao clube (idClube) e limpa idUsuario
        try {
            db()->prepare('UPDATE sys_pagamento SET idUsuario = NULL, idClube = :c WHERE ID = :id')
                ->execute([':c' => $idClube, ':id' => $idPagLocal]);
        } catch (PDOException $e) {
            app_log('[clube_integrantes::reatribuir_clube] ' . $e->getMessage(), 'ERRO');
        }

        $temInvoiceUrl = !empty($r['invoiceUrl']);
        $msg = "Anuidade $tipoAnuidade gerada (R$ " . number_format($valor, 2, ',', '.') . ").";
        if ($temInvoiceUrl) {
            $msg .= ' A página de pagamento foi aberta em nova aba.';
        } else {
            $msg .= ' Pagamento processado (' . ($statusAsaas === 'CONFIRMED' ? 'Confirmado' : $statusAsaas) . ').';
        }
        $_SESSION['flash'] = ['tipo' => 'success', 'texto' => $msg];

        @gravaLog(null, $idClube, 'ANU_CLB',
            "Gerou anuidade $tipoAnuidade para membro $membroId (pag $idPagLocal)");

        $redirect = '/cad/clube_integrantes.php' . ($temInvoiceUrl ? '?open=' . (int) $idPagLocal : '');
        header('Location: ' . $redirect, true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /cad/clube_integrantes.php', true, 303);
    exit;
}

// =========================================================================
// GET — lista integrantes + monta mapa de anuidades para o JS
// =========================================================================

// ?open=<idPagamento> — auto-abre invoiceUrl
$urlParaAbrir = null;
if (!empty($_GET['open']) && ctype_digit((string) $_GET['open'])) {
    try {
        $stmt = db()->prepare('SELECT idClube, invoiceUrl FROM sys_pagamento WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => (int) $_GET['open']]);
        $row = $stmt->fetch();
        if ($row !== false
            && (int) ($row['idClube'] ?? 0) === (int) $idClube
            && !empty($row['invoiceUrl'])
        ) {
            $urlParaAbrir = (string) $row['invoiceUrl'];
        }
    } catch (PDOException $e) {
        app_log('[clube_integrantes::open] ' . $e->getMessage(), 'ERRO');
    }
}

$integrantes = [];
$totalGestores = 0;
try {
    $stmt = db()->prepare(
        'SELECT ID, nome, curto, acessClube, regularidade
           FROM cad_usuario
          WHERE idClube = :c
          ORDER BY nome ASC'
    );
    $stmt->execute([':c' => $idClube]);
    while ($r = $stmt->fetch()) {
        $integrantes[] = $r;
        if (strtoupper((string) ($r['acessClube'] ?? '')) === 'GESTOR') {
            $totalGestores++;
        }
    }
} catch (PDOException $e) {
    app_log('[clube_integrantes::lista] ' . $e->getMessage(), 'ERRO');
}

// Mapa de anuidades por membro (para o JS do dialog)
$anuidadeMap = [];
foreach ($integrantes as $u) {
    $mId = (int) $u['ID'];
    $entry = [
        'nome'         => (string) ($u['nome'] ?? ''),
        'curto'        => (string) ($u['curto'] ?? ''),
        'regularidade' => (string) ($u['regularidade'] ?? ''),
        'Filiado'      => null,
        'Competidor'   => null,
    ];
    foreach (['Filiado', 'Competidor'] as $tipo) {
        $custa = getCustaPorItem('Anuidade ' . $tipo);
        if ($custa === null) continue;
        $sem = calcularTaxaParaUsuario((int) $custa['ID'], $mId, false);
        $com = calcularTaxaParaUsuario((int) $custa['ID'], $mId, true);
        if (!$sem['ok']) continue;
        $entry[$tipo] = [
            'base'            => $sem['base'],
            'pct_sem_vista'   => $sem['desconto_pct'],
            'pct_com_vista'   => $com['ok'] ? $com['desconto_pct'] : $sem['desconto_pct'],
            'valor_sem_vista' => $sem['valor_final'],
            'valor_com_vista' => $com['ok'] ? $com['valor_final'] : $sem['valor_final'],
        ];
    }
    $anuidadeMap[$mId] = $entry;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Integrantes — FBAF';
$activeNav = '';
$layCssExtra = ['layout_cad'];
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Integrantes</h1>
            <p class="muted c-page-header__subtitle">
                Usuários vinculados ao clube.
                Clique no status de acesso para alternar entre <strong>Integrante</strong> e <strong>Gestor</strong>.
                Clique na regularidade <strong>Pendente</strong> ou <strong>Inativo</strong> para gerar a anuidade.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/clube_index.php" class="btn btn-secondary btn-sm" title="Voltar à área do clube">
                ← Voltar
            </a>
        </div>
    </header>

    <div class="int-info u-mt-6">
        <span><strong><?= count($integrantes) ?></strong> integrante(s)</span>
        <span><strong><?= $totalGestores ?></strong> gestor(es)</span>
    </div>
</section>

<section class="card">
    <?php if (empty($integrantes)): ?>
        <p class="muted u-m-0">
            Nenhum integrante vinculado a este clube.
        </p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th class="u-w-110">Matrícula</th>
                    <th>Nome</th>
                    <th class="u-w-180">Acesso</th>
                    <th class="u-w-180">Regularidade</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($integrantes as $u):
                    $uId    = (int) $u['ID'];
                    $nome   = (string) ($u['nome'] ?? '—');
                    $curto  = trim((string) ($u['curto'] ?? ''));
                    $acesso = (string) ($u['acessClube'] ?? 'Integrante');
                    if (!in_array($acesso, ['Integrante', 'Gestor'], true)) {
                        $acesso = 'Integrante';
                    }
                    $isGestor  = ($acesso === 'Gestor');
                    $proxLabel = $isGestor ? 'Tornar Integrante' : 'Tornar Gestor';

                    // Regularidade
                    $regRaw     = trim((string) ($u['regularidade'] ?? ''));
                    $regUpper   = strtoupper($regRaw);
                    $regDisplay = $regRaw !== '' ? ucfirst(strtolower($regRaw)) : '—';
                    $isAtivo    = ($regUpper === 'ATIVO');
                    $isPendente = ($regUpper === 'PENDENTE');
                    $isInativo  = ($regUpper === 'INATIVO');
                    $podePagar  = ($isPendente || $isInativo);
                ?>
                    <tr>
                        <td><?= $uId ?></td>
                        <td>
                            <div class="int-nome">
                                <span><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></span>
                                <?php if ($curto !== ''): ?>
                                    <small><?= htmlspecialchars($curto, ENT_QUOTES, 'UTF-8') ?></small>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <form method="post" class="u-inline"
                                  title="Clique para <?= htmlspecialchars($proxLabel, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="alternar_acesso">
                                <input type="hidden" name="id" value="<?= $uId ?>">
                                <button type="submit"
                                        class="int-acesso-btn <?= $isGestor ? 'gestor' : 'integrante' ?>"
                                        aria-label="<?= htmlspecialchars($proxLabel . ' (' . $nome . ')', ENT_QUOTES, 'UTF-8') ?>">
                                    <?= $isGestor ? '👑' : '👤' ?>
                                    <?= htmlspecialchars($acesso, ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            </form>
                        </td>
                        <td>
                            <?php if ($isAtivo): ?>
                                <span class="int-reg int-reg-ativo" title="Regularidade ativa">Ativo</span>
                            <?php elseif ($podePagar): ?>
                                <button type="button"
                                        class="int-reg <?= $isInativo ? 'int-reg-inativo' : 'int-reg-pendente' ?>"
                                        data-abrir-anuidade="1"
                                        data-membro-id="<?= $uId ?>"
                                        data-membro-nome="<?= htmlspecialchars($curto !== '' ? $curto : $nome, ENT_QUOTES, 'UTF-8') ?>"
                                        title="Clique para gerar cobrança de anuidade">
                                    <?= htmlspecialchars($regDisplay, ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<!-- ============================ DIALOG: PAGAR ANUIDADE ============================ -->
<dialog id="dialog-anuidade" class="lay-dialogo">
    <form method="post" id="form-anuidade">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_anuidade">
        <input type="hidden" name="membro_id" id="anu-membro-id" value="">

        <h2 id="anu-titulo">Pagar Anuidade</h2>
        <p class="muted u-mt-0">
            Integrante: <strong id="anu-membro-nome">—</strong>
            · Regularidade atual: <strong id="anu-reg-atual">—</strong>
        </p>

        <div class="form-field">
            <label>Tipo de anuidade *</label>
            <div class="lay-dialogo-tipo-grid">
                <label class="lay-dialogo-tipo-option" id="opt-competidor">
                    <input type="radio" name="tipo_anuidade" value="Competidor">
                    Anuidade de Competidor<sup>1</sup>
                </label>
                <label class="lay-dialogo-tipo-option" id="opt-filiado">
                    <input type="radio" name="tipo_anuidade" value="Filiado">
                    Anuidade de Filiado<sup>2</sup>
                </label>
            </div>
        </div>

        <div class="lay-dialogo-valor-box" id="anu-valor-box">
            <div class="lay-dialogo-valor-linha">
                <span id="anu-item-nome">—</span>
                <span id="anu-val-base">—</span>
            </div>
            <div class="lay-dialogo-valor-linha">
                <span>Desconto</span>
                <span id="anu-val-pct">—</span>
            </div>
            <div class="lay-dialogo-valor-linha lay-dialogo-valor-final">
                <span>Anuidade com Desconto</span>
                <span id="anu-val-final">—</span>
            </div>
        </div>

        <div class="form-field u-mt-14">
            <label>Forma de pagamento *</label>
            <div class="lay-dialogo-metodo-grid">
                <label class="lay-dialogo-metodo-card" id="met-pix">
                    <input type="radio" name="billing_type" value="PIX" checked>
                    <span class="icone" aria-hidden="true">🟢</span>
                    PIX
                </label>
                <label class="lay-dialogo-metodo-card" id="met-boleto">
                    <input type="radio" name="billing_type" value="BOLETO">
                    <span class="icone" aria-hidden="true">📄</span>
                    Boleto
                </label>
                <label class="lay-dialogo-metodo-card" id="met-cartao">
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
            <p class="c-hint">Máximo conforme o valor — cada parcela mínima de R$ 10,00 (limite de 6x).</p>
        </div>

        <div class="lay-dialogo-nota-rodape">
            <p><sup>1</sup> <strong>Anuidade de Competidor</strong> deixa o filiado ativo, pode votar e ser votado e permite se inscrever em competições e ter seus resultados validados.</p>
            <p><sup>2</sup> <strong>Anuidade de Filiado</strong> deixa o filiado ativo, pode votar e ser votado, mas não pode se inscrever em competições.</p>
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-anuidade">Cancelar</button>
            <button type="button" class="btn" data-prosseguir-anuidade>Prosseguir →</button>
        </div>
    </form>
</dialog>

<!-- ============================ DIALOG: CARTÃO (ANUIDADE) ============================ -->
<dialog id="dialog-anu-cartao" class="lay-dialogo">
    <form method="post" id="form-anu-cartao" autocomplete="off" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_anuidade">
        <input type="hidden" name="billing_type" value="CREDIT_CARD">
        <input type="hidden" name="membro_id" id="card-anu-membro-id" value="">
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
            <div class="lay-dialogo-cc-aviso">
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
        <div class="lay-dialogo-cc-grid-3">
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
                   placeholder="000.000.000-00">
        </div>
        <div class="lay-dialogo-cc-grid-2">
            <div class="form-field">
                <label for="cc-postal-anu">CEP *</label>
                <input type="text" id="cc-postal-anu" name="cc_postal" required
                       inputmode="numeric" maxlength="9" placeholder="00000-000">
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

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-voltar-anuidade>← Voltar</button>
            <button type="submit" class="btn">Pagar Anuidade</button>
        </div>
    </form>
</dialog>

<script type="application/json" id="int-anuidades"><?= json_encode($anuidadeMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php if ($urlParaAbrir !== null): ?>
<script type="application/json" id="int-url-abrir"><?= json_encode($urlParaAbrir, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>

<?php
$layJsExtra = ['layout_cad_integrantes'];
require_once __DIR__ . '/../lay/rodape.php';