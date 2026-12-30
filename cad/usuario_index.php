<?php
// =========================================================================
// /cad/usuario_index.php — Área inicial do filiado
//
// Regra de exibição:
//   - Master → APENAS grid 2×3 administrativo (opcoes_sistema())
//   - Visitante puro (acessFiliado='Visitante' sem diretoria):
//        apenas 2 botões — Federação e Pagamentos
//   - Filiado/Competidor (ou Visitante com diretoria):
//        6 botões — Federação, Pagamentos, Agenda, Documentos,
//        Conquistas, Votação
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/fn_usuario.php';

exigir_usuario();

$id   = usuario_id();
$user = $id !== null ? getUsuario($id) : false;

$nomeExibir = usuario_nome() ?? 'Filiado';
if ($user !== false && !empty($user['curto'])) {
    $nomeExibir = $user['curto'];
}

$hora = (int) date('G');
if ($hora >= 5 && $hora < 12) {
    $saudacao = 'Bom dia';
} elseif ($hora >= 12 && $hora < 18) {
    $saudacao = 'Boa tarde';
} else {
    $saudacao = 'Boa noite';
}

$ehMaster    = is_master();
$ehVisitante = !$ehMaster && eh_visitante();

$alertasClube = [];
if (!$ehMaster && is_gestor_clube()) {
    $a = usuario_acessos();
    if ($a !== null && $a['idClube'] !== null) {
        $alertasClube = alertas_clube($a['idClube']);
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Área do filiado — FBAF';
$activeNav = 'inicio';

// -------------------------------------------------------------------------
// Avisos da home: urgente → importante → notícia
// Filtro: até 30 dias. Exibe no máximo 5; o restante fica oculto
// (revelado pelo botão "Ver todos avisos").
// -------------------------------------------------------------------------
require_once __DIR__ . '/../sys/fn_avisos.php';

$avisos = ['urgente' => [], 'importante' => [], 'noticia' => []];
if (usuario_logado()) {
    $avisosDir = avisosParaIndex();
    $avisosSis = avisosSistemaParaUsuario((int) usuario_id());
    $avisos = [
        'urgente'    => array_merge($avisosDir['urgente'],    $avisosSis['urgente']),
        'importante' => array_merge($avisosDir['importante'], $avisosSis['importante']),
        'noticia'    => array_merge($avisosDir['noticia'],    $avisosSis['noticia']),
    ];
}

$AVISO_DIAS = 30;
$AVISO_MAX  = 5;
$avisoCorte = date('Y-m-d', strtotime("-{$AVISO_DIAS} days"));

$avisosCategorias = ['urgente', 'importante', 'noticia'];
$avisosRecentes   = [];

foreach ($avisosCategorias as $cat) {
    foreach ($avisos[$cat] as $a) {
        // Se o aviso tiver data, aplica o filtro de 30 dias; senão, sempre entra
        $dt = '';
        foreach (['dt', 'dtIni', 'dtCriacao', 'data', 'dtPublicacao'] as $campoDt) {
            if (!empty($a[$campoDt])) {
                $dt = substr((string) $a[$campoDt], 0, 10);
                break;
            }
        }
        if ($dt !== '' && $dt < $avisoCorte) continue;

        $item = $a;
        $item['_cat'] = $cat;
        $avisosRecentes[] = $item;
    }
}

$avisosVisiveis = array_slice($avisosRecentes, 0, $AVISO_MAX);
$avisosOcultos  = array_slice($avisosRecentes, $AVISO_MAX);
$avisosTotal    = count($avisosRecentes);
$avisosTemMais  = count($avisosOcultos) > 0;

// Cabeçalho
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card c-container c-container--md c-container--center">
    <div class="u-flex u-flex-between u-flex-align-start u-gap-12">
        <div class="u-flex-1"></div>
        <h1 class="u-m-0 u-flex-2"><?= htmlspecialchars($saudacao, ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($nomeExibir, ENT_QUOTES, 'UTF-8') ?>!</h1>
        <div class="u-flex-1 u-text-right">
            <a href="/index.php" class="btn btn-secondary btn-sm">← Início</a>
        </div>
    </div>
</section>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?> c-container c-container--md u-mt-16" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<?php if ($ehMaster): ?>

    <section class="card c-container c-container--md c-container--center u-mt-24">
        <h2 class="u-mt-0">Sistema — Master</h2>
        <p class="muted u-mb-0">Acesso administrativo do sistema.</p>
    </section>

    <nav class="btn-grid" aria-label="Menu Master">
        <?php foreach (opcoes_sistema() as $op): ?>
            <a href="<?= htmlspecialchars($op['pagina'], ENT_QUOTES, 'UTF-8') ?>" class="btn">
                <span class="btn-icon" aria-hidden="true"><?= htmlspecialchars($op['icone'], ENT_QUOTES, 'UTF-8') ?></span>
                <?= htmlspecialchars($op['rotulo'], ENT_QUOTES, 'UTF-8') ?>
            </a>
        <?php endforeach; ?>
    </nav>

<?php else: ?>

    <?php if (!empty($alertasClube)): ?>
        <div class="c-container c-container--md u-mt-16">
            <?php foreach ($alertasClube as $alerta): ?>
                <div class="alert alert-<?= htmlspecialchars((string) ($alerta['tipo'] ?? 'warning'), ENT_QUOTES, 'UTF-8') ?>" role="alert">
                    <?= htmlspecialchars((string) ($alerta['texto'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

<?php if ($avisosTotal > 0): ?>
<section class="card c-container c-container--md">
    <div class="aviso-lista" id="aviso-lista">
        <?php foreach ($avisosVisiveis as $a): ?>
            <div class="aviso aviso-<?= htmlspecialchars((string) $a['_cat'], ENT_QUOTES, 'UTF-8') ?>">
                <?= nl2br(htmlspecialchars((string) ($a['texto'] ?? ''), ENT_QUOTES, 'UTF-8')) ?>
            </div>
        <?php endforeach; ?>

        <?php foreach ($avisosOcultos as $a): ?>
            <div class="aviso aviso-<?= htmlspecialchars((string) $a['_cat'], ENT_QUOTES, 'UTF-8') ?> aviso-oculto">
                <?= nl2br(htmlspecialchars((string) ($a['texto'] ?? ''), ENT_QUOTES, 'UTF-8')) ?>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($avisosTemMais): ?>
        <div class="u-mt-10 u-text-center">
            <button type="button"
                    class="btn btn-secondary btn-sm"
                    id="btn-ver-todos-avisos"
                    onclick="cadAlternarAvisos(this)">Ver todos avisos</button>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>

    <nav class="btn-grid" aria-label="Ações principais">
        <a href="/cad/usuario_federacao.php" class="btn">
            <span class="btn-icon" aria-hidden="true">🏛️</span>
            Federação
        </a>
        <a href="/cad/usuario_pagamento.php" class="btn">
            <span class="btn-icon" aria-hidden="true">💰</span>
            Pagamentos
        </a>

        <?php if (!$ehVisitante): ?>
            <a href="/cad/usuario_agenda.php" class="btn">
                <span class="btn-icon" aria-hidden="true">📅</span>
                Agenda
            </a>
            <a href="/cad/usuario_doc.php" class="btn">
                <span class="btn-icon" aria-hidden="true">📄</span>
                Documentos
            </a>
            <a href="/cad/usuario_conquista.php" class="btn">
                <span class="btn-icon" aria-hidden="true">🏆</span>
                Conquistas
            </a>
            <a href="/cad/usuario_votacao.php" class="btn">
                <span class="btn-icon" aria-hidden="true">🗳️</span>
                Votação
            </a>
        <?php endif; ?>
    </nav>

<?php endif; ?>

<?php
require_once __DIR__ . '/../lay/rodape.php';
