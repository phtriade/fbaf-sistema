<?php
// =========================================================================
// /evt/votacao.php — Tela de Votação
//
// Acesso: usuário logado (tipo 'usuario'), dentro do prazo (dtIni..dtFim),
// respeitando evt_votacao.acesso ('aberto', 'atleta', 'diretoria') e
// regularidade ativa (para 'atleta' exige Ativo; para os demais, bloqueia
// quem estiver Inativo/Pendente conforme regra geral).
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/fn_evento.php';

inicia_sessao();
exigir_usuario();

$idUsuario = (int) usuario_id();
$idEvento  = isset($_GET['idEvento']) ? (int) $_GET['idEvento'] : 0;

if ($idEvento <= 0) {
    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Votação inválida.'];
    header('Location: /cad/usuario_votacao.php', true, 303);
    exit;
}

// =========================================================================
// Carrega a votação
// =========================================================================
$votacao = getVotacao($idEvento);
if ($votacao === false) {
    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Votação não encontrada.'];
    header('Location: /cad/usuario_votacao.php', true, 303);
    exit;
}

$hoje = date('Y-m-d');
if ($hoje < (string) $votacao['dtIni']) {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Esta votação ainda não começou.'];
    header('Location: /cad/usuario_votacao.php', true, 303);
    exit;
}
if ($hoje > (string) $votacao['dtFim']) {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'O prazo desta votação já encerrou.'];
    header('Location: /cad/usuario_votacao.php', true, 303);
    exit;
}

// =========================================================================
// Verifica permissão de acesso (acesso + regularidade)
// =========================================================================
function _vot_tela_podeAcessar(int $idUsuario, array $votacao): bool
{
    $acesso = strtolower(trim((string) ($votacao['acesso'] ?? 'aberto')));
    if ($acesso === 'aberto' || $acesso === '') return true;

    try {
        $stmt = db()->prepare(
            'SELECT acessFiliado, acessDiretoria, regularidade
               FROM cad_usuario
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $idUsuario]);
        $u = $stmt->fetch();
        if ($u === false) return false;

        if ($acesso === 'atleta') {
            $filiado = (string) ($u['acessFiliado'] ?? '');
            $reg     = (string) ($u['regularidade'] ?? '');
            return ($filiado === 'Competidor') && ($reg === 'Ativo');
        }
        if ($acesso === 'diretoria') {
            $dir = (string) ($u['acessDiretoria'] ?? 'Não');
            return $dir !== '' && $dir !== 'Não';
        }
    } catch (PDOException $e) {
        app_log('[votacao::_vot_tela_podeAcessar] ' . $e->getMessage(), 'ERRO');
    }
    return false;
}

if (!_vot_tela_podeAcessar($idUsuario, $votacao)) {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Você não tem permissão para votar nesta votação.'];
    header('Location: /cad/usuario_votacao.php', true, 303);
    exit;
}

if (!tem_regularidade_ativa()) {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Sua regularidade financeira não está ativa. Regularize para votar.'];
    header('Location: /cad/usuario_votacao.php', true, 303);
    exit;
}

// =========================================================================
// Verifica se já votou
// =========================================================================
function _vot_tela_jaVotou(int $idUsuario, int $idEvento): bool
{
    try {
        $stmt = db()->prepare(
            'SELECT 1 FROM evt_votacao_registro
              WHERE idUsuario = :u AND idEvento = :e LIMIT 1'
        );
        $stmt->execute([':u' => $idUsuario, ':e' => $idEvento]);
        return $stmt->fetch() !== false;
    } catch (PDOException $e) {
        app_log('[votacao::_vot_tela_jaVotou] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

if (_vot_tela_jaVotou($idUsuario, $idEvento)) {
    $_SESSION['flash'] = ['tipo' => 'info', 'texto' => 'Você já registrou seu voto nesta votação.'];
    header('Location: /cad/usuario_votacao.php', true, 303);
    exit;
}

// =========================================================================
// CSRF
// =========================================================================
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// =========================================================================
// POST — registrar voto
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /evt/votacao.php?idEvento=' . $idEvento, true, 303);
        exit;
    }

    $sistema = strtolower(trim((string) ($votacao['sistema'] ?? 'simples')));
    $numVotosPermitidos = max(1, min(10, (int) ($votacao['numVotos'] ?? 1)));
    $opcoes = [];
    for ($i = 1; $i <= 9; $i++) {
        $txt = trim((string) ($votacao['opcao' . $i] ?? ''));
        if ($txt !== '') $opcoes[$i] = $txt;
    }

    $votos = array_fill(1, 9, null);
    $erros = [];

    if ($sistema === 'simples' || $sistema === 'qualitativo') {
        $escolha = (int) ($_POST['voto_unico'] ?? 0);
        if (!isset($opcoes[$escolha])) {
            $erros[] = 'Selecione uma opção para votar.';
        } else {
            $votos[$escolha] = 'S';
        }
    } elseif ($sistema === 'multiplo') {
        $selecionadas = $_POST['votos_multi'] ?? [];
        if (!is_array($selecionadas)) $selecionadas = [];
        $selecionadas = array_map('intval', $selecionadas);
        $selecionadas = array_values(array_unique($selecionadas));
        $validas = array_values(array_filter($selecionadas, static fn($i) => isset($opcoes[$i])));
        if (empty($validas)) {
            $erros[] = 'Selecione pelo menos uma opção.';
        } elseif (count($validas) > $numVotosPermitidos) {
            $erros[] = "Você pode selecionar no máximo {$numVotosPermitidos} opção(ões).";
        } else {
            foreach ($validas as $i) $votos[$i] = 'S';
        }
    } elseif ($sistema === 'aprovacao') {
        foreach ($opcoes as $i => $txt) {
            $val = (string) ($_POST['voto_aprov_' . $i] ?? 'abster');
            if (!in_array($val, ['S', 'N', 'abster'], true)) $val = 'abster';
            $votos[$i] = ($val === 'abster') ? null : $val;
        }
        $temAlgum = false;
        foreach ($votos as $v) {
            if ($v !== null) { $temAlgum = true; break; }
        }
        if (!$temAlgum) {
            $erros[] = 'Você precisa votar em pelo menos uma opção (Aprovo ou Reprovo).';
        }
    } else {
        $erros[] = 'Sistema de votação inválido.';
    }

    if (!empty($erros)) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => implode(' ', $erros)];
        header('Location: /evt/votacao.php?idEvento=' . $idEvento, true, 303);
        exit;
    }

    $dados = [
        'idEvento'  => $idEvento,
        'idUsuario' => $idUsuario,
        'idClube'   => null,
        'voto1'     => $votos[1],
        'voto2'     => $votos[2],
        'voto3'     => $votos[3],
        'voto4'     => $votos[4],
        'voto5'     => $votos[5],
        'voto6'     => $votos[6],
        'voto7'     => $votos[7],
        'voto8'     => $votos[8],
        'voto9'     => $votos[9],
    ];

    if (_vot_tela_jaVotou($idUsuario, $idEvento)) {
        $_SESSION['flash'] = ['tipo' => 'info', 'texto' => 'Você já registrou seu voto nesta votação.'];
        header('Location: /cad/usuario_index.php', true, 303);
        exit;
    }

    $idReg = gravaVotacaoRegistro($dados);
    if ($idReg === false) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível registrar o voto. Tente novamente.'];
        header('Location: /evt/votacao.php?idEvento=' . $idEvento, true, 303);
        exit;
    }

    @gravaLog($idUsuario, null, 'VOTO_NEW', "Voto registrado ID $idReg (votação $idEvento)");
    $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Voto registrado com sucesso!'];
    header('Location: /cad/usuario_index.php', true, 303);
    exit;
}

// =========================================================================
// Dados para renderização
// =========================================================================
$opcoesAtivas = [];
for ($i = 1; $i <= 9; $i++) {
    $txt = trim((string) ($votacao['opcao' . $i] ?? ''));
    if ($txt !== '') {
        $opcoesAtivas[$i] = $txt;
    }
}

$sistema = strtolower(trim((string) ($votacao['sistema'] ?? 'simples')));
$sistemaLabels = [
    'simples'     => 'Maioria Simples',
    'qualitativo' => 'Maioria Qualitativa',
    'multiplo'    => 'Seleção Múltipla',
    'aprovacao'   => 'Aprovação/Reprovação',
];
$sistemaLabel = $sistemaLabels[$sistema] ?? ucfirst($sistema);

$numVotosPermitidos = max(1, min(10, (int) ($votacao['numVotos'] ?? 1)));
$dtFimFmt = !empty($votacao['dtFim']) ? date('d/m/Y', strtotime((string) $votacao['dtFim'])) : '—';
$descricao = trim((string) ($votacao['descricao'] ?? ''));

$pageTitle = 'Votação — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title"><?= htmlspecialchars($descricao !== '' ? $descricao : "Votação #$idEvento", ENT_QUOTES, 'UTF-8') ?></h1>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </div>
</section>

<section class="card">
    <h2 class="u-mt-0">Informações da Votação</h2>
    <div class="vot-info-grid">
        <div class="vot-info-linha">
            <strong>Descrição:</strong>
            <span><?= nl2br(htmlspecialchars($descricao !== '' ? $descricao : '—', ENT_QUOTES, 'UTF-8')) ?></span>
        </div>
        <div class="vot-info-linha">
            <strong>Prazo final para votar:</strong>
            <span><?= htmlspecialchars($dtFimFmt, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="vot-info-linha">
            <strong>Sistema de votação:</strong>
            <span><?= htmlspecialchars($sistemaLabel, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    </div>
</section>

<section class="card">
    <h2 class="u-mt-0">Opções</h2>

    <form method="post" id="form-voto">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

        <div class="vot-opcoes-lista">
            <?php foreach ($opcoesAtivas as $idx => $txt): ?>
                <div class="vot-opcao-item">
                    <div class="vot-opcao-foto" aria-hidden="true">Sem Foto</div>

                    <div class="vot-opcao-controle">
                        <?php if ($sistema === 'simples' || $sistema === 'qualitativo'): ?>
                            <input type="radio" id="op-<?= $idx ?>" name="voto_unico" value="<?= $idx ?>">
                        <?php elseif ($sistema === 'multiplo'): ?>
                            <input type="checkbox" id="op-<?= $idx ?>" name="votos_multi[]" value="<?= $idx ?>">
                        <?php elseif ($sistema === 'aprovacao'): ?>
                            <div class="vot-switch-group" role="radiogroup" aria-label="Voto para <?= htmlspecialchars($txt, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="radio" id="ap-<?= $idx ?>-s" name="voto_aprov_<?= $idx ?>" value="S">
                                <label for="ap-<?= $idx ?>-s" class="aprovo">Aprovo</label>

                                <input type="radio" id="ap-<?= $idx ?>-n" name="voto_aprov_<?= $idx ?>" value="N">
                                <label for="ap-<?= $idx ?>-n" class="reprovo">Reprovo</label>

                                <input type="radio" id="ap-<?= $idx ?>-a" name="voto_aprov_<?= $idx ?>" value="abster" checked>
                                <label for="ap-<?= $idx ?>-a">Me Abstenho</label>
                            </div>
                        <?php endif; ?>
                    </div>

                    <label class="vot-opcao-texto" for="op-<?= $idx ?>">
                        <?= htmlspecialchars($txt, ENT_QUOTES, 'UTF-8') ?>
                    </label>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($sistema === 'multiplo'): ?>
            <p class="vot-dica">
                Você pode selecionar até <strong><?= (int) $numVotosPermitidos ?></strong> opção(ões).
            </p>
        <?php elseif ($sistema === 'qualitativo'): ?>
            <p class="vot-dica">
                Opções binárias — a mudança de situação exige 2/3 dos votos válidos.
            </p>
        <?php elseif ($sistema === 'aprovacao'): ?>
            <p class="vot-dica">
                Para cada opção, escolha <strong>Aprovo</strong>, <strong>Reprovo</strong> ou <strong>Me Abstenho</strong>.
                Abstenções não entram no cômputo.
            </p>
        <?php endif; ?>

        <div class="c-form-actions u-flex-end">
            <a href="/cad/usuario_index.php" class="btn btn-secondary">Cancelar</a>
            <button type="submit" class="btn">💾 Salvar voto</button>
        </div>
    </form>
</section>

<?php if ($sistema === 'multiplo'): ?>
<script>
window.EVT_VOTACAO_MAX_SELECAO = <?= (int) $numVotosPermitidos ?>;
</script>
<?php endif; ?>

<?php
require_once __DIR__ . '/../lay/rodape.php';