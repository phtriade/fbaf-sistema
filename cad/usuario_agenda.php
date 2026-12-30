$pageTitle = 'Agenda — FBAF';
$activeNav = 'inicio';
$layCssExtra = ['layout_cad'];
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<?php if ($flash !== null): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
        <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<?php if (!$regularidadeAtiva): ?>
    <div class="alert alert-warning" role="alert">
        <strong>Sua regularidade financeira não está ativa.</strong>
        Você pode visualizar a agenda e as atas já publicadas, mas não pode se inscrever em competições.
        <a href="/cad/usuario_pagamento.php">Regularizar</a>
    </div>
<?php endif; ?>

<section class="card">
    <header class="c-page-header">
        <div class="c-page-header__main">
            <h1 class="c-page-header__title">Agenda</h1>
            <p class="muted c-page-header__subtitle">
                Eventos de <strong><?= (int) $anoSel ?></strong>. Passe o mouse sobre a data para ver a nota do evento.
            </p>
        </div>
        <div class="c-page-header__actions">
            <a href="/cad/usuario_index.php" class="btn btn-secondary btn-sm" title="Voltar à área do filiado">← Voltar</a>
        </div>
    </header>

    <form method="get" action="/cad/usuario_agenda.php" class="ag-filtros u-mt-14">
        <div class="form-field">
            <label for="f-ano">Ano</label>
            <select id="f-ano" name="ano" data-auto-submit>
                <?php foreach ($anos as $a): ?>
                    <option value="<?= (int) $a ?>" <?= ((int) $a === $anoSel) ? 'selected' : '' ?>><?= (int) $a ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-field">
            <label for="f-tipo">Tipo</label>
            <select id="f-tipo" name="tipo" data-auto-submit>
                <option value="todos" <?= $tipoFiltro === 'todos' ? 'selected' : '' ?>>Todos</option>
                <?php foreach (EVT_TIPOS as $k => $v): ?>
                    <option value="<?= htmlspecialchars($k, ENT_QUOTES, 'UTF-8') ?>" <?= $tipoFiltro === $k ? 'selected' : '' ?>><?= htmlspecialchars($v, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <noscript><button type="submit" class="btn btn-sm">Filtrar</button></noscript>
            <a href="/cad/usuario_agenda.php" class="btn btn-secondary btn-sm">Limpar</a>
        </div>
    </form>
</section>

<?php if ($eventos === false): ?>
    <section class="card"><div class="alert alert-danger">Erro ao carregar a agenda. Verifique /log/app.log.</div></section>
<?php elseif (empty($porMes)): ?>
    <section class="card"><p class="muted">Nenhum evento em <?= (int) $anoSel ?><?= $tipoFiltro !== 'todos' ? ' do tipo "' . htmlspecialchars(EVT_TIPOS[$tipoFiltro], ENT_QUOTES, 'UTF-8') . '"' : '' ?>.</p></section>
<?php else: ?>
    <?php foreach ($porMes as $mesNum => $eventosDoMes): ?>
        <section class="card">
            <h2 class="lay-secao-titulo"><?= htmlspecialchars($meses[$mesNum], ENT_QUOTES, 'UTF-8') ?> <?= (int) $anoSel ?></h2>
            <?php foreach ($eventosDoMes as $ev):
                $nota = trim((string) $ev['nota']);
                $dateLabel = evt_date_badge($ev['dtIni'], $ev['dtFim']);
                $tipo = (string) $ev['tipo'];
                $descCurta = $ev['descricao'];
                $descLinhas = preg_split('/\r?\n/', trim($descCurta));
                $descShow   = implode("\n", array_slice($descLinhas, 0, 3));
                if (mb_strlen($descShow) > 280) $descShow = mb_substr($descShow, 0, 280) . '…';
                $idEvento = (int) $ev['idEvento'];
                $estado = ($tipo === 'competicao' && isset($estadoInscricao[$idEvento])) ? $estadoInscricao[$idEvento] : null;
                $votacaoJaVotou = ($tipo === 'votacao' && isset($votosRegistrados[$idEvento])) ? $votosRegistrados[$idEvento] : false;
                $idMod = ($tipo === 'competicao' && !empty($ev['extra']['idModalidade'])) ? (int) $ev['extra']['idModalidade'] : null;
                $modNome = ''; $modTipo = '';
                if ($idMod !== null && isset($modalidadesMap[$idMod])) { $modNome = $modalidadesMap[$idMod]['nome']; $modTipo = $modalidadesMap[$idMod]['tipo']; }
                $vagasRest = $vagasRestantesEvento[$idEvento] ?? null;
                $ehIni = ((int) ($ev['extra']['ini'] ?? 0)) === 1;
            ?>
                <div class="ag-item">
                    <div class="ag-date" <?php if ($nota !== ''): ?>title="<?= htmlspecialchars($nota, ENT_QUOTES, 'UTF-8') ?>"<?php endif; ?>><?= htmlspecialchars($dateLabel, ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="ag-body">
                        <div class="ag-head">
                            <span class="lay-badge lay-badge-<?= htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $ev['tipoLabel'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="ag-title"><?= htmlspecialchars((string) $ev['titulo'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <?php if ($tipo === 'competicao'):
                            $temMod = ($modNome !== '');
                            $temInsc = (!empty($ev['extra']['dataIniInsc']) || !empty($ev['extra']['datafimInsc']));
                        ?>
                            <?php if ($temMod || $temInsc): ?>
                                <div class="ag-meta">
                                    <?php if ($temMod): ?>
                                        Modalidade: <?= htmlspecialchars($modNome, ENT_QUOTES, 'UTF-8') ?>
                                        <?php if ($modTipo !== ''): ?><span class="ag-mod-tipo"><?= htmlspecialchars($modTipo, ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($temInsc): ?>
                                        <?php if ($temMod) echo ' · '; ?>
                                        Inscrições: <?= !empty($ev['extra']['dataIniInsc']) ? date('d/m/Y', strtotime($ev['extra']['dataIniInsc'])) : '—' ?> a <?= !empty($ev['extra']['datafimInsc']) ? date('d/m/Y', strtotime($ev['extra']['datafimInsc'])) : '—' ?>
                                    <?php endif; ?>
                                    <br><?= $ehIni ? 'Possui Categoria Iniciante' : 'Não possui Categoria Iniciante' ?>
                                </div>
                            <?php endif; ?>
                        <?php elseif ($tipo === 'curso' && (!empty($ev['extra']['dataIniInsc']) || !empty($ev['extra']['datafimInsc']))): ?>
                            <div class="ag-meta">Inscrições: <?= !empty($ev['extra']['dataIniInsc']) ? date('d/m/Y', strtotime($ev['extra']['dataIniInsc'])) : '—' ?> a <?= !empty($ev['extra']['datafimInsc']) ? date('d/m/Y', strtotime($ev['extra']['datafimInsc'])) : '—' ?></div>
                        <?php endif; ?>
                        <?php if ($descShow !== ''): ?><div class="ag-desc"><?= nl2br(htmlspecialchars($descShow, ENT_QUOTES, 'UTF-8')) ?></div><?php endif; ?>
                        <?php if (!empty($ev['link'])): ?><a class="ag-link" href="<?= htmlspecialchars((string) $ev['link'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">🔗 Mais informações</a><?php endif; ?>
                        <?php if ($tipo === 'votacao'): ?>
                            <div class="ag-insc-wrap">
                                <?php if (isset($podeVotarEvento[$idEvento]) && !$podeVotarEvento[$idEvento]): ?>
                                    <span class="ag-insc-btn bloqueado" title="Você não tem permissão para votar nesta votação">🔒 Voto não permitido</span>
                                <?php elseif ($votacaoJaVotou): ?>
                                    <span class="ag-voto-registrado">✓ Voto Registrado</span>
                                <?php else: ?>
                                    <a href="/evt/votacao.php?idEvento=<?= $idEvento ?>" class="ag-voto-btn">🗳️ Votar</a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($estado !== null && $estado['acao'] !== 'nada'): ?>
                            <div class="ag-insc-wrap">
                                <?php if ($estado['acao'] === 'inscrever'):
                                    $semVagas = ($vagasRest !== null && (int) $vagasRest <= 0);
                                    $temDialog = isset($compInfoDialog[$idEvento]);
                                ?>
                                    <?php if ($semVagas): ?>
                                        <button type="button" class="ag-insc-btn inscrever disabled" disabled title="Sem vagas restantes">📝 Inscrever-se</button>
                                        <span class="ag-insc-texto u-ml-6">Sem vagas restantes</span>
                                    <?php elseif ($temDialog): ?>
                                        <button type="button" class="ag-insc-btn inscrever"
                                                data-abrir-inscricao
                                                data-evento-id="<?= (int) $idEvento ?>">📝 Inscrever-se</button>
                                    <?php else: ?>
                                        <span class="ag-insc-texto">Inscrição indisponível (item de custa não configurado)</span>
                                    <?php endif; ?>
                                <?php elseif ($estado['acao'] === 'abrir'): ?>
                                    <?php if (!empty($estado['pagamento']['invoiceUrl'])): ?>
                                        <a href="<?= htmlspecialchars((string) $estado['pagamento']['invoiceUrl'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" class="ag-insc-btn abrir">🔗 Abrir pagamento</a>
                                    <?php else: ?>
                                        <span class="ag-insc-texto">Inscrição pendente — abra a página de pagamentos</span>
                                    <?php endif; ?>
                                <?php elseif ($estado['acao'] === 'confirmado'): ?>
                                    <span class="ag-insc-btn confirmado">✓ Confirmado</span>
                                <?php elseif ($estado['acao'] === 'vencido'): ?>
                                    <span class="ag-insc-btn vencido">⚠ Vencido</span>
                                <?php elseif ($estado['acao'] === 'bloqueado'): ?>
                                    <span class="ag-insc-btn bloqueado" title="Regularize suas pendências financeiras para se inscrever">🔒 Inscrição Bloqueada</span>
                                <?php elseif ($estado['acao'] === 'em_breve'): ?>
                                    <span class="ag-insc-texto">Inscrições em breve</span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>

<!-- ============================ DIÁLOGO 1: CATEGORIA ============================ -->
<dialog id="dialog-categoria" class="lay-dialogo lay-dialogo--sm">
    <form method="post" id="form-categoria">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_inscricao">
        <input type="hidden" name="id_evento" id="cat-id-evento" value="">
        <h2 id="cat-titulo">Selecionar Categoria</h2>
        <div class="form-field">
            <label for="cat-divisao">Divisão *</label>
            <select id="cat-divisao" name="divisao" required><option value="">— Selecione —</option></select>
        </div>
        <div class="form-field">
            <label for="cat-classe">Classe de idade *</label>
            <select id="cat-classe" name="classe" required><option value="">— Selecione —</option></select>
        </div>
        <div class="form-field">
            <label>Sexo (do cadastro)</label>
            <input type="text" id="cat-sexo-display" readonly class="ag-input-readonly">
            <input type="hidden" name="sexo" id="cat-sexo" value="">
        </div>
        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-dialog-close="dialog-categoria">Cancelar</button>
            <button type="button" class="btn" id="cat-btn-prosseguir" data-prosseguir-categoria disabled>Prosseguir para Pagamento →</button>
        </div>
    </form>
</dialog>

<!-- ============================ DIÁLOGO 2: PAGAMENTO ============================ -->
<dialog id="dialog-inscricao" class="lay-dialogo">
    <form method="post" id="form-inscricao">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_inscricao">
        <input type="hidden" name="id_evento" id="insc-id-evento" value="">
        <input type="hidden" name="divisao" id="insc-divisao" value="">
        <input type="hidden" name="classe" id="insc-classe" value="">
        <input type="hidden" name="sexo" id="insc-sexo" value="">
        <h2 id="insc-titulo">Inscrição</h2>
        <div id="insc-vagas-box" class="lay-dialogo-aviso ok u-hidden">
            Vagas restantes para esta categoria: <strong id="insc-vagas-num">—</strong>
        </div>
        <div class="lay-dialogo-valor-box" id="insc-valor-box">
            <div class="lay-dialogo-valor-linha"><span id="insc-item-nome">—</span><span id="insc-val-base">—</span></div>
            <div class="lay-dialogo-valor-linha"><span>Desconto</span><span id="insc-val-pct">—</span></div>
            <div class="lay-dialogo-valor-linha lay-dialogo-valor-final"><span>Valor com Desconto</span><span id="insc-val-final">—</span></div>
        </div>
        <div class="form-field u-mt-14">
            <label>Forma de pagamento *</label>
            <div class="lay-dialogo-metodo-grid">
                <label class="lay-dialogo-metodo-card" id="insc-met-pix"><input type="radio" name="billing_type" value="PIX" checked><span class="icone" aria-hidden="true">🟢</span>PIX</label>
                <label class="lay-dialogo-metodo-card" id="insc-met-boleto"><input type="radio" name="billing_type" value="BOLETO"><span class="icone" aria-hidden="true">📄</span>Boleto</label>
                <label class="lay-dialogo-metodo-card" id="insc-met-cartao"><input type="radio" name="billing_type" value="CREDIT_CARD"><span class="icone" aria-hidden="true">💳</span>Cartão</label>
            </div>
        </div>
        <div class="form-field u-hidden" id="insc-parcelas-wrap">
            <label for="insc-installments">Parcelamento *</label>
            <select id="insc-installments" name="installments"><option value="1">1x (à vista)</option></select>
            <p class="c-hint">Máximo conforme o valor.</p>
        </div>
        <div id="insc-erro-vaga" class="lay-dialogo-aviso err u-hidden u-mt-12">
            Infelizmente não há mais vagas para a categoria <strong id="insc-erro-cat">—</strong>.
        </div>
        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-voltar-categoria>← Voltar</button>
            <button type="submit" class="btn" id="insc-btn-finalizar">Finalizar Inscrição</button>
        </div>
    </form>
</dialog>

<!-- ============================ DIÁLOGO 3: CARTÃO ============================ -->
<dialog id="dialog-insc-cartao" class="lay-dialogo">
    <form method="post" id="form-insc-cartao" autocomplete="off" novalidate>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="confirmar_inscricao">
        <input type="hidden" name="billing_type" value="CREDIT_CARD">
        <input type="hidden" name="id_evento" id="card-insc-id-evento" value="">
        <input type="hidden" name="divisao" id="card-insc-divisao" value="">
        <input type="hidden" name="classe" id="card-insc-classe" value="">
        <input type="hidden" name="sexo" id="card-insc-sexo" value="">
        <input type="hidden" name="installments" id="card-insc-installments" value="1">
        <h2 id="card-insc-titulo">Cartão — Inscrição</h2>
        <p class="c-info-box"><span id="card-insc-info">—</span></p>
        <p class="muted c-hint c-hint--md">Os dados do cartão são enviados diretamente ao Asaas e <strong>não são armazenados</strong> em nosso sistema.</p>
        <?php if ($isSandbox): ?>
            <div class="lay-dialogo-cc-aviso"><strong>Ambiente de teste (sandbox).</strong> Use o cartão <code>4000 0000 0000 0010</code>, validade futura (ex.: <code>12/2030</code>) e CVV <code>123</code>.</div>
        <?php endif; ?>
        <div class="form-field"><label for="cc-number-insc">Número do cartão *</label><input type="text" id="cc-number-insc" name="cc_number" required inputmode="numeric" autocomplete="cc-number" maxlength="19" placeholder="0000 0000 0000 0000"></div>
        <div class="form-field"><label for="cc-holder-insc">Nome do titular (como impresso no cartão) *</label><input type="text" id="cc-holder-insc" name="cc_holder" required autocomplete="cc-name" maxlength="80"></div>
        <div class="lay-dialogo-cc-grid-3">
            <div class="form-field"><label for="cc-expiry-month-insc">Mês *</label><input type="text" id="cc-expiry-month-insc" name="cc_expiry_month" required inputmode="numeric" autocomplete="cc-exp-month" maxlength="2" placeholder="MM"></div>
            <div class="form-field"><label for="cc-expiry-year-insc">Ano *</label><input type="text" id="cc-expiry-year-insc" name="cc_expiry_year" required inputmode="numeric" autocomplete="cc-exp-year" maxlength="4" placeholder="AAAA"></div>
            <div class="form-field"><label for="cc-cvv-insc">CVV *</label><input type="text" id="cc-cvv-insc" name="cc_cvv" required inputmode="numeric" autocomplete="cc-csc" maxlength="4" placeholder="123"></div>
        </div>
        <div class="form-field"><label for="cc-cpf-insc">CPF do titular *</label><input type="text" id="cc-cpf-insc" name="cc_cpf" required inputmode="numeric" maxlength="14" placeholder="000.000.000-00" value="<?= $cpfOk ? htmlspecialchars((string) ($cpfCheck['cpf'] ?? ''), ENT_QUOTES, 'UTF-8') : '' ?>"></div>
        <div class="lay-dialogo-cc-grid-2">
            <div class="form-field"><label for="cc-postal-insc">CEP *</label><input type="text" id="cc-postal-insc" name="cc_postal" required inputmode="numeric" maxlength="9" placeholder="00000-000"></div>
            <div class="form-field"><label for="cc-address-number-insc">Número do endereço *</label><input type="text" id="cc-address-number-insc" name="cc_address_number" required maxlength="10" placeholder="Ex.: 123"></div>
        </div>
        <div class="form-field"><label for="cc-phone-insc">Telefone *</label><input type="text" id="cc-phone-insc" name="cc_phone" required inputmode="numeric" maxlength="15" placeholder="(71) 99999-9999"></div>
        <div class="lay-dialogo-acoes">
            <button type="button" class="btn btn-secondary" data-voltar-inscricao>← Voltar</button>
            <button type="submit" class="btn">Pagar Inscrição</button>
        </div>
    </form>
</dialog>

<!-- ==== JSON blobs para o JS ==== -->
<script type="application/json" id="ag-itens"><?= json_encode($itensEvento, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?></script>
<script type="application/json" id="ag-comp-info"><?= json_encode($compInfoDialog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?></script>
<script type="application/json" id="ag-div-texto"><?= json_encode(REGRAS_DIVISOES, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?></script>
<script type="application/json" id="ag-cls-texto"><?= json_encode(REGRAS_CLASSES, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?></script>
<script type="application/json" id="ag-sexo-texto"><?= json_encode(REGRAS_SEXOS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}' ?></script>
<?php if ($urlParaAbrir !== null): ?>
<script type="application/json" id="ag-url-abrir"><?= json_encode($urlParaAbrir, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>

<?php
$js = ['layout_cad_usuario_agenda'];
require_once __DIR__ . '/../lay/rodape.php';