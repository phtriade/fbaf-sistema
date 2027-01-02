<?php
// =========================================================================
// /site_fed_dirigentes.php — Federação: Dirigentes
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';
require_once __DIR__ . '/sys/fn_cargo.php';

inicia_sessao();

$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$porCargo = [];
$comites  = [];
$erro     = false;
try {
    foreach (cargoOcupantes() as $u) {
        $porCargo[$u['cargo']][] = $u;
        if (cargoEhComite($u['cargo'])) $comites[$u['cargo']] = $u['cargo'];
    }
} catch (PDOException $e) {
    app_log('[site_fed_dirigentes] ' . $e->getMessage(), 'ERRO');
    $erro = true;
}
ksort($comites);

$grupos = [
    'Presidência'     => ['Presidente', 'Vice-Presidente'],
    'Diretoria'       => ['Dir. Administrativa', 'Dir. Finanças e Patrimônio', 'Dir. Técnica', 'Dir. Marketing'],
    'Conselho Fiscal' => ['Conselho Fiscal'],
    'Comitês'         => array_values($comites) ?: [CARGO_COMITE],
];

$pageTitle   = 'Dirigentes — Federação — FBAF';
$activeNav   = 'site_federacao';
$fedAtivo    = 'dirigentes';
$layCssExtra = ['layout_site_federacao'];
require_once __DIR__ . '/lay/cabecalho_pub.php';
require_once __DIR__ . '/lay/menu_federacao.php';
?>

<section class="card fed-bloco">
    <?php if ($erro): ?>
        <p class="muted">Não foi possível carregar os dirigentes agora.</p>
    <?php else: foreach ($grupos as $titulo => $cargos): ?>
        <h2 class="dir-grupo"><?= $h($titulo) ?></h2>
        <table class="dir-tabela">
            <?php foreach ($cargos as $cargo):
                foreach ($porCargo[$cargo] ?? [null] as $u):
                    $foto  = (string) ($u['foto'] ?? '');
                    // só usa a foto se o arquivo existir no servidor
                    $temFoto = $foto !== '' && str_starts_with($foto, '/cad/foto/') && is_file(__DIR__ . $foto);
                    $email = cargoEmail($cargo);
            ?>
                <tr>
                    <td class="dir-cargo"><?= $h($cargo) ?></td>
                    <td class="dir-foto">
                        <?php if ($temFoto): ?>
                            <img src="<?= $h($foto) ?>" alt="">
                        <?php else: ?>
                            <span aria-hidden="true">👤</span>
                        <?php endif; ?>
                    </td>
                    <td class="dir-nome<?= $u === null ? ' dir-vago' : '' ?>"><?= $u === null ? 'Cargo Vago' : $h($u['nome']) ?></td>
                    <td class="dir-email"><a href="mailto:<?= $h($email) ?>"><?= $h($email) ?></a></td>
                </tr>
            <?php endforeach; endforeach; ?>
        </table>
    <?php endforeach; endif; ?>
</section>

<?php
require_once __DIR__ . '/lay/rodape.php';
