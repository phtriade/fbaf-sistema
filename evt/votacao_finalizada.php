<?php
// =========================================================================
// /evt/votacao_finalizada.php — Votações encerradas (lista)
//
// Acesso: qualquer usuário logado (exigir_usuario)
//
// Bloco único de listagem:
//   - Descrição (20 primeiros caracteres)
//   - Data de encerramento (dtFim)
//   - Link para Relatório da Votação (campo ata — PDF)
//   - Link para Parecer da Auditoria (campo auditoria — PDF)
//
// Se o campo for NULL/vazio, o botão fica cinza e não clicável.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/fn_evento.php';

inicia_sessao();
exigir_usuario();

$hoje = date('Y-m-d');

// Busca votações encerradas (dtFim < hoje)
$finalizadas = [];
try {
    $stmt = db()->prepare(
        "SELECT ID, dtIni, dtFim, descricao, ata, auditoria
           FROM evt_votacao
          WHERE dtFim < :hoje
          ORDER BY dtFim DESC, ID DESC"
    );
    $stmt->execute([':hoje' => $hoje]);
    $finalizadas = $stmt->fetchAll();
} catch (PDOException $e) {
    app_log('[votacao_finalizada::lista] ' . $e->getMessage(), 'ERRO');
    $finalizadas = [];
}

$pageTitle = 'Votações Encerradas — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Votações Encerradas</h1>
            <p class="muted c-page-header__subtitle">
                Consulte os relatórios e pareceres das votações já finalizadas.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_votacao.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </div>
</section>

<section class="card">
    <h2 class="lay-secao-titulo">
        Votações finalizadas
        <span class="evt-contador">(<?= count($finalizadas) ?> item(ns))</span>
    </h2>

    <?php if (empty($finalizadas)): ?>
        <p class="muted u-m-0">Nenhuma votação encerrada.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Descrição</th>
                    <th class="u-w-130">Encerramento</th>
                    <th class="u-w-340 c-table-actions">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($finalizadas as $v):
                    $id    = (int) $v['ID'];
                    $desc  = trim((string) ($v['descricao'] ?? ''));
                    $descC = mb_strlen($desc) > 20 ? mb_substr($desc, 0, 20) . '…' : $desc;
                    $dtFim = !empty($v['dtFim']) ? date('d/m/Y', strtotime((string) $v['dtFim'])) : '—';
                    $ata   = trim((string) ($v['ata'] ?? ''));
                    $audit = trim((string) ($v['auditoria'] ?? ''));
                    $temAta   = ($ata !== '');
                    $temAudit = ($audit !== '');
                ?>
                    <tr>
                        <td class="evt-desc-cell" title="<?= htmlspecialchars($desc, ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($descC !== '' ? $descC : "Votação #$id", ENT_QUOTES, 'UTF-8') ?>
                        </td>
                        <td class="evt-dt"><?= htmlspecialchars($dtFim, ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="c-table-actions">
                            <div class="evt-acoes">
                                <?php if ($temAta): ?>
                                    <a href="<?= htmlspecialchars($ata, ENT_QUOTES, 'UTF-8') ?>"
                                       target="_blank" rel="noopener"
                                       class="evt-btn-icon">📄 Relatório da Votação</a>
                                <?php else: ?>
                                    <span class="evt-btn-icon disabled" title="Relatório ainda não disponível">
                                        📄 Relatório da Votação
                                    </span>
                                <?php endif; ?>

                                <?php if ($temAudit): ?>
                                    <a href="<?= htmlspecialchars($audit, ENT_QUOTES, 'UTF-8') ?>"
                                       target="_blank" rel="noopener"
                                       class="evt-btn-icon">🔍 Parecer da Auditoria</a>
                                <?php else: ?>
                                    <span class="evt-btn-icon disabled" title="Parecer ainda não disponível">
                                        🔍 Parecer da Auditoria
                                    </span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';