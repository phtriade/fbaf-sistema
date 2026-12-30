<?php
// =========================================================================
// /cad/clube_inscritos.php — Inscrições do clube em eventos
//
// - Lista evt_compet_inscricoes e evt_curso_inscricoes dos integrantes
//   do clube no evento selecionado.
// - Filtros: Ano (dtIni do evento) + Evento (combobox com [COMPETIÇÃO]
//   ou [CURSO] como prefixo, ordenado alfabeticamente pelo label).
// - Sem evento selecionado → apenas o filtro (sem listagem).
// - Colunas (competição): [Inscrito], [Categoria], [Status]
// - Colunas (curso):      [Inscrito], [-], [Status]
//
// CSS específico: /lay/layout_cad.css (via $layCssExtra = ['layout_cad'])
// Auto-submit dos filtros: <select data-auto-submit> (layout.js)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';

inicia_sessao();
exigir_clube();

$idClube = usuario_id();
if ($idClube === null) {
    header('Location: /cad/login.php', true, 303);
    exit;
}

// -------------------------------------------------------------------------
// Helpers
// -------------------------------------------------------------------------

function _ci_eventosDoAno(int $ano): array
{
    $out = [];
    try {
        // Competições
        $stmt = db()->prepare(
            "SELECT 'competicao' AS tipo, c.ID,
                    c.nomeComp AS nome, c.nomeEtapa AS etapa, c.dtIni
               FROM evt_competicao c
               JOIN evt_agenda a ON a.tipo = 'competicao' AND a.idEvento = c.ID
              WHERE a.status = 'ativo'
                AND YEAR(c.dtIni) = :ano"
        );
        $stmt->execute([':ano' => $ano]);
        while ($r = $stmt->fetch()) {
            $nome = trim((string) ($r['nome'] ?? ''));
            if (!empty($r['etapa'])) {
                $nome .= ($nome !== '' ? ' — ' : '') . $r['etapa'];
            }
            if ($nome === '') $nome = 'Competição #' . $r['ID'];
            $out[] = [
                'tipo'  => 'competicao',
                'ID'    => (int) $r['ID'],
                'nome'  => $nome,
                'label' => '[COMPETIÇÃO] ' . $nome,
                'dtIni' => (string) $r['dtIni'],
            ];
        }

        // Cursos
        $stmt = db()->prepare(
            "SELECT 'curso' AS tipo, cu.ID, cu.descricao, cu.dtIni
               FROM evt_curso cu
               JOIN evt_agenda a ON a.tipo = 'curso' AND a.idEvento = cu.ID
              WHERE a.status = 'ativo'
                AND YEAR(cu.dtIni) = :ano"
        );
        $stmt->execute([':ano' => $ano]);
        while ($r = $stmt->fetch()) {
            $desc = trim((string) ($r['descricao'] ?? ''));
            $linhas = preg_split('/\r?\n/', $desc);
            $nome = trim((string) ($linhas[0] ?? ''));
            if ($nome === '') $nome = 'Curso #' . $r['ID'];
            if (mb_strlen($nome) > 60) $nome = mb_substr($nome, 0, 57) . '...';
            $out[] = [
                'tipo'  => 'curso',
                'ID'    => (int) $r['ID'],
                'nome'  => $nome,
                'label' => '[CURSO] ' . $nome,
                'dtIni' => (string) $r['dtIni'],
            ];
        }
    } catch (PDOException $e) {
        app_log('[clube_inscritos::_ci_eventosDoAno] ' . $e->getMessage(), 'ERRO');
    }

    // Ordena alfabeticamente pelo label (incluindo prefixo)
    usort($out, static fn($a, $b) => strcmp($a['label'], $b['label']));
    return $out;
}

function _ci_inscricoesComp(int $idClube, int $idEvento): array
{
    try {
        $stmt = db()->prepare(
            'SELECT i.ID, i.idUsuario, i.divisao, i.classe, i.sexo, i.status,
                    u.nome, u.curto
               FROM evt_compet_inscricoes i
               JOIN cad_usuario u ON u.ID = i.idUsuario
              WHERE (u.idClube = :c1 OR i.idClube = :c2)
                AND i.idEvento = :e
                AND i.ID = (
                    SELECT MAX(i2.ID)
                      FROM evt_compet_inscricoes i2
                     WHERE i2.idUsuario = i.idUsuario
                       AND i2.idEvento = i.idEvento
                )
              ORDER BY u.nome ASC'
        );
        $stmt->execute([':c1' => $idClube, ':c2' => $idClube, ':e' => $idEvento]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[clube_inscritos::_ci_inscricoesComp] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}

function _ci_inscricoesCurso(int $idClube, int $idEvento): array
{
    try {
        $stmt = db()->prepare(
            'SELECT i.ID, i.idUsuario, i.status,
                    u.nome, u.curto
               FROM evt_curso_inscricoes i
               JOIN cad_usuario u ON u.ID = i.idUsuario
              WHERE (u.idClube = :c1 OR i.idClube = :c2)
                AND i.idEvento = :e
                AND i.ID = (
                    SELECT MAX(i2.ID)
                      FROM evt_curso_inscricoes i2
                     WHERE i2.idUsuario = i.idUsuario
                       AND i2.idEvento = i.idEvento
                )
              ORDER BY u.nome ASC'
        );
        $stmt->execute([':c1' => $idClube, ':c2' => $idClube, ':e' => $idEvento]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[clube_inscritos::_ci_inscricoesCurso] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}

function _ci_statusLabel(string $status): string
{
    $map = [
        'PAGO'      => 'Pago',
        'PENDENTE'  => 'Pendente',
        'CANCELADO' => 'Cancelado',
        'CANCELADA' => 'Cancelado',
        'VENCIDO'   => 'Vencido',
    ];
    return $map[strtoupper($status)] ?? ($status !== '' ? ucfirst($status) : '—');
}

// -------------------------------------------------------------------------
// Filtros
// -------------------------------------------------------------------------
$anosDisponiveis = [(int) date('Y')];
try {
    $stmt = db()->query("
        SELECT DISTINCT ano FROM (
            SELECT YEAR(dtIni) AS ano FROM evt_competicao WHERE dtIni IS NOT NULL
            UNION
            SELECT YEAR(dtIni) AS ano FROM evt_curso WHERE dtIni IS NOT NULL
        ) AS x
        WHERE ano > 0
        ORDER BY ano DESC
    ");
    while ($r = $stmt->fetch()) {
        $a = (int) $r['ano'];
        if ($a > 0) $anosDisponiveis[] = $a;
    }
} catch (PDOException $e) {
    app_log('[clube_inscritos::anos] ' . $e->getMessage(), 'ERRO');
}
$anosDisponiveis = array_values(array_unique($anosDisponiveis));
rsort($anosDisponiveis);

$anoSel = (int) date('Y');
if (!empty($_GET['ano']) && ctype_digit((string) $_GET['ano'])) {
    $a = (int) $_GET['ano'];
    if ($a >= 2000 && $a <= 2100) $anoSel = $a;
}

$eventos = _ci_eventosDoAno($anoSel);

// Evento selecionado: formato "tipo:ID"
$eventoSel = null;
$evParam = $_GET['evento'] ?? '';
if ($evParam !== '' && strpos($evParam, ':') !== false) {
    [$tipo, $idStr] = explode(':', $evParam, 2);
    if (in_array($tipo, ['competicao', 'curso'], true) && ctype_digit($idStr)) {
        foreach ($eventos as $ev) {
            if ($ev['tipo'] === $tipo && $ev['ID'] === (int) $idStr) {
                $eventoSel = $ev;
                break;
            }
        }
    }
}

$inscricoes = [];
if ($eventoSel !== null) {
    if ($eventoSel['tipo'] === 'competicao') {
        $inscricoes = _ci_inscricoesComp($idClube, $eventoSel['ID']);
    } else {
        $inscricoes = _ci_inscricoesCurso($idClube, $eventoSel['ID']);
    }
}

$pageTitle = 'Inscritos — FBAF';
$activeNav = '';
$layCssExtra = ['layout_cad'];
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Inscritos</h1>
            <p class="muted c-page-header__subtitle">
                Inscrições dos integrantes do clube em eventos da federação.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/clube_index.php" class="btn btn-secondary btn-sm" title="Voltar à área do clube">
                ← Voltar
            </a>
        </div>
    </header>

    <form method="get" action="/cad/clube_inscritos.php" class="ci-filtros u-mt-14">
        <div class="form-field">
            <label for="f-ano">Ano</label>
            <select id="f-ano" name="ano" data-auto-submit>
                <?php foreach ($anosDisponiveis as $a): ?>
                    <option value="<?= (int) $a ?>" <?= ((int) $a === $anoSel) ? 'selected' : '' ?>>
                        <?= (int) $a ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-field">
            <label for="f-evento">Evento</label>
            <select id="f-evento" name="evento" data-auto-submit>
                <option value="">— Selecione um evento —</option>
                <?php foreach ($eventos as $ev):
                    $val = $ev['tipo'] . ':' . $ev['ID'];
                    $sel = ($eventoSel !== null
                            && $eventoSel['tipo'] === $ev['tipo']
                            && $eventoSel['ID'] === $ev['ID']) ? 'selected' : '';
                ?>
                    <option value="<?= htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>" <?= $sel ?>>
                        <?= htmlspecialchars($ev['label'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div>
            <noscript><button type="submit" class="btn btn-sm">Filtrar</button></noscript>
            <a href="/cad/clube_inscritos.php" class="btn btn-secondary btn-sm">Limpar</a>
        </div>
    </form>
</section>

<?php if ($eventoSel === null): ?>
    <section class="card">
        <p class="muted u-m-0">
            Selecione um evento acima para ver os inscritos do clube.
        </p>
    </section>
<?php else: ?>
    <section class="card">
        <h2 class="u-mt-0">
            <?= htmlspecialchars($eventoSel['label'], ENT_QUOTES, 'UTF-8') ?>
            <small class="muted u-fs-sm2 u-fw-normal">
                — <?= count($inscricoes) ?> inscrito(s)
            </small>
        </h2>

        <?php if (empty($inscricoes)): ?>
            <p class="muted u-m-0">
                Nenhum integrante do clube inscrito neste evento.
            </p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th>Inscrito</th>
                        <th class="u-w-220">Categoria</th>
                        <th class="u-w-130">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($inscricoes as $i):
                        $nomeExibir = !empty($i['curto']) ? $i['curto'] : (string) ($i['nome'] ?? '—');
                        $st = strtoupper((string) ($i['status'] ?? ''));
                        $stLabel = _ci_statusLabel($st);
                        $stClass = 'ci-status-pendente';
                        if (in_array($st, ['PAGO', 'CONFIRMADO', 'CONFIRMED', 'RECEIVED'], true)) {
                            $stClass = 'ci-status-pago';
                        } elseif (in_array($st, ['CANCELADO', 'CANCELADA', 'DELETED'], true)) {
                            $stClass = 'ci-status-cancelado';
                        } elseif (in_array($st, ['VENCIDO', 'OVERDUE', 'DECLINED', 'DECLINED_BY_ISSUER'], true)) {
                            $stClass = 'ci-status-vencido';
                        }

                        // Categoria (só faz sentido em competição)
                        $categoria = '-';
                        if ($eventoSel['tipo'] === 'competicao') {
                            $partes = [];
                            if (!empty($i['divisao'])) $partes[] = (string) $i['divisao'];
                            if (!empty($i['classe']))  $partes[] = (string) $i['classe'];
                            if (!empty($i['sexo']))    $partes[] = (string) $i['sexo'];
                            $categoria = !empty($partes) ? implode(' / ', $partes) : '—';
                        }
                    ?>
                        <tr>
                            <td><?= htmlspecialchars($nomeExibir, ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($categoria, ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <span class="ci-status <?= $stClass ?>">
                                    <?= htmlspecialchars($stLabel, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php
require_once __DIR__ . '/../lay/rodape.php';