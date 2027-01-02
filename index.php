<?php
// =========================================================================
// /index.php — Página Inicial Pública
// Federação Baiana de Arco e Flecha - FBAF
// Colaboradores:
// - Paulo Henrique Merlino
// Criado em: 01/01/2027
// Versão: 1.0.0
// github: https://github.com/phtriade/fbaf-sistema
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';
require_once __DIR__ . '/sys/fn_site.php';

inicia_sessao();

$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// Rolagem: lista os arquivos da pasta e embaralha a cada visita
$imagens = array_map(static fn($n) => siteImgUrl('rolagem', $n), siteRolagemArquivos());
shuffle($imagens);

$temDestaque   = is_file(SITE_DESTAQUE_DIR . 'destaque.jpg');
$destaqueUrl   = $temDestaque ? siteImgUrl('destaque', 'destaque.jpg') : '';
$destaqueTexto = siteDestaqueTexto();

$pageTitle   = 'FBAF — Federação Baiana de Arco e Flecha';
$activeNav   = 'inicio';
$layCssExtra = ['layout_site_index'];
$layJsExtra  = ['layout_site_index'];
require_once __DIR__ . '/lay/cabecalho_pub.php';
?>

<div class="inicio">

    <?php if (!empty($imagens)): ?>
    <!-- Bloco 1: rolagem de imagens (2:1) -->
    <section class="rolagem" aria-label="Fotos">
        <div class="rolagem-trilho" data-rolagem>
            <?php foreach ($imagens as $url): ?>
                <div class="rolagem-item"><img src="<?= $h($url) ?>" alt=""></div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <div class="inicio-linha<?= $temDestaque ? '' : ' sem-destaque' ?>">

        <?php if ($temDestaque): ?>
        <!-- Bloco 2: destaque do mês -->
        <section class="card destaque">
            <h2>DESTAQUE</h2>
            <img class="destaque-foto" src="<?= $h($destaqueUrl) ?>" alt="Destaque do mês">
            <button type="button" class="destaque-mais" data-abrir-destaque>Ver +</button>
        </section>

        <dialog class="destaque-dialog" id="dlg-destaque" aria-labelledby="tit-destaque">
            <h2 id="tit-destaque">Destaque</h2>
            <img src="<?= $h($destaqueUrl) ?>" alt="">
            <?php if ($destaqueTexto !== ''): ?>
                <p><?= nl2br($h($destaqueTexto)) ?></p>
            <?php endif; ?>
            <button type="button" class="btn btn-secondary" data-dialog-close="dlg-destaque">Fechar</button>
        </dialog>
        <?php endif; ?>

        <!-- Bloco 3: a federação -->
        <section class="card sobre">
            <h1>Federação Baiana de Arco e Flecha</h1>
            <p>A Federação Baiana de Arco e Flecha (FBAF) é uma associação esportiva responsável pela prática do Tiro com Arco no estado da Bahia, tanto na modalidade esportiva, tal como meio educacional e também como ferramenta de inclusão social.</p>
            <p>A FBAF é filiada à Confederação Brasileira de Tiro com Arco (CBTARCO), vinculada à Superintendência de Esportes da Bahia (SUDESB) e a entidades municipais do esporte baiano.</p>
        </section>
    </div>
</div>

<?php
require_once __DIR__ . '/lay/rodape.php';
