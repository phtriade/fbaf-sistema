<?php
// =========================================================================
// /lay/bloco_debitos.php — Lista de dívidas e multas pendentes
// Espera $debitos (array de debitosAbertos) e $csrf.
// =========================================================================
declare(strict_types=1);

if (empty($debitos)) return;
$hd = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<section class="card deb-card">
    <h2 class="deb-titulo">Dívidas e multas pendentes (<?= count($debitos) ?>)</h2>

    <?php foreach ($debitos as $d):
        $vencido = (string) $d['dtVencimento'] < date('Y-m-d');
    ?>
        <div class="deb-item">
            <div class="deb-dados">
                <strong><?= strtolower((string) $d['tipo']) === 'multa' ? 'Multa' : 'Dívida' ?>
                    — R$ <?= number_format((float) $d['valor'], 2, ',', '.') ?></strong>
                <span class="<?= $vencido ? 'deb-vencido' : '' ?>">
                    Vencimento: <?= $hd(date('d/m/Y', strtotime((string) $d['dtVencimento']))) ?><?= $vencido ? ' (vencido)' : '' ?>
                </span>
                <span><?= $hd($d['msg']) ?></span>
            </div>

            <?php if (!empty($d['invoiceUrl'])): ?>
                <a class="btn" href="<?= $hd($d['invoiceUrl']) ?>" target="_blank" rel="noopener">Pagar</a>
            <?php else: ?>
                <form method="post" target="_blank">
                    <input type="hidden" name="csrf" value="<?= $hd($csrf) ?>">
                    <input type="hidden" name="action" value="pagar_debito">
                    <input type="hidden" name="id" value="<?= (int) $d['ID'] ?>">
                    <button type="submit" class="btn">Pagar</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>
