<?php
// =========================================================================
// /site_clube.php — Clubes filiados à FBAF (página pública)
//
// Mostra apenas clubes com regularidade 'Ativo', em ordem aleatória
// a cada visita, para não favorecer nenhum clube.
// CSS: /lay/layout_site_clube.css   JS: /lay/layout_site_clube.js
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';
require_once __DIR__ . '/cad/fn_clube.php';

inicia_sessao();

const RESUMO_MAX = 50;

$clubes = listaClubesPublicos();
shuffle($clubes);

$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$pageTitle   = 'Clubes — FBAF';
$activeNav   = 'site_clube';
$layCssExtra = ['layout_site_clube'];
$layJsExtra  = ['layout_site_clube'];
require_once __DIR__ . '/lay/cabecalho_pub.php';
?>
<!-- Ícones (Font Awesome) -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<div class="clubes-pagina">
    <h1>Onde praticar tiro com arco na Bahia</h1>
    <p class="muted">Clubes filiados à FBAF com situação regular.</p>

    <?php if (empty($clubes)): ?>
        <p class="muted">Nenhum clube para exibir no momento.</p>
    <?php endif; ?>

    <div class="clubes-grid">
        <?php foreach ($clubes as $c):
            $id     = (int) $c['ID'];
            $desc   = trim((string) ($c['descricao'] ?? ''));
            $longa  = mb_strlen($desc) > RESUMO_MAX;
            $resumo = $longa ? rtrim(mb_substr($desc, 0, RESUMO_MAX)) . '…' : $desc;
            $fone   = preg_replace('/\D/', '', (string) ($c['telefone'] ?? ''));
            $insta  = (string) ($c['instagram'] ?? '');
            $email  = (string) ($c['email'] ?? '');
            $logo   = (string) ($c['logo'] ?? '');
            $sigla  = trim((string) ($c['curto'] ?? '')) ?: mb_substr((string) $c['nome'], 0, 2);
            $ano    = (int) substr((string) ($c['dtFundacao'] ?? ''), 0, 4); // só o ano
        ?>
        <article class="clube-card">
            <?php if ($logo !== ''): ?>
                <img class="clube-logo" src="<?= $h($logo) ?>" alt="Logo <?= $h($c['nome']) ?>">
            <?php else: ?>
                <div class="clube-logo clube-logo-vazia" aria-hidden="true"><?= $h($sigla) ?></div>
            <?php endif; ?>

            <h2><?= $h($c['nome']) ?></h2>

            <div class="clube-contatos">
                <?php if ($fone !== ''): ?>
                    <a class="ct-whats" href="https://wa.me/55<?= $h($fone) ?>" target="_blank" rel="noopener" title="WhatsApp" aria-label="WhatsApp de <?= $h($c['nome']) ?>"><i class="fa-brands fa-whatsapp" aria-hidden="true"></i></a>
                <?php endif; ?>
                <?php if ($insta !== ''): ?>
                    <a class="ct-insta" href="https://www.instagram.com/<?= $h(rawurlencode($insta)) ?>/" target="_blank" rel="noopener" title="Instagram" aria-label="Instagram de <?= $h($c['nome']) ?>"><i class="fa-brands fa-instagram" aria-hidden="true"></i></a>
                <?php endif; ?>
                <?php if ($email !== ''): ?>
                    <a class="ct-email" href="mailto:<?= $h($email) ?>" title="E-mail" aria-label="E-mail de <?= $h($c['nome']) ?>"><i class="fa-solid fa-envelope" aria-hidden="true"></i></a>
                <?php endif; ?>
            </div>

            <?php if (!empty($c['municipio'])): ?>
                <p class="clube-sede"><strong>Sede:</strong> <?= $h($c['municipio']) ?></p>
            <?php endif; ?>

            <?php if ($desc !== ''): ?>
                <p class="clube-resumo">
                    <?= $h($resumo) ?>
                    <?php if ($longa): ?>
                        <button type="button" class="clube-mais" data-abrir-clube="dlg-clube-<?= $id ?>">Ver +</button>
                    <?php endif; ?>
                </p>
            <?php endif; ?>

            <?php if ($longa): ?>
                <dialog class="clube-dialog" id="dlg-clube-<?= $id ?>" aria-labelledby="tit-clube-<?= $id ?>">
                    <?php if ($logo !== ''): ?>
                        <img class="clube-dialog-logo" src="<?= $h($logo) ?>" alt="">
                    <?php endif; ?>
                    <h2 id="tit-clube-<?= $id ?>"><?= $h($c['nome']) ?></h2>
                    <?php if (!empty($c['municipio'])): ?>
                        <p class="clube-dialog-info"><strong>Sede:</strong> <?= $h($c['municipio']) ?></p>
                    <?php endif; ?>
                    <?php if ($ano > 0): ?>
                        <p class="clube-dialog-info"><strong>Fundação:</strong> <?= $ano ?></p>
                    <?php endif; ?>
                    <p class="clube-dialog-texto"><?= nl2br($h($desc)) ?></p>
                    <button type="button" class="btn btn-secondary" data-dialog-close="dlg-clube-<?= $id ?>">Fechar</button>
                </dialog>
            <?php endif; ?>
        </article>
        <?php endforeach; ?>
    </div>
</div>

<?php
require_once __DIR__ . '/lay/rodape.php';
