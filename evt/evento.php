<?php
// =========================================================================
// /evt/evento.php — Gerenciamento de eventos (lista)
//
// Acesso: Presidencia, Tecnica ou Master (pode_gerenciar_eventos)
// Menu: Lista de Eventos | Criar Evento
// Blocos:
//   - Em andamento ou futuros (dtFim >= hoje) — ordem dtFim DESC
//   - Encerrados (dtFim < hoje)               — ordem dtFim DESC
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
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

// --- Carrega eventos e separa em próximos / encerrados ---
$eventos   = listaEventosAdmin();
$hoje      = date('Y-m-d');
$proximos  = [];
$encerrados = [];

if (is_array($eventos)) {
    foreach ($eventos as $ev) {
        $dtFim = $ev['dtFim'] ?? null;
        if ($dtFim === null || $dtFim >= $hoje) {
            $proximos[] = $ev;
        } else {
            $encerrados[] = $ev;
        }
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Eventos — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
require_once __DIR__ . '/../lay/topo_federacao.php';
fed_topo('eventos', '', '/cad/usuario_federacao.php');
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Eventos</h1>
            <p class="muted c-page-header__subtitle">Gerenciamento de eventos da Federação.</p>
        </div>
    </div>

    <nav class="evt-menu" aria-label="Menu de eventos">
        <a href="/evt/evento.php" class="evt-menu-item active">
            📋 Lista de Eventos
        </a>
        <a href="/evt/evento_edit.php" class="evt-menu-item">
            ➕ Criar Evento
        </a>
        <a href="/evt/modalidade_edit.php" class="evt-menu-item">
            🎯 Gerenciar Modalidades
        </a>
    </nav>
</section>

<!-- ============ BLOCO 1: EM ANDAMENTO OU FUTUROS ============ -->
<section class="card">
    <h2 class="lay-secao-titulo">Em andamento ou futuros</h2>

    <?php if (empty($proximos)): ?>
        <p class="muted">Nenhum evento em andamento ou futuro cadastrado.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th class="u-w-180">Tipo de Evento</th>
                    <th>Nome</th>
                    <th class="u-w-130">Início</th>
                    <th class="u-w-120 c-table-actions">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($proximos as $ev):
                    $dtIni = !empty($ev['dtIni']) ? date('d/m/Y', strtotime((string) $ev['dtIni'])) : '—';
                    $tipo  = (string) $ev['tipo'];
                ?>
                    <tr>
                        <td>
                            <span class="lay-badge lay-badge--upper lay-badge-<?= htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars((string) $ev['tipoLabel'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td><?= htmlspecialchars((string) $ev['titulo'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="evt-dt"><?= htmlspecialchars($dtIni, ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="c-table-actions">
                            <a href="/evt/evento_edit.php?agenda=<?= (int) $ev['agendaId'] ?>"
                               class="btn btn-sm btn-secondary">✏ Editar</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<!-- ============ BLOCO 2: ENCERRADOS ============ -->
<section class="card">
    <h2 class="lay-secao-titulo">Encerrados</h2>

    <?php if (empty($encerrados)): ?>
        <p class="muted">Nenhum evento encerrado.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th class="u-w-180">Tipo de Evento</th>
                    <th>Nome</th>
                    <th class="u-w-130">Encerramento</th>
                    <th class="u-w-120 c-table-actions">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($encerrados as $ev):
                    $dtFim = !empty($ev['dtFim']) ? date('d/m/Y', strtotime((string) $ev['dtFim'])) : '—';
                    $tipo  = (string) $ev['tipo'];
                ?>
                    <tr>
                        <td>
                            <span class="lay-badge lay-badge--upper lay-badge-<?= htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars((string) $ev['tipoLabel'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td><?= htmlspecialchars((string) $ev['titulo'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="evt-dt"><?= htmlspecialchars($dtFim, ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="c-table-actions">
                            <a href="/evt/evento_edit.php?agenda=<?= (int) $ev['agendaId'] ?>"
                               class="btn btn-sm btn-secondary">✏ Editar</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';