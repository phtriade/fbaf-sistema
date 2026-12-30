<?php
// =========================================================================
// /cad/clube_transfer.php — Pedidos de transferência de clube
//
// Acesso: exigir_clube() — apenas o clube logado.
//
// Lista pedidos de transferência onde idClubePedido = clube logado
// (ou seja, o clube é o DESTINO do pedido e precisa aprovar/rejeitar).
// O clube de origem não participa.
//
// - Colunas: Matrícula | Nome | Clube atual + Data do pedido | Ação | Ação
// - Pendentes: botões APROVAR e REJEITAR
// - Resolvidos: status (Aprovado/Rejeitado) na 4ª coluna, "-" na 5ª
//
// Aprovar: atualiza cad_clube_transfer.aprovacao='Aprovado',
//          dtAprovacao=NOW() e cad_usuario.idClube = clube logado.
// Rejeitar: apenas atualiza cad_clube_transfer.aprovacao='Rejeitado'.
//
// CSS específico: /lay/layout_cad.css (via $layCssExtra = ['layout_cad'])
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/fn_usuario.php';
require_once __DIR__ . '/fn_clube.php';

inicia_sessao();
exigir_clube();

$idClube = usuario_id();
if ($idClube === null) {
    header('Location: /cad/login.php', true, 303);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// =========================================================================
// POST — aprovar / rejeitar
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /cad/clube_transfer.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    if (in_array($action, ['aprovar', 'rejeitar'], true)) {
        $transferId = (int) ($_POST['id'] ?? 0);
        if ($transferId <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'ID inválido.'];
            header('Location: /cad/clube_transfer.php', true, 303);
            exit;
        }

        // Busca pedido PENDENTE pertencente a este clube (destino)
        try {
            $stmt = db()->prepare(
                'SELECT ID, idUsuario, idClubePedido, aprovacao
                   FROM cad_clube_transfer
                  WHERE ID = :id AND idClubePedido = :c AND aprovacao = :p
                  LIMIT 1'
            );
            $stmt->execute([':id' => $transferId, ':c' => $idClube, ':p' => 'Pendente']);
            $t = $stmt->fetch();
        } catch (PDOException $e) {
            app_log('[clube_transfer::busca] ' . $e->getMessage(), 'ERRO');
            $t = false;
        }

        if ($t === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Pedido não encontrado ou já processado.'];
            header('Location: /cad/clube_transfer.php', true, 303);
            exit;
        }

        $idUsuarioAlvo = (int) $t['idUsuario'];

        if ($action === 'aprovar') {
            // Atualiza o usuário primeiro (se falhar, não fecha o pedido)
            if (!atualizaUsuario($idUsuarioAlvo, ['idClube' => $idClube])) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível atualizar o clube do usuário. Tente novamente.'];
                header('Location: /cad/clube_transfer.php', true, 303);
                exit;
            }
            $novaAprovacao = 'Aprovado';
            $msgSucesso = 'Pedido aprovado. O usuário agora pertence ao clube.';
        } else {
            $novaAprovacao = 'Rejeitado';
            $msgSucesso = 'Pedido rejeitado.';
        }

        try {
            db()->prepare(
                'UPDATE cad_clube_transfer
                    SET aprovacao = :a, dtAprovacao = :dt
                  WHERE ID = :id'
            )->execute([
                ':a'  => $novaAprovacao,
                ':dt' => date('Y-m-d H:i:s'),
                ':id' => $transferId,
            ]);
        } catch (PDOException $e) {
            app_log('[clube_transfer::update] ' . $e->getMessage(), 'ERRO');
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Erro ao atualizar o pedido. Contate a administração.'];
            header('Location: /cad/clube_transfer.php', true, 303);
            exit;
        }

        @gravaLog(null, $idClube, 'TRANSF_' . strtoupper(substr($action, 0, 3)),
            "$novaAprovacao pedido $transferId (usuário $idUsuarioAlvo)");
        $_SESSION['flash'] = ['tipo' => 'success', 'texto' => $msgSucesso];
        header('Location: /cad/clube_transfer.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /cad/clube_transfer.php', true, 303);
    exit;
}

// =========================================================================
// GET — lista de pedidos (pendentes primeiro)
// =========================================================================
$pedidos = [];
try {
    $stmt = db()->prepare(
        'SELECT t.ID, t.idUsuario, t.dtPedido, t.dtAprovacao, t.idClubeAntigo, t.aprovacao,
                u.nome  AS usuarioNome,
                u.curto AS usuarioCurto,
                cAntigo.nome  AS clubeAntigoNome,
                cAntigo.curto AS clubeAntigoCurto
           FROM cad_clube_transfer t
           JOIN cad_usuario u ON u.ID = t.idUsuario
           LEFT JOIN cad_clube cAntigo ON cAntigo.ID = t.idClubeAntigo
          WHERE t.idClubePedido = :c
          ORDER BY (CASE WHEN t.aprovacao = \'Pendente\' THEN 0 ELSE 1 END) ASC,
                   t.dtPedido DESC, t.ID DESC'
    );
    $stmt->execute([':c' => $idClube]);
    while ($r = $stmt->fetch()) {
        $pedidos[] = $r;
    }
} catch (PDOException $e) {
    app_log('[clube_transfer::lista] ' . $e->getMessage(), 'ERRO');
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Transferências — FBAF';
$activeNav = '';
$layCssExtra = ['layout_cad'];
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Transferências</h1>
            <p class="muted c-page-header__subtitle">
                Pedidos de usuários que escolheram seu clube como destino.
                Aprovar vincula o usuário ao clube; rejeitar mantém o vínculo atual.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/clube_index.php" class="btn btn-secondary btn-sm" title="Voltar à área do clube">
                ← Voltar
            </a>
        </div>
    </header>
</section>

<section class="card">
    <?php if (empty($pedidos)): ?>
        <p class="muted u-m-0">Nenhum pedido de transferência.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th class="u-w-110">Matrícula</th>
                    <th>Nome</th>
                    <th>Clube atual</th>
                    <th class="u-w-130">Aprovar</th>
                    <th class="u-w-130">Rejeitar</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pedidos as $p):
                    $uId = (int) $p['idUsuario'];
                    $nome = !empty($p['usuarioCurto'])
                        ? $p['usuarioCurto'] . ' — ' . $p['usuarioNome']
                        : (string) ($p['usuarioNome'] ?? '—');

                    $clubeAntigo = '—';
                    if (!empty($p['idClubeAntigo'])) {
                        if (!empty($p['clubeAntigoCurto'])) {
                            $clubeAntigo = $p['clubeAntigoCurto'] . ' — ' . ($p['clubeAntigoNome'] ?? '');
                        } elseif (!empty($p['clubeAntigoNome'])) {
                            $clubeAntigo = (string) $p['clubeAntigoNome'];
                        } else {
                            $clubeAntigo = '#' . (int) $p['idClubeAntigo'];
                        }
                    } else {
                        $clubeAntigo = 'Sem clube';
                    }

                    $dtPedido = !empty($p['dtPedido'])
                        ? date('d/m/Y H:i', strtotime((string) $p['dtPedido']))
                        : '—';

                    $aprovacao = (string) ($p['aprovacao'] ?? '');
                    $pendente  = ($aprovacao === 'Pendente');
                    $stClass   = 'tr-status-pendente';
                    if ($aprovacao === 'Aprovado')  $stClass = 'tr-status-aprovado';
                    if ($aprovacao === 'Rejeitado') $stClass = 'tr-status-rejeitado';

                    $confirmAprovar = 'Aprovar a transferência do usuário ID ' . $uId
                                    . "?\n\nO usuário será vinculado ao seu clube.";
                    $confirmRejeitar = 'Rejeitar a transferência do usuário ID ' . $uId . '?';
                ?>
                    <tr>
                        <td><?= $uId ?></td>
                        <td><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <?= htmlspecialchars($clubeAntigo, ENT_QUOTES, 'UTF-8') ?>
                            <div class="tr-info-sub">Pedido em <?= htmlspecialchars($dtPedido, ENT_QUOTES, 'UTF-8') ?></div>
                        </td>
                        <td>
                            <?php if ($pendente): ?>
                                <form method="post" class="u-inline"
                                      data-confirm="<?= htmlspecialchars($confirmAprovar, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="aprovar">
                                    <input type="hidden" name="id" value="<?= (int) $p['ID'] ?>">
                                    <button type="submit" class="btn btn-sm">✓ Aprovar</button>
                                </form>
                            <?php else: ?>
                                <span class="tr-status <?= $stClass ?>">
                                    <?= htmlspecialchars($aprovacao, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($pendente): ?>
                                <form method="post" class="u-inline"
                                      data-confirm="<?= htmlspecialchars($confirmRejeitar, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="rejeitar">
                                    <input type="hidden" name="id" value="<?= (int) $p['ID'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">✗ Rejeitar</button>
                                </form>
                            <?php else: ?>
                                <span class="muted u-fs-xs">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';