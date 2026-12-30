<?php
// =========================================================================
// /evt/votacao_resultados.php — Visualização de resultados das votações
//
// Acesso: Presidência (opcao_diretoria_atual() === 'Presidencia')
//
// Blocos:
//   - Em Curso:    dtIni <= hoje <= dtFim
//   - Finalizados: hoje > dtFim
//
// Bloco "Finalizados":
//   - Gerar Relatório → /evt/votacao_relatorio.php?idEvento=...
//   - Enviar Arquivo  → dialog (PDF + tipo: Relatório | Parecer)
//     Grava em /evt/doc/{idEvento}_relatorio.pdf ou {idEvento}_auditoria.pdf
//     (sobrescreve se já existir) e atualiza evt_votacao.ata / .auditoria
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/fn_evento.php';

inicia_sessao();
exigir_usuario();

if (opcao_diretoria_atual() !== 'Presidencia') {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Área restrita à Presidência.'];
    header('Location: /cad/usuario_votacao.php', true, 303);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$hoje = date('Y-m-d');

// =========================================================================
// Helpers de apuração
// =========================================================================

function _res_podeVotar(int $idUsuario, array $votacao): bool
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
        app_log('[resultados::_res_podeVotar] ' . $e->getMessage(), 'ERRO');
    }
    return false;
}

function _res_totalEleitores(array $votacao): int
{
    $acesso = strtolower(trim((string) ($votacao['acesso'] ?? 'aberto')));
    try {
        if ($acesso === 'atleta') {
            $stmt = db()->query(
                "SELECT COUNT(*) FROM cad_usuario
                  WHERE acessFiliado = 'Competidor' AND regularidade = 'Ativo'"
            );
            return (int) $stmt->fetchColumn();
        }
        if ($acesso === 'diretoria') {
            $stmt = db()->query(
                "SELECT COUNT(*) FROM cad_usuario
                  WHERE acessDiretoria IS NOT NULL AND acessDiretoria <> '' AND acessDiretoria <> 'Não'"
            );
            return (int) $stmt->fetchColumn();
        }
        $stmt = db()->query('SELECT COUNT(*) FROM cad_usuario');
        return (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        app_log('[resultados::_res_totalEleitores] ' . $e->getMessage(), 'ERRO');
        return 0;
    }
}

function _res_apurar(array $votacao): array
{
    $idEvento = (int) $votacao['ID'];
    $sistema  = strtolower(trim((string) ($votacao['sistema'] ?? 'simples')));

    $opcoesIdx = [];
    for ($i = 1; $i <= 9; $i++) {
        $txt = trim((string) ($votacao['opcao' . $i] ?? ''));
        if ($txt !== '') $opcoesIdx[$i] = $txt;
    }

    $votosPorOpcao = [];
    foreach ($opcoesIdx as $i => $txt) {
        $votosPorOpcao[$i] = 0;
    }

    $abstencoes = 0;
    $totalRegistros = 0;

    try {
        $stmt = db()->prepare('SELECT * FROM evt_votacao_registro WHERE idEvento = :e');
        $stmt->execute([':e' => $idEvento]);
        while ($row = $stmt->fetch()) {
            $totalRegistros++;

            if ($sistema === 'aprovacao') {
                foreach ($opcoesIdx as $i => $txt) {
                    $v = $row['voto' . $i] ?? null;
                    if ($v === 'S') {
                        $votosPorOpcao[$i]++;
                    }
                }

                $todosAbster = true;
                foreach ($opcoesIdx as $i => $txt) {
                    $v = $row['voto' . $i] ?? null;
                    if ($v === 'S' || $v === 'N') { $todosAbster = false; break; }
                }
                if ($todosAbster) $abstencoes++;
            } else {
                foreach ($opcoesIdx as $i => $txt) {
                    $v = $row['voto' . $i] ?? null;
                    if ($v === 'S') {
                        $votosPorOpcao[$i]++;
                    }
                }
            }
        }
    } catch (PDOException $e) {
        app_log('[resultados::_res_apurar] ' . $e->getMessage(), 'ERRO');
    }

    $listaOpcoes = [];
    foreach ($opcoesIdx as $i => $txt) {
        $listaOpcoes[] = [
            'texto' => $txt,
            'votos' => (int) $votosPorOpcao[$i],
        ];
    }
    usort($listaOpcoes, static function ($a, $b) {
        if ($b['votos'] !== $a['votos']) return $b['votos'] <=> $a['votos'];
        return strcmp($a['texto'], $b['texto']);
    });

    $totalEleitores = _res_totalEleitores($votacao);
    $naoVotaram = max(0, $totalEleitores - $totalRegistros);

    return [
        'opcoes'     => $listaOpcoes,
        'abstencoes' => $abstencoes,
        'naoVotaram' => $naoVotaram,
    ];
}

// =========================================================================
// POST — Enviar Arquivo (Relatório ou Parecer)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
        header('Location: /evt/votacao_resultados.php', true, 303);
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'enviar_arquivo') {
        $idEvento = (int) ($_POST['idEvento'] ?? 0);
        $tipo     = trim((string) ($_POST['tipo'] ?? ''));

        if ($idEvento <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Votação inválida.'];
            header('Location: /evt/votacao_resultados.php', true, 303);
            exit;
        }
        if (!in_array($tipo, ['relatorio', 'auditoria'], true)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Tipo inválido (use Relatório de Votação ou Parecer da Auditoria).'];
            header('Location: /evt/votacao_resultados.php', true, 303);
            exit;
        }

        $votacao = getVotacao($idEvento);
        if ($votacao === false) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Votação não encontrada.'];
            header('Location: /evt/votacao_resultados.php', true, 303);
            exit;
        }

        if (empty($_FILES['arquivo']) || $_FILES['arquivo']['error'] === UPLOAD_ERR_NO_FILE) {
            $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Selecione um arquivo PDF.'];
            header('Location: /evt/votacao_resultados.php', true, 303);
            exit;
        }
        if ($_FILES['arquivo']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Erro no upload (código ' . $_FILES['arquivo']['error'] . ').'];
            header('Location: /evt/votacao_resultados.php', true, 303);
            exit;
        }
        if ($_FILES['arquivo']['size'] > 10 * 1024 * 1024) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Arquivo > 10 MB.'];
            header('Location: /evt/votacao_resultados.php', true, 303);
            exit;
        }

        $ext = strtolower(pathinfo((string) $_FILES['arquivo']['name'], PATHINFO_EXTENSION));
        if ($ext !== 'pdf') {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Apenas arquivos PDF são aceitos.'];
            header('Location: /evt/votacao_resultados.php', true, 303);
            exit;
        }

        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime  = finfo_file($finfo, $_FILES['arquivo']['tmp_name']);
            finfo_close($finfo);
            if ($mime !== 'application/pdf') {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Arquivo não é um PDF válido.'];
                header('Location: /evt/votacao_resultados.php', true, 303);
                exit;
            }
        }

        $dir = __DIR__ . '/doc/';
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true)) {
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Não foi possível criar a pasta /evt/doc/.'];
                header('Location: /evt/votacao_resultados.php', true, 303);
                exit;
            }
        }

        $nomeArquivo = $idEvento . '_' . $tipo . '.pdf';
        $destino     = $dir . $nomeArquivo;

        if (!move_uploaded_file($_FILES['arquivo']['tmp_name'], $destino)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Falha ao mover o arquivo para /evt/doc/.'];
            header('Location: /evt/votacao_resultados.php', true, 303);
            exit;
        }
        @chmod($destino, 0644);

        $caminhoRelativo = '/evt/doc/' . $nomeArquivo;
        $campo = ($tipo === 'relatorio') ? 'ata' : 'auditoria';

        if (atualizaVotacao($idEvento, [$campo => $caminhoRelativo])) {
            @gravaLog(usuario_id(), null, 'VOT_ARQ_ENV',
                "Enviou $tipo da votação $idEvento → $caminhoRelativo");
            $_SESSION['flash'] = ['tipo' => 'success', 'texto' => "Arquivo salvo: $nomeArquivo"];
        } else {
            @unlink($destino);
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Arquivo salvo, mas falhou atualizar o banco.'];
        }

        header('Location: /evt/votacao_resultados.php', true, 303);
        exit;
    }

    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Ação desconhecida.'];
    header('Location: /evt/votacao_resultados.php', true, 303);
    exit;
}

// =========================================================================
// Consulta: Em Curso
// =========================================================================
$emCurso = [];
try {
    $stmt = db()->prepare(
        "SELECT ID, dtIni, dtFim, descricao, sistema, numVencedores, numVotos,
                acesso, opcao1, opcao2, opcao3, opcao4, opcao5, opcao6, opcao7, opcao8, opcao9
           FROM evt_votacao
          WHERE dtIni <= :hoje1
            AND dtFim >= :hoje2
          ORDER BY dtIni DESC, ID DESC"
    );
    $stmt->execute([':hoje1' => $hoje, ':hoje2' => $hoje]);
    $emCurso = $stmt->fetchAll();
} catch (PDOException $e) {
    app_log('[resultados/em_curso] ' . $e->getMessage(), 'ERRO');
}

// =========================================================================
// Consulta: Finalizados
// =========================================================================
$finalizados = [];
try {
    $stmt = db()->prepare(
        "SELECT ID, dtIni, dtFim, descricao, sistema, numVencedores, numVotos,
                acesso, ata, auditoria,
                opcao1, opcao2, opcao3, opcao4, opcao5, opcao6, opcao7, opcao8, opcao9
           FROM evt_votacao
          WHERE dtFim < :hoje
          ORDER BY dtFim DESC, ID DESC"
    );
    $stmt->execute([':hoje' => $hoje]);
    $finalizados = $stmt->fetchAll();
} catch (PDOException $e) {
    app_log('[resultados/finalizados] ' . $e->getMessage(), 'ERRO');
}

$sistemaLabels = [
    'simples'     => 'Maioria Simples',
    'qualitativo' => 'Maioria Qualitativa',
    'multiplo'    => 'Seleção Múltipla',
    'aprovacao'   => 'Aprovação/Reprovação',
];

$mapaApuracao = [];
foreach (array_merge($emCurso, $finalizados) as $v) {
    $mapaApuracao[(int) $v['ID']] = _res_apurar($v);
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitle = 'Resultados — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="card">
    <div class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Resultados</h1>
            <p class="muted c-page-header__subtitle">Visualização das votações em curso e finalizadas.</p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_votacao.php" class="btn btn-secondary btn-sm">← Voltar</a>
        </div>
    </div>
</section>

<!-- ============ BLOCO 1: EM CURSO ============ -->
<section class="card">
    <h2 class="lay-secao-titulo">Em Curso</h2>
    <?php if (empty($emCurso)): ?>
        <p class="muted">Nenhuma votação em curso.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Descrição</th>
                    <th class="u-w-160 c-table-actions">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($emCurso as $v):
                    $id = (int) $v['ID'];
                    $desc = trim((string) ($v['descricao'] ?? ''));
                    $descCurta = mb_strlen($desc) > 20 ? mb_substr($desc, 0, 20) . '…' : $desc;
                    $temMais = mb_strlen($desc) > 20;
                ?>
                    <tr>
                        <td class="evt-desc-cell">
                            <span class="evt-desc-curta" id="curta-<?= $id ?>">
                                <?= htmlspecialchars($descCurta, ENT_QUOTES, 'UTF-8') ?>
                                <?php if ($temMais): ?>
                                    <button type="button" class="evt-btn-mostrar"
                                            onclick="evtMostrarDesc(<?= $id ?>)">...mostrar</button>
                                <?php endif; ?>
                            </span>
                            <?php if ($temMais): ?>
                                <span class="evt-desc-completa" id="completa-<?= $id ?>">
                                    <?= nl2br(htmlspecialchars($desc, ENT_QUOTES, 'UTF-8')) ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td class="c-table-actions">
                            <button type="button" class="btn btn-sm btn-secondary"
                                    onclick="evtVerVotacao(<?= $id ?>)">👁 Ver Votação</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<!-- ============ BLOCO 2: FINALIZADOS ============ -->
<section class="card">
    <h2 class="lay-secao-titulo">Finalizados</h2>
    <?php if (empty($finalizados)): ?>
        <p class="muted">Nenhuma votação finalizada.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Descrição</th>
                    <th class="u-w-260 c-table-actions">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($finalizados as $v):
                    $id = (int) $v['ID'];
                    $desc = trim((string) ($v['descricao'] ?? ''));
                    $descCurta = mb_strlen($desc) > 20 ? mb_substr($desc, 0, 20) . '…' : $desc;
                    $temMais = mb_strlen($desc) > 20;
                    $ata   = trim((string) ($v['ata'] ?? ''));
                    $audit = trim((string) ($v['auditoria'] ?? ''));
                    $temAta   = ($ata !== '');
                    $temAudit = ($audit !== '');
                ?>
                    <tr>
                        <td class="evt-desc-cell">
                            <span class="evt-desc-curta" id="curta-<?= $id ?>">
                                <?= htmlspecialchars($descCurta, ENT_QUOTES, 'UTF-8') ?>
                                <?php if ($temMais): ?>
                                    <button type="button" class="evt-btn-mostrar"
                                            onclick="evtMostrarDesc(<?= $id ?>)">...mostrar</button>
                                <?php endif; ?>
                            </span>
                            <?php if ($temMais): ?>
                                <span class="evt-desc-completa" id="completa-<?= $id ?>">
                                    <?= nl2br(htmlspecialchars($desc, ENT_QUOTES, 'UTF-8')) ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td class="c-table-actions">
                            <div class="evt-acoes">
                                <a href="/evt/votacao_relatorio.php?idEvento=<?= $id ?>"
                                   class="evt-btn-icon">📄 Gerar Relatório</a>

                                <button type="button" class="evt-btn-icon evt-btn-icon--ok"
                                        data-evento-id="<?= $id ?>"
                                        data-evento-desc="<?= htmlspecialchars($descCurta, ENT_QUOTES, 'UTF-8') ?>"
                                        data-tem-ata="<?= $temAta ? '1' : '0' ?>"
                                        data-tem-audit="<?= $temAudit ? '1' : '0' ?>"
                                        onclick="evtAbrirDialogEnviar(this)">📤 Enviar Arquivo</button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<!-- ============================ DIÁLOGO: VER VOTAÇÃO ============================ -->
<dialog id="dialog-ver-votacao" class="lay-dialogo">
    <h2 id="dv-titulo">Situação da Votação</h2>
    <div id="dv-conteudo"></div>
    <div class="lay-dialogo-acoes">
        <button type="button" class="btn btn-secondary" data-dialog-close="dialog-ver-votacao">Fechar</button>
    </div>
</dialog>

<!-- ============================ DIÁLOGO: ENVIAR ARQUIVO ============================ -->
<dialog id="dialog-enviar" class="lay-dialogo">
    <form method="post" enctype="multipart/form-data" id="form-enviar">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="enviar_arquivo">
        <input type="hidden" name="idEvento" id="env-id-evento" value="">

        <h2 id="env-titulo">Enviar Arquivo</h2>

        <div class="form-field">
            <label for="env-tipo">Tipo de arquivo *</label>
            <select id="env-tipo" name="tipo" required>
                <option value="relatorio">Relatório de Votação</option>
                <option value="auditoria">Parecer da Auditoria</option>
            </select>
            <p class="c-hint">
                <strong>Relatório de Votação</strong> → salvo como <code>&lt;idEvento&gt;_relatorio.pdf</code>.<br>
                <strong>Parecer da Auditoria</strong> → salvo como <code>&lt;idEvento&gt;_auditoria.pdf</code>.<br>
                Se já existir, o arquivo é <strong>sobrescrito</strong>.
            </p>
        </div>

        <div class="form-field">
            <label for="env-arquivo">Arquivo PDF * (máx 10 MB)</label>
            <input type="file" id="env-arquivo" name="arquivo" accept=".pdf,application/pdf" required>
        </div>

        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-enviar">Cancelar</button>
            <button type="submit" class="btn">Enviar</button>
        </div>
    </form>
</dialog>

<script>
window.EVT_VOTACOES  = <?= json_encode(array_merge($emCurso, $finalizados), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.EVT_SISTEMAS  = <?= json_encode($sistemaLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.EVT_APURACAO  = <?= json_encode($mapaApuracao, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<?php
require_once __DIR__ . '/../lay/rodape.php';