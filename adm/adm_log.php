<?php
// =========================================================================
// /adm/adm_log.php — Visualização do LOG do sistema (sys_log)
//
// Acesso: exigir_master()
// Filtros: usuário (ID), clube (ID), tipo e faixa de data (inicial / final)
// Colunas: data, descrição, usuário, clube
// Somente visualização — sem editar/apagar
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';

inicia_sessao();
exigir_master();

// -------------------------------------------------------------------------
// Filtros (via GET)
// -------------------------------------------------------------------------
$fIdUsuario = '';
if (isset($_GET['idUsuario']) && $_GET['idUsuario'] !== '' && ctype_digit((string) $_GET['idUsuario'])) {
    $fIdUsuario = (string) (int) $_GET['idUsuario'];
}
$fIdClube = '';
if (isset($_GET['idClube']) && $_GET['idClube'] !== '' && ctype_digit((string) $_GET['idClube'])) {
    $fIdClube = (string) (int) $_GET['idClube'];
}
$fTipo = isset($_GET['tipo']) ? trim((string) $_GET['tipo']) : '';
$fDtIni = isset($_GET['dt_ini']) ? trim((string) $_GET['dt_ini']) : '';
$fDtFim = isset($_GET['dt_fim']) ? trim((string) $_GET['dt_fim']) : '';

$validaData = static function (string $s): string {
    if ($s === '') return '';
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return ($d !== false && $d->format('Y-m-d') === $s) ? $s : '';
};
$fDtIni = $validaData($fDtIni);
$fDtFim = $validaData($fDtFim);

// -------------------------------------------------------------------------
// Consulta
// -------------------------------------------------------------------------
$logs = [];
$temFiltro = ($fIdUsuario !== '' || $fIdClube !== '' || $fTipo !== '' || $fDtIni !== '' || $fDtFim !== '');
$erroConsulta = false;

try {
    $sql = 'SELECT l.ID, l.idUsuario, l.idClube, l.tipo, l.dt, l.descricao,
                   u.nome AS usuarioNome, u.curto AS usuarioCurto,
                   c.nome AS clubeNome,  c.curto AS clubeCurto
              FROM sys_log l
              LEFT JOIN cad_usuario u ON u.ID = l.idUsuario
              LEFT JOIN cad_clube   c ON c.ID = l.idClube
             WHERE 1=1';
    $params = [];

    if ($fIdUsuario !== '') {
        $sql .= ' AND l.idUsuario = :u';
        $params[':u'] = (int) $fIdUsuario;
    }
    if ($fIdClube !== '') {
        $sql .= ' AND l.idClube = :c';
        $params[':c'] = (int) $fIdClube;
    }
    if ($fTipo !== '') {
        $sql .= ' AND l.tipo = :t';
        $params[':t'] = $fTipo;
    }
    if ($fDtIni !== '') {
        $sql .= ' AND l.dt >= :di';
        $params[':di'] = $fDtIni . ' 00:00:00';
    }
    if ($fDtFim !== '') {
        $sql .= ' AND l.dt < DATE_ADD(:df, INTERVAL 1 DAY)';
        $params[':df'] = $fDtFim;
    }

    $sql .= ' ORDER BY l.dt DESC, l.ID DESC LIMIT 1000';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $logs = $stmt->fetchAll();
} catch (PDOException $e) {
    app_log('[sys_log::consulta] ' . $e->getMessage(), 'ERRO');
    $erroConsulta = true;
}

// -------------------------------------------------------------------------
// Tipos disponíveis
// -------------------------------------------------------------------------
$tiposDisponiveis = [];
try {
    $stmt = db()->query(
        "SELECT DISTINCT tipo FROM sys_log
          WHERE tipo IS NOT NULL AND tipo <> ''
          ORDER BY tipo ASC"
    );
    while ($r = $stmt->fetch()) $tiposDisponiveis[] = (string) $r['tipo'];
} catch (PDOException $e) {
    app_log('[sys_log::tipos] ' . $e->getMessage(), 'ERRO');
}

// -------------------------------------------------------------------------
// Render
// -------------------------------------------------------------------------
$pageTitle = 'LOG — Sistema — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">LOG do Sistema</h1>
            <p class="muted c-page-header__subtitle">
                Registro de eventos de auditoria. Somente visualização.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/adm/adm_diverso.php" class="btn btn-secondary btn-sm">← Voltar para Diversos</a>
        </div>
    </div>
</section>

<section class="card">
    <h2 class="lay-secao-titulo">Filtros</h2>

    <form method="get" action="/adm/adm_log.php">
        <div class="log-filtros-campos">
            <div class="form-field">
                <label for="f-usuario">ID do usuário</label>
                <input type="text" id="f-usuario" name="idUsuario" inputmode="numeric"
                       placeholder="Ex.: 1001"
                       value="<?= htmlspecialchars($fIdUsuario, ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div class="form-field">
                <label for="f-clube">ID do clube</label>
                <input type="text" id="f-clube" name="idClube" inputmode="numeric"
                       placeholder="Ex.: 1001"
                       value="<?= htmlspecialchars($fIdClube, ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div class="form-field">
                <label for="f-tipo">Tipo</label>
                <select id="f-tipo" name="tipo">
                    <option value="">— Todos —</option>
                    <?php foreach ($tiposDisponiveis as $t): ?>
                        <option value="<?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?>"
                                <?= $fTipo === $t ? 'selected' : '' ?>>
                            <?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label for="f-dt-ini">Data inicial</label>
                <input type="date" id="f-dt-ini" name="dt_ini"
                       value="<?= htmlspecialchars($fDtIni, ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div class="form-field">
                <label for="f-dt-fim">Data final</label>
                <input type="date" id="f-dt-fim" name="dt_fim"
                       value="<?= htmlspecialchars($fDtFim, ENT_QUOTES, 'UTF-8') ?>">
            </div>
        </div>

        <div class="log-filtros-acoes">
            <button type="submit" class="btn">Filtrar</button>
            <a href="/adm/adm_log.php" class="btn btn-secondary">Limpar</a>
        </div>
    </form>
</section>

<section class="card">
    <h2 class="lay-secao-titulo">
        Registros
        <span class="muted u-fs-sm2 u-fw-normal u-ml-6">
            (<?= is_array($logs) ? count($logs) : 0 ?> <?= $temFiltro ? 'com filtro' : 'no total' ?>, exibindo até 1000)
        </span>
    </h2>

    <?php if ($erroConsulta): ?>
        <div class="alert alert-danger">Erro ao consultar o LOG. Verifique /log/app.log.</div>
    <?php elseif (empty($logs)): ?>
        <p class="muted">Nenhum registro<?= $temFiltro ? ' para os filtros atuais.' : '.' ?></p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th class="u-w-160">Data</th>
                    <th>Descrição</th>
                    <th class="u-w-200">Usuário</th>
                    <th class="u-w-200">Clube</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($logs as $l):
                    $dt = !empty($l['dt']) ? date('d/m/Y H:i:s', strtotime((string) $l['dt'])) : '—';

                    $uTxt = '—';
                    if (!empty($l['idUsuario'])) {
                        if (!empty($l['usuarioCurto']) && !empty($l['usuarioNome'])) {
                            $uTxt = $l['usuarioCurto'] . ' — ' . $l['usuarioNome'];
                        } elseif (!empty($l['usuarioNome'])) {
                            $uTxt = $l['usuarioNome'];
                        } else {
                            $uTxt = '#' . (int) $l['idUsuario'];
                        }
                    }

                    $cTxt = '—';
                    if (!empty($l['idClube'])) {
                        if (!empty($l['clubeCurto']) && !empty($l['clubeNome'])) {
                            $cTxt = $l['clubeCurto'] . ' — ' . $l['clubeNome'];
                        } elseif (!empty($l['clubeNome'])) {
                            $cTxt = $l['clubeNome'];
                        } else {
                            $cTxt = '#' . (int) $l['idClube'];
                        }
                    }
                ?>
                    <tr>
                        <td class="log-dt"><?= htmlspecialchars($dt, ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="log-desc">
                            <?php if (!empty($l['tipo'])): ?>
                                <span class="log-tipo-badge"><?= htmlspecialchars((string) $l['tipo'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                            <?= htmlspecialchars((string) ($l['descricao'] ?? '—'), ENT_QUOTES, 'UTF-8') ?>
                        </td>
                        <td><?= htmlspecialchars($uTxt, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($cTxt, ENT_QUOTES, 'UTF-8') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';