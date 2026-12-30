<?php
// =========================================================================
// /cad/usuario_votacao.php — Votação do filiado
//
// Acesso: filiado, competidor ou diretoria (Visitante é redirecionado).
//
// - Bloco 1: Votações em andamento (dtIni <= hoje <= dtFim)
// - Bloco 2: Votações já ocorridas no ano vigente (dtFim < hoje)
// - Submenu: "Visualizar Resultados" (apenas Presidência) e
//            "Resultados Anteriores" → /evt/votacao_finalizada.php
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';

inicia_sessao();
exigir_usuario();

if (eh_visitante()) {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'A área de Votação é restrita a filiados.'];
    header('Location: /cad/usuario_index.php', true, 303);
    exit;
}

$idUsuario  = (int) usuario_id();
$podeVotar  = tem_regularidade_ativa();
$hoje       = date('Y-m-d');
$anoVigente = (int) date('Y');

$ehPresidencia = (opcao_diretoria_atual() === 'Presidencia');

// =========================================================================
// Helper de permissão de acesso à votação
// =========================================================================
function _vot_podeAcessar(int $idUsuario, array $votacao): bool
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
        app_log('[usuario_votacao::_vot_podeAcessar] ' . $e->getMessage(), 'ERRO');
    }
    return false;
}

// =========================================================================
// Bloco 1: Votações em andamento
// =========================================================================
$votacoesAndamento = [];
try {
    $stmt = db()->prepare(
        "SELECT ID, dtIni, dtFim, descricao, ata, auditoria, acesso
           FROM evt_votacao
          WHERE dtIni <= :hoje1
            AND dtFim >= :hoje2
          ORDER BY dtIni DESC, ID DESC"
    );
    $stmt->execute([':hoje1' => $hoje, ':hoje2' => $hoje]);
    $votacoesAndamento = $stmt->fetchAll();
} catch (PDOException $e) {
    app_log('[usuario_votacao/andamento] ' . $e->getMessage(), 'ERRO');
}

// =========================================================================
// Bloco 2: Votações já ocorridas no ano vigente
// =========================================================================
$votacoesAnteriores = [];
try {
    $stmt = db()->prepare(
        "SELECT ID, dtIni, dtFim, descricao, ata, auditoria, acesso
           FROM evt_votacao
          WHERE dtFim < :hoje
            AND YEAR(dtIni) = :ano
          ORDER BY dtFim DESC, ID DESC"
    );
    $stmt->execute([':hoje' => $hoje, ':ano' => $anoVigente]);
    $votacoesAnteriores = $stmt->fetchAll();
} catch (PDOException $e) {
    app_log('[usuario_votacao/anteriores] ' . $e->getMessage(), 'ERRO');
}

// =========================================================================
// Verifica votos registrados do usuário
// =========================================================================
$todosIds = [];
foreach (array_merge($votacoesAndamento, $votacoesAnteriores) as $v) {
    $todosIds[] = (int) $v['ID'];
}
$todosIds = array_values(array_unique($todosIds));

$votosRegistrados = [];
if (!empty($todosIds)) {
    try {
        $in = implode(',', array_fill(0, count($todosIds), '?'));
        $stmt = db()->prepare(
            "SELECT idEvento
               FROM evt_votacao_registro
              WHERE idUsuario = ?
                AND idEvento IN ($in)"
        );
        $stmt->execute(array_merge([$idUsuario], $todosIds));
        while ($row = $stmt->fetch()) {
            $votosRegistrados[(int) $row['idEvento']] = true;
        }
    } catch (PDOException $e) {
        app_log('[usuario_votacao/votos] ' . $e->getMessage(), 'ERRO');
    }
}

$pageTitle = 'Votação — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<style>
    .lay-submenu { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 12px; }
    .lay-card {
        border: 1px solid #e5e7eb; border-radius: 8px; padding: 14px 16px;
        margin-bottom: 12px; background: #fff;
    }
    .lay-card:last-child { margin-bottom: 0; }
    .lay-card h3 { margin: 0 0 6px; font-size: 1rem; color: #1e3a5f; }
    .lay-periodo { font-size: .82rem; color: #64748b; margin: 0 0 8px; }
    .lay-btn {
        display: inline-flex; align-items: center; gap: 6px;
        padding: 6px 14px; border-radius: 6px; font-size: .85rem; font-weight: 600;
        background: #b45309; color: #fff; border: 1px solid transparent;
        text-decoration: none; cursor: pointer;
    }
    .lay-btn:hover { background: #92400e; text-decoration: none; }
    .lay-registrado {
        display: inline-block; font-size: .82rem; color: #065f46;
        background: #d1fae5; border: 1px solid #86efac;
        padding: 4px 12px; border-radius: 6px; font-weight: 600;
    }
    .lay-bloqueado {
        display: inline-block; font-size: .82rem; color: #92400e;
        background: #fef3c7; border: 1px solid #fde68a;
        padding: 4px 12px; border-radius: 6px; font-weight: 600;
    }
</style>

<section class="card">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap;">
        <div style="flex:1; min-width:200px;">
            <h1 style="margin-bottom:4px;">Votação</h1>
            <p class="muted" style="margin:0;">
                Participe das votações em andamento e consulte as já realizadas em <?= $anoVigente ?>.
            </p>
        </div>
        <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm">← Voltar</a>
    </div>
    <div class="vot-submenu">
        <?php if ($ehPresidencia): ?>
            <a href="/evt/votacao_resultados.php" class="btn btn-sm">
                📊 Visualizar Resultados
            </a>
        <?php endif; ?>
        <a href="/evt/votacao_finalizada.php" class="btn btn-secondary btn-sm">
            📁 Resultados Anteriores
        </a>
    </div>
</section>

<?php if (!$podeVotar): ?>
    <div class="alert alert-warning" role="alert">
        Sua regularidade financeira não está ativa.
        Você poderá visualizar as votações, mas <strong>não poderá votar</strong>
        enquanto não regularizar.
        <a href="/cad/usuario_pagamento.php">Regularizar</a>
    </div>
<?php endif; ?>

<section class="card">
    <h2 style="margin-top:0;">Votações em andamento</h2>
    <?php if (empty($votacoesAndamento)): ?>
        <p class="muted">Nenhuma votação em andamento no momento.</p>
    <?php else: ?>
        <?php foreach ($votacoesAndamento as $v):
            $idEvento = (int) $v['ID'];
            $jaVotou  = isset($votosRegistrados[$idEvento]);
            $dtIni    = !empty($v['dtIni']) ? date('d/m/Y', strtotime((string) $v['dtIni'])) : '—';
            $dtFim    = !empty($v['dtFim']) ? date('d/m/Y', strtotime((string) $v['dtFim'])) : '—';
            $desc     = trim((string) ($v['descricao'] ?? ''));
            $podeAcessar = _vot_podeAcessar($idUsuario, $v);
        ?>
            <div class="vot-card">
                <h3><?= htmlspecialchars($desc !== '' ? $desc : "Votação #$idEvento", ENT_QUOTES, 'UTF-8') ?></h3>
                <p class="vot-periodo">Período: <?= $dtIni ?> a <?= $dtFim ?></p>

                <div style="margin-top:10px;">
                    <?php if (!$podeAcessar): ?>
                        <span class="vot-bloqueado" title="Você não tem permissão para votar nesta votação">
                            🔒 Voto não permitido
                        </span>
                    <?php elseif (!$podeVotar): ?>
                        <span class="vot-bloqueado" title="Regularize suas pendências para votar">
                            🔒 Voto bloqueado
                        </span>
                    <?php elseif ($jaVotou): ?>
                        <span class="vot-registrado">✓ Voto Registrado</span>
                    <?php else: ?>
                        <a href="/evt/votacao.php?idEvento=<?= $idEvento ?>" class="vot-btn">
                            🗳️ Votar
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>

<section class="card">
    <h2 style="margin-top:0;">Votações realizadas em <?= $anoVigente ?></h2>
    <?php if (empty($votacoesAnteriores)): ?>
        <p class="muted">Nenhuma votação realizada neste ano.</p>
    <?php else: ?>
        <?php foreach ($votacoesAnteriores as $v):
            $idEvento = (int) $v['ID'];
            $dtIni    = !empty($v['dtIni']) ? date('d/m/Y', strtotime((string) $v['dtIni'])) : '—';
            $dtFim    = !empty($v['dtFim']) ? date('d/m/Y', strtotime((string) $v['dtFim'])) : '—';
            $desc     = trim((string) ($v['descricao'] ?? ''));
            $ata      = trim((string) ($v['ata'] ?? ''));
        ?>
            <div class="vot-card">
                <h3><?= htmlspecialchars($desc !== '' ? $desc : "Votação #$idEvento", ENT_QUOTES, 'UTF-8') ?></h3>
                <p class="vot-periodo">Período: <?= $dtIni ?> a <?= $dtFim ?></p>
                <?php if ($ata !== ''): ?>
                    <p style="margin:4px 0;">
                        <a href="<?= htmlspecialchars($ata, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">
                            📄 Ver Ata
                        </a>
                    </p>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';
