/* ==========================================================================
   /lay/layout_evt.js — JS específico do módulo /evt

   Depende de /lay/layout.js (LAYDialogo + delegações globais).
   Carregado automaticamente por /lay/rodape.php em páginas do módulo /evt.

   Contém:
     1. Modalidade → tipo (evento_edit.php: competicao)
     2. Categorias master + itens (evento_edit.php: competicao)
     3. Votação — ajustar campos numéricos (evento_edit.php: votacao)
     4. Votação — limite de seleção "multiplo" (votacao.php)
     5. Resultados — helpers de tabela/diálogo (votacao_resultados.php)

   Funções que dependem de dados PHP usam window.EVT_* injetados inline:
     - window.EVT_MODALIDADES_TIPO      (evento_edit.php)
     - window.EVT_VOTACAO_MAX_SELECAO   (votacao.php)
     - window.EVT_VOTACOES / SISTEMAS / APURACAO (votacao_resultados.php)
   ========================================================================== */
(function () {
    'use strict';

    /* -------- 1. Modalidade → tipo (evento: competicao) ---------------- */

    window.atualizarTipoModalidade = function () {
        var sel = document.getElementById('idModalidade');
        var lbl = document.getElementById('modalidade-tipo-label');
        if (!sel || !lbl) return;

        var mapa = window.EVT_MODALIDADES_TIPO || {};
        var id = sel.value;
        if (!id || !mapa[id]) {
            lbl.textContent = '—';
            return;
        }
        lbl.textContent = mapa[id];
    };

    /* -------- 2. Categorias: master + itens --------------------------- */

    window.toggleTodasCategorias = function (master) {
        var itens = document.querySelectorAll('.evt-cat-item');
        itens.forEach(function (cb) { cb.checked = master.checked; });
    };

    window.sincronizarTodasCategorias = function () {
        var master = document.getElementById('evt-todas-categorias');
        if (!master) return;
        var itens = document.querySelectorAll('.evt-cat-item');
        var todos = true;
        itens.forEach(function (cb) { if (!cb.checked) todos = false; });
        master.checked = todos;
    };

    /* -------- 3. Votação: ajustar campos numéricos -------------------- */

    window.ajustarCamposVotacao = function () {
        var sis = document.getElementById('sistema');
        var nv  = document.getElementById('numVotos');
        var nw  = document.getElementById('numVencedores');
        if (!sis || !nv || !nw) return;

        var forcado = (sis.value === 'simples' || sis.value === 'qualitativo');
        if (forcado) {
            nv.value = 1; nv.readOnly = true;
            nw.value = 1; nw.readOnly = true;
        } else {
            nv.readOnly = false;
            nw.readOnly = false;
        }
    };

    /* -------- 4. Votação: limite de seleção em "multiplo" ------------ */

    window.evtVotacaoMultiploInit = function () {
        var max = parseInt(window.EVT_VOTACAO_MAX_SELECAO || 0, 10);
        if (!max || max < 1) return;

        var form = document.getElementById('form-voto');
        if (!form) return;

        form.addEventListener('change', function (e) {
            if (!e.target.matches('input[name="votos_multi[]"]')) return;
            var marcados = form.querySelectorAll('input[name="votos_multi[]"]:checked');
            if (marcados.length > max) {
                e.target.checked = false;
                alert('Você pode selecionar no máximo ' + max + ' opção(ões).');
            }
        });
    };

    /* -------- 5. Resultados: helpers ---------------------------------- */

    window.evtEscapar = function (s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
        });
    };

    window.evtMostrarDesc = function (id) {
        var curta = document.getElementById('curta-' + id);
        var completa = document.getElementById('completa-' + id);
        if (!curta || !completa) return;
        curta.style.display = 'none';
        completa.style.display = 'inline';
    };

    window.evtVerVotacao = function (id) {
        var votacoes = window.EVT_VOTACOES || [];
        var sistemas = window.EVT_SISTEMAS || {};
        var apuracao = window.EVT_APURACAO || {};

        var v = null;
        for (var i = 0; i < votacoes.length; i++) {
            if (parseInt(votacoes[i].ID, 10) === parseInt(id, 10)) {
                v = votacoes[i];
                break;
            }
        }
        if (!v) return;

        var desc   = (v.descricao || '').toString();
        var desc20 = desc.length > 20 ? desc.substring(0, 20) + '…' : desc;
        var sistema = (v.sistema || '').toString();
        var apu = apuracao[String(id)] || { opcoes: [], abstencoes: 0, naoVotaram: 0 };

        var html = '';
        html += '<div class="res-dialog-linha"><strong>Descrição</strong><span>' + evtEscapar(desc20) + '</span></div>';
        html += '<div class="res-dialog-linha"><strong>Sistema de Votação</strong><span>' + evtEscapar(sistemas[sistema] || sistema) + '</span></div>';

        html += '<div class="res-dialog-opcoes">';
        if (apu.opcoes && apu.opcoes.length) {
            for (var j = 0; j < apu.opcoes.length; j++) {
                var op = apu.opcoes[j];
                html += '<div class="res-dialog-opcoes-linha">' +
                            '<span>' + evtEscapar(op.texto) + '</span>' +
                            '<span><strong>' + parseInt(op.votos, 10) + '</strong> voto(s)</span>' +
                        '</div>';
            }
        } else {
            html += '<div class="res-dialog-opcoes-linha"><span>—</span><span>0 voto(s)</span></div>';
        }
        html += '</div>';

        html += '<div class="res-dialog-linha"><strong>Abstenções:</strong><span>' + parseInt(apu.abstencoes, 10) + '</span></div>';
        html += '<div class="res-dialog-linha"><strong>Não Votaram</strong><span>' + parseInt(apu.naoVotaram, 10) + '</span></div>';

        document.getElementById('dv-titulo').textContent = 'Situação — Votação #' + id;
        document.getElementById('dv-conteudo').innerHTML = html;

        if (window.LAYDialogo && LAYDialogo.abrir) {
            LAYDialogo.abrir('dialog-ver-votacao');
        } else {
            document.getElementById('dialog-ver-votacao').showModal();
        }
    };

    window.evtAbrirDialogEnviar = function (btn) {
        var id   = btn.dataset.eventoId;
        var desc = btn.dataset.eventoDesc || '';
        var temAta   = btn.dataset.temAta === '1';
        var temAudit = btn.dataset.temAudit === '1';

        document.getElementById('form-enviar').reset();
        document.getElementById('env-id-evento').value = id;
        document.getElementById('env-titulo').textContent = 'Enviar Arquivo — ' + desc;

        var sel = document.getElementById('env-tipo');
        if (!temAta && temAudit) {
            sel.value = 'relatorio';
        } else if (temAta && !temAudit) {
            sel.value = 'auditoria';
        } else {
            sel.value = 'relatorio';
        }

        if (window.LAYDialogo && LAYDialogo.abrir) {
            LAYDialogo.abrir('dialog-enviar');
        } else {
            document.getElementById('dialog-enviar').showModal();
        }
    };

    /* -------- 6. Init ------------------------------------------------- */

    function init() {
        atualizarTipoModalidade();
        ajustarCamposVotacao();
        evtVotacaoMultiploInit();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();