<?php
// =========================================================================
// /cad/clube_index.php — Área inicial do clube
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/fn_clube.php';

exigir_clube();

$id    = usuario_id();
$clube = $id !== null ? getClube($id) : false;

$nomeExibir = usuario_nome() ?? 'Clube';
if ($clube !== false && !empty($clube['curto'])) {
    $nomeExibir = $clube['curto'];
}

// Saudação conforme a hora do dia
$hora = (int) date('G');
if ($hora >= 5 && $hora < 12) {
    $saudacao = 'Bom dia';
} elseif ($hora >= 12 && $hora < 18) {
    $saudacao = 'Boa tarde';
} else {
    $saudacao = 'Boa noite';
}

// Alertas do clube
$alertasClube = $id !== null ? alertas_clube($id) : [];

$pageTitle = 'Área do clube — FBAF';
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
    <a href="/cad/clube_inscritos.php" class="btn">
        <span class="btn-icon" aria-hidden="true">📝</span>
        Inscrições
    </a>
    <a href="/cad/clube_pagamento.php" class="btn">
        <span class="btn-icon" aria-hidden="true">💰</span>
        Pagamentos
    </a>
    <a href="/cad/clube_integrantes.php" class="btn">
        <span class="btn-icon" aria-hidden="true">👥</span>
        Integrantes
    </a>
    <a href="/cad/clube_transfer.php" class="btn">
        <span class="btn-icon" aria-hidden="true">🔄</span>
        Transferência
    </a>
    <a href="/cad/clube_perfil.php" class="btn">
        <span class="btn-icon" aria-hidden="true">⚙️</span>
        Perfil do Clube
    </a>
</nav>

<?php
require_once __DIR__ . '/../lay/rodape.php';
