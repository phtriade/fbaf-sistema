<?php
// =========================================================================
// /evt/evento_edit.php — Criar / Editar / Apagar evento
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../fin/fn_custa.php';
require_once __DIR__ . '/fn_evento.php';

inicia_sessao();

if (!usuario_logado()) {
    header('Location: /index.php', true, 303);
    exit;
}
if (!pode_gerenciar_eventos()) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    exit('Acesso negado.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

function _evt_fn_save(string $t): string {
    return [
        'competicao' => 'gravaCompeticao',
        'reuniao'    => 'gravaReuniao',
        'votacao'    => 'gravaVotacao',
        'curso'      => 'gravaCurso',
        'feriado'    => 'gravaFeriado',
        'externo'    => 'gravaExterno',
    ][$t] ?? '';
}
function _evt_fn_update(string $t): string {
    return [
        'competicao' => 'atualizaCompeticao',
        'reuniao'    => 'atualizaReuniao',
        'votacao'    => 'atualizaVotacao',
        'curso'      => 'atualizaCurso',
        'feriado'    => 'atualizaFeriado',
        'externo'    => 'atualizaExterno',
    ][$t] ?? '';
}
function _evt_fn_get(string $t): string {
    return [
        'competicao' => 'getCompeticao',
        'reuniao'    => 'getReuniao',
        'votacao'    => 'getVotacao',
        'curso'      => 'getCurso',
        'feriado'    => 'getFeriado',
        'externo'    => 'getExterno',
    ][$t] ?? '';
}
function _evt_fn_campos(string $t): array {
    return [
        'competicao' => EVT_COMPETICAO_CAMPOS,
        'reuniao'    => EVT_REUNIAO_CAMPOS,
        'votacao'    => EVT_VOTACAO_CAMPOS,
        'curso'      => EVT_CURSO_CAMPOS,
        'feriado'    => EVT_FERIADO_CAMPOS,
        'externo'    => EVT_EXTERNO_CAMPOS,
    ][$t] ?? [];
}

function _evt_parse_form(string $tipo, array $post): array
{
    $campos = _evt_fn_campos($tipo);
    $booleanos = ['adulto', 'sub15', 'sub18', 'sub21', 'mais50', 'mais65', 'paraAdulto', 'parasub21', 'w1', 'vi', 'ini'];

    $out = [];
    foreach ($campos as $c) {
        if (in_array($c, $booleanos, true)) {
            $out[$c] = !empty($post[$c]) ? 1 : 0;
        } elseif ($c === 'idItem') {
            $v = trim((string) ($post['idItem'] ?? ''));
            $out['idItem'] = ($v !== '' && ctype_digit($v)) ? (int) $v : null;
        } elseif ($c === 'idModalidade') {
            $v = trim((string) ($post['idModalidade'] ?? ''));
            $out['idModalidade'] = ($v !== '' && ctype_digit($v) && (int) $v > 0) ? (int) $v : null;
        } elseif (in_array($c, ['numVencedores', 'numVotos'], true)) {
            $v = (int) ($post[$c] ?? 1);
            if ($v < 1) $v = 1;
            if ($v > 10) $v = 10;
            $out[$c] = $v;
        } elseif ($c === 'qtdVagas') {
            $v = (int) ($post['qtdVagas'] ?? 0);
            if ($v < 0) $v = 0;
            if ($v > 999) $v = 999;
            $out['qtdVagas'] = $v;
        } elseif ($c === 'qtdCavaletes') {
            $v = (int) ($post['qtdCavaletes'] ?? 0);
            if ($v < 0) $v = 0;
            if ($v > 100) $v = 100;
            $out['qtdCavaletes'] = $v;
        } elseif ($c === 'sessao') {
            $v = (int) ($post['sessao'] ?? 1);
            if ($v < 1) $v = 1;
            if ($v > 999) $v = 999;
            $out['sessao'] = $v;
        } else {
            $out[$c] = trim((string) ($post[$c] ?? ''));
        }
    }

    if ($tipo === 'votacao') {
        $sistema = (string) ($out['sistema'] ?? 'simples');
        if (!in_array($sistema, ['simples', 'qualitativo', 'multiplo', 'aprovacao'], true)) {
            $sistema = 'simples';
            $out['sistema'] = $sistema;
        }

        if ($sistema === 'simples' || $sistema === 'qualitativo') {
            $out['numVotos'] = 1;
            $out['numVencedores'] = 1;
        }

        $acesso = (string) ($out['acesso'] ?? 'aberto');
        if (!in_array($acesso, ['aberto', 'atleta', 'diretoria'], true)) {
            $acesso = 'aberto';
            $out['acesso'] = $acesso;
        }
    }

    return $out;
}

function _evt_validar_form(string $tipo, array $d): array
{
    $erros = [];
    if (empty($d['dtIni'])) $erros[] = 'Data inicial é obrigatória.';
    if (empty($d['dtFim'])) $erros[] = 'Data final é obrigatória.';
    if (!empty($d['dtIni']) && !empty($d['dtFim']) && $d['dtFim'] < $d['dtIni']) {
        $erros[] = 'Data final não pode ser anterior à inicial.';
    }
    foreach (['dtIni', 'dtFim'] as $f) {
        if (!empty($d[$f])) {
            $dt = DateTime::createFromFormat('Y-m-d', $d[$f]);
            if ($dt === false || $dt->format('Y-m-d') !== $d[$f]) {
                $erros[] = "Data inválida ($f).";
            }
        }
    }
    foreach (['dataIniInsc', 'datafimInsc'] as $f) {
        if (!empty($d[$f])) {
            $dt = DateTime::createFromFormat('Y-m-d', $d[$f]);
            if ($dt === false || $dt->format('Y-m-d') !== $d[$f]) {
                $erros[] = "Data de inscrição inválida ($f).";
            }
        }
    }

    if (array_key_exists('idItem', $d) && $d['idItem'] !== null) {
        if ($d['idItem'] <= 0) {
            $erros[] = 'Item de custa inválido.';
        } else {
            $custa = getCusta((int) $d['idItem']);
            if ($custa === false) {
                $erros[] = 'Item de custa selecionado não existe em Regime de Custas.';
            }
        }
    }

    if ($tipo === 'competicao') {
        if (array_key_exists('idModalidade', $d) && $d['idModalidade'] !== null) {
            if (getCompetModalidade((int) $d['idModalidade']) === false) {
                $erros[] = 'Modalidade selecionada não existe.';
            }
        }
        if (!empty($d['modoLinha']) && !in_array($d['modoLinha'], EVT_MODOLINHA_OPCOES, true)) {
            $erros[] = 'Modo da Linha inválido.';
        }
        if (isset($d['qtdVagas']) && ($d['qtdVagas'] < 0 || $d['qtdVagas'] > 999)) {
            $erros[] = 'Quantidade de Vagas deve estar entre 0 e 999.';
        }
        if (isset($d['qtdCavaletes']) && ($d['qtdCavaletes'] < 0 || $d['qtdCavaletes'] > 100)) {
            $erros[] = 'Quantidade de Cavaletes deve estar entre 0 e 100.';
        }
        if (isset($d['sessao']) && ($d['sessao'] < 1 || $d['sessao'] > 999)) {
            $erros[] = 'Quantidade de Sessões deve estar entre 1 e 999.';
        }
    }

    if ($tipo === 'votacao') {
        $opcoesPreenchidas = 0;
        for ($i = 1; $i <= 9; $i++) {
            if (!empty($d['opcao' . $i])) {
                $opcoesPreenchidas++;
            }
        }
        if ($opcoesPreenchidas < 2) {
            $erros[] = 'Uma votação precisa de pelo menos 2 opções preenchidas.';
        }
    }

    return $erros;
}

$agendaId  = isset($_GET['agenda']) ? (int) $_GET['agenda'] : 0;
$tipoParam = trim((string) ($_GET['tipo'] ?? ''));

$modo       = 'selecionar';
$agendaRow  = null;
$evEspec    = null;
$tipoAtual  = '';
$idEvento   = 0;

if ($agendaId > 0) {
    $agendaRow = getAgenda($agendaId);
    if ($agendaRow === false) {
        http_response_code(404);
        exit('Evento não encontrado.');
    }
    $tipoAtual = (string) $agendaRow['tipo'];
    if (!isset(EVT_TIPOS[$tipoAtual])) {
        http_response_code(400);
        exit('Tipo de evento inválido.');
    }
    $idEvento = (int) $agendaRow['idEvento'];
    $fnGet = _evt_fn_get($tipoAtual);
    $evEspec = $fnGet($idEvento);
    if ($evEspec === false) {
        http_response_code(404);
        exit('Dados específicos do evento não encontrados.');
    }
    $modo = 'editar';
} elseif ($tipoParam !== '' && isset(EVT_TIPOS[$tipoParam])) {
    $tipoAtual = $tipoParam;
    $modo = 'criar';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada.'];
        header('Location: /evt/evento.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'salvar') {
        if ($modo === 'selecionar' || $tipoAtual === '') {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Tipo de evento inválido.'];
            header('Location: /evt/evento_edit.php', true, 303);
            exit;
        }

        $dadosEspec = _evt_parse_form($tipoAtual, $_POST);
        $erros      = _evt_validar_form($tipoAtual, $dadosEspec);

        $nota   = trim((string) ($_POST['nota'] ?? ''));
        $status = trim((string) ($_POST['status'] ?? 'ativo'));
        if (!in_array($status, ['ativo', 'inativo'], true)) $status = 'ativo';

        if (!empty($erros)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
            $back = '/evt/evento_edit.php' . ($agendaId > 0 ? '?agenda=' . $agendaId : '?tipo=' . urlencode($tipoAtual));
            header('Location: ' . $back, true, 303);
            exit;
        }

        if ($modo === 'editar' && $agendaRow !== null) {
            $fnUpd = _evt_fn_update($tipoAtual);
            $ok1 = $fnUpd($idEvento, $dadosEspec);
            $ok2 = atualizaAgenda($agendaId, ['nota' => $nota !== '' ? $nota : null, 'status' => $status]);

            if ($ok1 && $ok2) {
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Evento atualizado.'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível atualizar o evento.'];
            }
        } else {
            $r = criarEvento($tipoAtual, $dadosEspec, $nota, $status);
            if ($r['ok']) {
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Evento criado.'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha: ' . $r['erro']];
            }
        }
        header('Location: /evt/evento.php', true, 303);
        exit;
    }

    if ($action === 'apagar') {
        if ($modo !== 'editar' || $agendaRow === null) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Evento inválido.'];
            header('Location: /evt/evento.php', true, 303);
            exit;
        }
        $check = podeApagarEvento($tipoAtual, $idEvento);
        if (!$check['ok']) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => $check['motivo']];
            header('Location: /evt/evento_edit.php?agenda=' . $agendaId, true, 303);
            exit;
        }
        if (apagaAgenda($agendaId)) {
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Evento apagado.'];
        } else {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível apagar o evento.'];
        }
        header('Location: /evt/evento.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /evt/evento.php', true, 303);
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$formData = [];
if ($modo === 'editar' && $evEspec !== false) {
    $formData = $evEspec;
} elseif ($modo === 'criar') {
    $formData = ['dtIni' => '', 'dtFim' => '', 'sessao' => 1];
}
$notaVal   = $agendaRow['nota'] ?? '';
$statusVal = $agendaRow['status'] ?? 'ativo';

$itensCusta = listaCustasParaCombo();

// Modalidades (para o combo da competição) + mapa id => tipo
$modalidadesCombo = listaCompetModalidadesParaCombo();
$modalidadesTipo  = [];
foreach ($modalidadesCombo as $m) {
    $modalidadesTipo[(int) $m['ID']] = (string) $m['tipo'];
}

$pageTitle = 'Evento — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
require_once __DIR__ . '/../lay/topo_federacao.php';
fed_topo('eventos', '', '/evt/evento.php');
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<?php if ($modo === 'selecionar'): ?>
    <section class="card">
        <h1 class="u-mb-4">Criar Evento</h1>
        <p class="muted c-page-header__subtitle">Escolha o tipo de evento que deseja criar:</p>

        <div class="evt-tipo-grid">
            <?php foreach (EVT_TIPOS as $k => $label): ?>
                <a href="/evt/evento_edit.php?tipo=<?= htmlspecialchars($k, ENT_QUOTES, 'UTF-8') ?>" class="evt-tipo-btn">
                    <span class="evt-tipo-icone" aria-hidden="true"><?php
                        echo ['competicao' => '🏹', 'reuniao' => '🗣️', 'votacao' => '🗳️', 'curso' => '📚', 'feriado' => '🎉', 'externo' => '🌐'][$k] ?? '📅';
                    ?></span>
                    <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="u-mt-18">
            <a href="/evt/evento.php" class="btn btn-secondary">← Voltar para Lista</a>
        </div>
    </section>
<?php else: ?>
    <section class="card">
        <div class="c-page-header">
            <div class="c-page-header__main">
                <h1 class="c-page-header__title">
                    <?= $modo === 'editar' ? 'Editar' : 'Criar' ?> Evento — <?= htmlspecialchars(EVT_TIPOS[$tipoAtual], ENT_QUOTES, 'UTF-8') ?>
                </h1>
                <p class="muted c-page-header__subtitle">
                    <?= $modo === 'editar' ? 'Altere os campos e clique em Salvar.' : 'Preencha os campos e clique em Salvar.' ?>
                </p>
            </div>
        </div>
    </section>

    <section class="card">
        <form method="post" novalidate>
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="salvar">

            <?php if ($tipoAtual === 'competicao'): ?>
                <h2 class="u-mt-0">Dados da Competição</h2>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="dtIni">Data Inicial *</label>
                        <input type="date" id="dtIni" name="dtIni" required
                               value="<?= htmlspecialchars((string) ($formData['dtIni'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="dtFim">Data Final *</label>
                        <input type="date" id="dtFim" name="dtFim" required
                               value="<?= htmlspecialchars((string) ($formData['dtFim'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="dataIniInsc">Início das inscrições</label>
                        <input type="date" id="dataIniInsc" name="dataIniInsc"
                               value="<?= htmlspecialchars((string) ($formData['dataIniInsc'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="datafimInsc">Fim das inscrições</label>
                        <input type="date" id="datafimInsc" name="datafimInsc"
                               value="<?= htmlspecialchars((string) ($formData['datafimInsc'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="form-field">
                    <label for="nomeComp">Nome do Campeonato</label>
                    <input type="text" id="nomeComp" name="nomeComp" maxlength="100"
                           value="<?= htmlspecialchars((string) ($formData['nomeComp'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="nomeEtapa">Nome da Etapa</label>
                        <input type="text" id="nomeEtapa" name="nomeEtapa" maxlength="100"
                               value="<?= htmlspecialchars((string) ($formData['nomeEtapa'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="idModalidade">Modalidade</label>
                        <select id="idModalidade" name="idModalidade" onchange="atualizarTipoModalidade()">
                            <option value="">— Selecione —</option>
                            <?php foreach ($modalidadesCombo as $m):
                                $sel = (isset($formData['idModalidade']) && (int) $formData['idModalidade'] === (int) $m['ID']) ? 'selected' : '';
                            ?>
                                <option value="<?= (int) $m['ID'] ?>" <?= $sel ?>>
                                    <?= htmlspecialchars($m['nome'], ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="c-hint">
                            Modalidade:
                            <span id="modalidade-tipo-label" class="evt-modalidade-tipo">—</span>
                        </p>
                    </div>
                </div>
                <div class="form-field">
                    <label for="descricao">Descrição</label>
                    <textarea id="descricao" name="descricao" rows="4"><?= htmlspecialchars((string) ($formData['descricao'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <h2>Taxa</h2>
                <?php if (empty($itensCusta)): ?>
                    <div class="alert alert-warning" role="alert">
                        Nenhum item cadastrado em <a href="/fin/custas.php">Regime de Custas</a>.
                    </div>
                <?php endif; ?>
                <div class="form-field">
                    <label for="idItem">Item de custa</label>
                    <select id="idItem" name="idItem">
                        <option value="">— Sem taxa (gratuito) —</option>
                        <?php foreach ($itensCusta as $it):
                            $sel = (isset($formData['idItem']) && (int) $formData['idItem'] === (int) $it['ID']) ? 'selected' : '';
                        ?>
                            <option value="<?= (int) $it['ID'] ?>" <?= $sel ?>>
                                <?= htmlspecialchars($it['item'], ENT_QUOTES, 'UTF-8') ?>
                                — R$ <?= number_format($it['txBase'], 2, ',', '.') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="c-form-grid c-form-grid--3">
                    <div class="form-field">
                        <label for="modoLinha">Modo da Linha</label>
                        <select id="modoLinha" name="modoLinha">
                            <option value="">— Não definido —</option>
                            <?php
                            $modoAtual = (string) ($formData['modoLinha'] ?? '');
                            foreach (EVT_MODOLINHA_OPCOES as $op): ?>
                                <option value="<?= htmlspecialchars($op, ENT_QUOTES, 'UTF-8') ?>"
                                    <?= $modoAtual === $op ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($op, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="qtdVagas">Quantidade de Vagas (0 = sem limite)</label>
                        <input type="number" id="qtdVagas" name="qtdVagas" min="0" max="999" step="1"
                               value="<?= htmlspecialchars((string) ($formData['qtdVagas'] ?? 0), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="qtdCavaletes">Cavaletes disponíveis (0 a 100)</label>
                        <input type="number" id="qtdCavaletes" name="qtdCavaletes" min="0" max="100" step="1"
                               value="<?= htmlspecialchars((string) ($formData['qtdCavaletes'] ?? 0), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="c-form-grid c-form-grid--3">
                    <div class="form-field">
                        <label for="sessao">Quantidade de Sessões *</label>
                        <input type="number" id="sessao" name="sessao" min="1" max="999" step="1" required
                               value="<?= htmlspecialchars((string) ($formData['sessao'] ?? 1), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="ianseo">Link Ianseo</label>
                        <input type="text" id="ianseo" name="ianseo" maxlength="255"
                               value="<?= htmlspecialchars((string) ($formData['ianseo'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <h2>Categorias</h2>
                <?php
                $checks = [
                    'adulto' => 'Adulto', 'sub15' => 'Sub 15', 'sub18' => 'Sub 18', 'sub21' => 'Sub 21',
                    'mais50' => 'Mais 50', 'mais65' => 'Mais 65', 'paraAdulto' => 'Para Adulto (PCD)',
                    'parasub21' => 'Para Sub 21 (PCD)', 'w1' => 'W1 (Cadeirante)', 'vi' => 'VI (Def. Visual)',
                ];
                $todasCategorias = $checks;
                $todasCategorias['ini'] = 'Iniciante';

                $todasMarcadas = true;
                foreach ($todasCategorias as $name => $label) {
                    if (empty($formData[$name])) { $todasMarcadas = false; break; }
                }
                ?>
                <div class="evt-check-group">
                    <label class="evt-check-item evt-check-master">
                        <input type="checkbox" id="evt-todas-categorias" <?= $todasMarcadas ? 'checked' : '' ?>
                               onclick="toggleTodasCategorias(this)">
                        Todas as Categorias
                    </label>
                    <?php foreach ($checks as $name => $label):
                        $checked = !empty($formData[$name]);
                    ?>
                        <label class="evt-check-item">
                            <input type="checkbox" class="evt-cat-item"
                                   name="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"
                                   value="1" <?= $checked ? 'checked' : '' ?>
                                   onchange="sincronizarTodasCategorias()">
                            <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                        </label>
                    <?php endforeach; ?>
                    <label class="evt-check-item">
                        <input type="checkbox" class="evt-cat-item"
                               name="ini" value="1" <?= !empty($formData['ini']) ? 'checked' : '' ?>
                               onchange="sincronizarTodasCategorias()">
                        Iniciante
                    </label>
                </div>

                <script>
                window.EVT_MODALIDADES_TIPO = <?= json_encode($modalidadesTipo, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                </script>

            <?php elseif ($tipoAtual === 'reuniao'): ?>
                <h2 class="u-mt-0">Dados da Reunião</h2>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="dtIni">Data Inicial *</label>
                        <input type="date" id="dtIni" name="dtIni" required
                               value="<?= htmlspecialchars((string) ($formData['dtIni'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="dtFim">Data Final *</label>
                        <input type="date" id="dtFim" name="dtFim" required
                               value="<?= htmlspecialchars((string) ($formData['dtFim'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="form-field">
                    <label for="descricao">Descrição</label>
                    <textarea id="descricao" name="descricao" rows="4"><?= htmlspecialchars((string) ($formData['descricao'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="link">Link (reunião online)</label>
                        <input type="text" id="link" name="link" maxlength="255"
                               value="<?= htmlspecialchars((string) ($formData['link'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="ata">Ata</label>
                        <input type="text" id="ata" name="ata" maxlength="255"
                               value="<?= htmlspecialchars((string) ($formData['ata'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>

            <?php elseif ($tipoAtual === 'votacao'): ?>
                <h2 class="u-mt-0">Dados da Votação</h2>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="dtIni">Data Inicial *</label>
                        <input type="date" id="dtIni" name="dtIni" required
                               value="<?= htmlspecialchars((string) ($formData['dtIni'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="dtFim">Data Final *</label>
                        <input type="date" id="dtFim" name="dtFim" required
                               value="<?= htmlspecialchars((string) ($formData['dtFim'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="form-field">
                    <label for="descricao">Descrição</label>
                    <textarea id="descricao" name="descricao" rows="4"><?= htmlspecialchars((string) ($formData['descricao'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="ata">Ata</label>
                        <input type="text" id="ata" name="ata" maxlength="255"
                               value="<?= htmlspecialchars((string) ($formData['ata'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="auditoria">Auditoria</label>
                        <input type="text" id="auditoria" name="auditoria" maxlength="255"
                               value="<?= htmlspecialchars((string) ($formData['auditoria'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>

                <h2>Configuração da Votação</h2>
                <div class="c-form-grid c-form-grid--3">
                    <div class="form-field">
                        <label for="sistema">Sistema de Votação *</label>
                        <select id="sistema" name="sistema" required onchange="ajustarCamposVotacao()">
                            <?php
                            $sistemas = [
                                'simples'     => 'Maioria Simples',
                                'qualitativo' => 'Maioria Qualitativa',
                                'multiplo'    => 'Seleção Múltipla',
                                'aprovacao'   => 'Aprovação/Reprovação',
                            ];
                            $sisAtual = (string) ($formData['sistema'] ?? 'simples');
                            foreach ($sistemas as $k => $v): ?>
                                <option value="<?= htmlspecialchars($k, ENT_QUOTES, 'UTF-8') ?>"
                                    <?= $sisAtual === $k ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($v, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="numVotos">Votos por votante *</label>
                        <input type="number" id="numVotos" name="numVotos" min="1" max="10" step="1"
                               value="<?= htmlspecialchars((string) ($formData['numVotos'] ?? 1), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="numVencedores">Nº de vencedores *</label>
                        <input type="number" id="numVencedores" name="numVencedores" min="1" max="10" step="1"
                               value="<?= htmlspecialchars((string) ($formData['numVencedores'] ?? 1), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>

                <div class="form-field">
                    <label for="acesso">Quem pode votar *</label>
                    <select id="acesso" name="acesso" required>
                        <?php
                        $acessos = [
                            'aberto'    => 'Aberto (todos com acesso ao sistema)',
                            'atleta'    => 'Atleta (Competidor com regularidade Ativo)',
                            'diretoria' => 'Diretoria (acessDiretoria diferente de Não)',
                        ];
                        $acessoAtual = (string) ($formData['acesso'] ?? 'aberto');
                        foreach ($acessos as $k => $v): ?>
                            <option value="<?= htmlspecialchars($k, ENT_QUOTES, 'UTF-8') ?>"
                                <?= $acessoAtual === $k ? 'selected' : '' ?>>
                                <?= htmlspecialchars($v, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <h2>Opções (mínimo 2, máximo 9)</h2>
                <div class="vot-opcoes-grid">
                    <?php for ($i = 1; $i <= 9; $i++):
                        $campo = 'opcao' . $i;
                        $val = (string) ($formData[$campo] ?? '');
                    ?>
                        <div class="form-field">
                            <label for="<?= $campo ?>">Opção <?= $i ?></label>
                            <input type="text" id="<?= $campo ?>" name="<?= $campo ?>" maxlength="50"
                                   value="<?= htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                    <?php endfor; ?>
                </div>
                <p class="c-hint">
                    No sistema Aprovação/Reprovação, use opções como "Aprovo", "Reprovo" etc. (cada opção é avaliada individualmente).
                </p>

            <?php elseif ($tipoAtual === 'curso'): ?>
                <h2 class="u-mt-0">Dados do Curso</h2>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="dtIni">Data Inicial *</label>
                        <input type="date" id="dtIni" name="dtIni" required
                               value="<?= htmlspecialchars((string) ($formData['dtIni'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="dtFim">Data Final *</label>
                        <input type="date" id="dtFim" name="dtFim" required
                               value="<?= htmlspecialchars((string) ($formData['dtFim'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="dataIniInsc">Início das inscrições</label>
                        <input type="date" id="dataIniInsc" name="dataIniInsc"
                               value="<?= htmlspecialchars((string) ($formData['dataIniInsc'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="datafimInsc">Fim das inscrições</label>
                        <input type="date" id="datafimInsc" name="datafimInsc"
                               value="<?= htmlspecialchars((string) ($formData['datafimInsc'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="form-field">
                    <label for="descricao">Descrição</label>
                    <textarea id="descricao" name="descricao" rows="4"><?= htmlspecialchars((string) ($formData['descricao'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <h2>Taxa</h2>
                <div class="form-field">
                    <label for="idItem">Item de custa</label>
                    <select id="idItem" name="idItem">
                        <option value="">— Sem taxa (gratuito) —</option>
                        <?php foreach ($itensCusta as $it):
                            $sel = (isset($formData['idItem']) && (int) $formData['idItem'] === (int) $it['ID']) ? 'selected' : '';
                        ?>
                            <option value="<?= (int) $it['ID'] ?>" <?= $sel ?>>
                                <?= htmlspecialchars($it['item'], ENT_QUOTES, 'UTF-8') ?>
                                — R$ <?= number_format($it['txBase'], 2, ',', '.') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

            <?php elseif ($tipoAtual === 'feriado'): ?>
                <h2 class="u-mt-0">Dados do Feriado</h2>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="dtIni">Data Inicial *</label>
                        <input type="date" id="dtIni" name="dtIni" required
                               value="<?= htmlspecialchars((string) ($formData['dtIni'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="dtFim">Data Final *</label>
                        <input type="date" id="dtFim" name="dtFim" required
                               value="<?= htmlspecialchars((string) ($formData['dtFim'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="form-field">
                    <label for="descricao">Descrição</label>
                    <textarea id="descricao" name="descricao" rows="4"><?= htmlspecialchars((string) ($formData['descricao'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>

            <?php elseif ($tipoAtual === 'externo'): ?>
                <h2 class="u-mt-0">Dados do Evento Externo</h2>
                <div class="c-form-grid c-form-grid--2">
                    <div class="form-field">
                        <label for="dtIni">Data Inicial *</label>
                        <input type="date" id="dtIni" name="dtIni" required
                               value="<?= htmlspecialchars((string) ($formData['dtIni'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-field">
                        <label for="dtFim">Data Final *</label>
                        <input type="date" id="dtFim" name="dtFim" required
                               value="<?= htmlspecialchars((string) ($formData['dtFim'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="form-field">
                    <label for="descricao">Descrição</label>
                    <textarea id="descricao" name="descricao" rows="4"><?= htmlspecialchars((string) ($formData['descricao'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <div class="form-field">
                    <label for="link">Link</label>
                    <input type="text" id="link" name="link" maxlength="255"
                           value="<?= htmlspecialchars((string) ($formData['link'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
            <?php endif; ?>

            <h2>Agenda (exibição pública)</h2>
            <div class="c-form-grid c-form-grid--2">
                <div class="form-field">
                    <label for="nota">Nota (tooltip na agenda)</label>
                    <input type="text" id="nota" name="nota" maxlength="100"
                           placeholder="Ex.: Inscrições abertas até 10/03"
                           value="<?= htmlspecialchars((string) $notaVal, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-field">
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="ativo"   <?= $statusVal === 'ativo'   ? 'selected' : '' ?>>Ativo</option>
                        <option value="inativo" <?= $statusVal === 'inativo' ? 'selected' : '' ?>>Inativo</option>
                    </select>
                </div>
            </div>

            <div class="c-form-actions">
                <button type="submit" class="btn">💾 Salvar</button>
                <a href="/evt/evento.php" class="btn btn-secondary">Cancelar</a>
            </div>
        </form>

        <?php if ($modo === 'editar'): ?>
            <div class="evt-delete-box">
                <h2 class="u-mt-0">Apagar evento</h2>
                <?php $check = podeApagarEvento($tipoAtual, $idEvento); ?>
                <?php if ($check['ok']): ?>
                    <p class="muted u-mt-0">Esta ação remove o evento e todos os dados associados (definitivo).</p>
                    <form method="post" data-confirm="Tem certeza que deseja apagar este evento?&#10;&#10;Esta ação não pode ser desfeita.">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="apagar">
                        <button type="submit" class="btn btn-danger">🗑 Apagar evento</button>
                    </form>
                <?php else: ?>
                    <div class="alert alert-warning u-mb-0" role="alert">
                        <?= htmlspecialchars($check['motivo'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php
require_once __DIR__ . '/../lay/rodape.php';