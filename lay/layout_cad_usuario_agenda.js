/* ==========================================================================
   /lay/layout_cad_usuario_agenda.js — Lógica de usuario_agenda.php
   Carregado via $js = ['layout_cad_usuario_agenda'] em cad/usuario_agenda.php

   Depende de /lay/layout.js (global):
     - LAYDialogo.fmtBR / popularParcelas / atualizarSelecaoVisual
     - auto-open de dialogs, [data-dialog-close]
     - seleção visual de radio-cards (.lay-dialogo-metodo-card)

   Fluxo de 3 dialogs:
     D1 (categoria) → prosseguir → D2 (método+valor)
     D2 → PIX/Boleto  → submit do form-inscricao
     D2 → Cartão      → intercepta submit → D3 (cartão) → submit do form-insc-cartao
     D3 → voltar → D2
     D2 → voltar → D1
   ========================================================================== */
(function () {
    'use strict';

    var _DATA = null;

    function getJson(id, fallback) {
        var el = document.getElementById(id);
        if (!el) return fallback;
        try { return JSON.parse(el.textContent); } catch (e) { return fallback; }
    }

    function getData() {
        if (_DATA === null) {
            _DATA = {
                ITENS:      getJson('ag-itens',      {}),
                COMP_INFO:  getJson('ag-comp-info',  {}),
                DIV_TEXTO:  getJson('ag-div-texto',  {}),
                CLS_TEXTO:  getJson('ag-cls-texto',  {}),
                SEXO_TEXTO: getJson('ag-sexo-texto', {})
            };
        }
        return _DATA;
    }

    function itemDoEvento(idEvento) { return getData().ITENS[String(idEvento)] || null; }
    function compInfo(idEvento)     { return getData().COMP_INFO[String(idEvento)] || null; }

    /* ---- Popular selects de divisão/classe --------------------------- */
    function popularDivisoes(sel, divs) {
        var D = getData().DIV_TEXTO;
        sel.innerHTML = '<option value="">— Selecione —</option>';
        divs.forEach(function (d) {
            var opt = document.createElement('option');
            opt.value = d;
            opt.textContent = D[d] || d;
            sel.appendChild(opt);
        });
    }

    function popularClasses(sel, classes) {
        var C = getData().CLS_TEXTO;
        sel.innerHTML = '<option value="">— Selecione —</option>';
        classes.forEach(function (c) {
            var opt = document.createElement('option');
            opt.value = (c === '') ? 'A' : c;
            opt.textContent = (c === '') ? 'Adulto' : (C[c] || c);
            sel.appendChild(opt);
        });
    }

    function montarCategoriaJS(div, cls, sexo) {
        div = (div || '').toUpperCase();
        cls = (cls || '').toUpperCase();
        sexo = (sexo || '').toUpperCase();
        if (div === 'I' || div === 'PI') return div;
        var cat = div + cls;
        if (div !== 'VI') cat += sexo;
        return cat;
    }

    function atualizarBotaoCategoria() {
        var div = document.getElementById('cat-divisao').value;
        var cls = document.getElementById('cat-classe').value;
        var btn = document.getElementById('cat-btn-prosseguir');
        if (btn) btn.disabled = !(div !== '' && cls !== '');
    }

    /* ---- D1: abrir --------------------------------------------------- */
    function handleAbrirInscricao(btn) {
        var idEvento = btn.dataset.eventoId;
        var info = compInfo(idEvento);
        if (!info) { alert('Inscrição indisponível para este evento.'); return; }

        var S = getData().SEXO_TEXTO;

        document.getElementById('cat-id-evento').value = idEvento;
        document.getElementById('cat-titulo').textContent = 'Selecionar Categoria';
        popularDivisoes(document.getElementById('cat-divisao'), info.divisoes);
        popularClasses(document.getElementById('cat-classe'), info.classes);
        document.getElementById('cat-sexo-display').value = S[info.sexo] || info.sexo || '—';
        document.getElementById('cat-sexo').value = info.sexo || '';
        document.getElementById('cat-btn-prosseguir').disabled = true;
        document.getElementById('dialog-categoria').showModal();
    }

    /* ---- D1 → D2 ---------------------------------------------------- */
    function handleProsseguirCategoria() {
        var idEvento = document.getElementById('cat-id-evento').value;
        var info = compInfo(idEvento);
        if (!info) return;

        var div    = document.getElementById('cat-divisao').value;
        var clsRaw = document.getElementById('cat-classe').value;
        var sexo   = document.getElementById('cat-sexo').value;

        if (div === '' || clsRaw === '') { alert('Selecione a divisão e a classe.'); return; }
        var cls = (clsRaw === 'A') ? '' : clsRaw;

        document.getElementById('dialog-categoria').close();

        // Preenche hidden do form D2
        var form2 = document.getElementById('form-inscricao');
        form2.reset();
        document.getElementById('insc-id-evento').value = idEvento;
        document.getElementById('insc-divisao').value   = div;
        document.getElementById('insc-classe').value    = cls;
        document.getElementById('insc-sexo').value      = sexo;

        // Título
        var dados = itemDoEvento(idEvento);
        document.getElementById('insc-titulo').textContent =
            'Inscrição — ' + (dados ? (dados.nomeComp || 'Competição') : 'Competição');

        // Método padrão: PIX
        var metPix = document.getElementById('insc-met-pix');
        if (metPix) metPix.querySelector('input').checked = true;

        // Vagas da categoria
        var vagasBox     = document.getElementById('insc-vagas-box');
        var vagasNum     = document.getElementById('insc-vagas-num');
        var erroBox      = document.getElementById('insc-erro-vaga');
        var erroCat      = document.getElementById('insc-erro-cat');
        var btnFinalizar = document.getElementById('insc-btn-finalizar');

        var vagasMap = info.vagasPorCategoria || {};
        var chave    = div + '|' + cls;
        var vagas    = vagasMap[chave];

        if (vagas !== undefined) {
            vagasBox.classList.remove('u-hidden');
            vagasNum.textContent = vagas;
            vagasBox.classList.remove('ok', 'err');
            vagasBox.classList.add(vagas > 0 ? 'ok' : 'err');
        } else {
            vagasBox.classList.add('u-hidden');
        }

        if (vagas !== undefined && vagas <= 0) {
            erroCat.textContent = montarCategoriaJS(div, cls, sexo);
            erroBox.classList.remove('u-hidden');
            btnFinalizar.disabled = true;
            btnFinalizar.classList.add('disabled');
        } else {
            erroBox.classList.add('u-hidden');
            btnFinalizar.disabled = false;
            btnFinalizar.classList.remove('disabled');
        }

        onChangeInsc();
        document.getElementById('dialog-inscricao').showModal();
    }

    /* ---- D2 → D1 (voltar) ------------------------------------------- */
    function handleVoltarCategoria() {
        var d = document.getElementById('dialog-inscricao');
        if (d && d.open) d.close();
        document.getElementById('dialog-categoria').showModal();
    }

    /* ---- D2: recálculo de valor e parcelas -------------------------- */
    function atualizarValorInsc() {
        var idEvento = document.getElementById('insc-id-evento').value;
        var metodoEl = document.querySelector('#form-inscricao input[name="billing_type"]:checked');
        var dados = itemDoEvento(idEvento);
        if (!dados) return;

        var usarComVista = (metodoEl && (metodoEl.value === 'PIX' || metodoEl.value === 'BOLETO'));
        var pct = usarComVista ? dados.pct_com_vista   : dados.pct_sem_vista;
        var val = usarComVista ? dados.valor_com_vista : dados.valor_sem_vista;

        document.getElementById('insc-item-nome').textContent = dados.nome;
        document.getElementById('insc-val-base').textContent  = LAYDialogo.fmtBR(dados.base);
        document.getElementById('insc-val-pct').textContent   = pct + '%';
        document.getElementById('insc-val-final').textContent = LAYDialogo.fmtBR(val);
    }

    function atualizarParcelasInsc() {
        var idEvento = document.getElementById('insc-id-evento').value;
        var metodoEl = document.querySelector('#form-inscricao input[name="billing_type"]:checked');
        var wrap = document.getElementById('insc-parcelas-wrap');
        var sel  = document.getElementById('insc-installments');

        if (!metodoEl || metodoEl.value !== 'CREDIT_CARD') {
            wrap.classList.add('u-hidden');
            return;
        }
        var dados = itemDoEvento(idEvento);
        if (!dados) { wrap.classList.add('u-hidden'); return; }

        LAYDialogo.popularParcelas(dados.valor_sem_vista, sel);
        wrap.classList.remove('u-hidden');
    }

    function onChangeInsc() {
        atualizarValorInsc();
        atualizarParcelasInsc();
    }

    /* ---- D2 → D3 (intercepta submit quando cartão) ------------------ */
    function handleSubmitFormInscricao(e) {
        var metodoEl = document.querySelector('#form-inscricao input[name="billing_type"]:checked');
        if (!metodoEl || metodoEl.value !== 'CREDIT_CARD') return; // deixa submeter

        e.preventDefault();
        var idEvento = document.getElementById('insc-id-evento').value;
        var dados = itemDoEvento(idEvento);
        if (!dados) { alert('Inscrição indisponível.'); return; }

        var sel = document.getElementById('insc-installments');
        var parcelas = sel ? sel.value : '1';

        document.getElementById('dialog-inscricao').close();

        // Preenche hidden do form D3
        var formCard = document.getElementById('form-insc-cartao');
        formCard.reset();
        document.getElementById('card-insc-id-evento').value    = idEvento;
        document.getElementById('card-insc-divisao').value      = document.getElementById('insc-divisao').value;
        document.getElementById('card-insc-classe').value       = document.getElementById('insc-classe').value;
        document.getElementById('card-insc-sexo').value         = document.getElementById('insc-sexo').value;
        document.getElementById('card-insc-installments').value = parcelas;

        // Título + info do cartão
        var titulo = document.getElementById('card-insc-titulo');
        if (titulo) titulo.textContent =
            'Cartão — ' + (dados.nomeComp || 'Inscrição') + ' (' + parcelas + 'x)';

        var info = document.getElementById('card-insc-info');
        var valorTotal = dados.valor_sem_vista;
        if (info) {
            if (parseInt(parcelas, 10) === 1) {
                info.textContent = 'À vista: ' + LAYDialogo.fmtBR(valorTotal);
            } else {
                info.textContent = parcelas + 'x de '
                    + LAYDialogo.fmtBR(valorTotal / parseInt(parcelas, 10))
                    + ' (total ' + LAYDialogo.fmtBR(valorTotal) + ')';
            }
        }

        document.getElementById('dialog-insc-cartao').showModal();
    }

    /* ---- D3 → D2 (voltar) ------------------------------------------- */
    function handleVoltarInscricao() {
        var cartaoDialog = document.getElementById('dialog-insc-cartao');
        if (cartaoDialog && cartaoDialog.open) cartaoDialog.close();
        document.getElementById('dialog-inscricao').showModal();
    }

    /* ---- Init ------------------------------------------------------- */
    function init() {
        document.addEventListener('click', function (e) {
            var abrir = e.target.closest('[data-abrir-inscricao]');
            if (abrir) { handleAbrirInscricao(abrir); return; }
            if (e.target.closest('[data-prosseguir-categoria]')) { handleProsseguirCategoria(); return; }
            if (e.target.closest('[data-voltar-categoria]'))     { handleVoltarCategoria();     return; }
            if (e.target.closest('[data-voltar-inscricao]'))     { handleVoltarInscricao();     return; }
        });

        document.addEventListener('change', function (e) {
            if (e.target.closest && e.target.closest('#form-inscricao')
                && e.target.name === 'billing_type'
            ) {
                onChangeInsc();
            }
            if (e.target.id === 'cat-divisao' || e.target.id === 'cat-classe') {
                atualizarBotaoCategoria();
            }
        });

        document.addEventListener('submit', function (e) {
            if (e.target && e.target.id === 'form-inscricao') {
                handleSubmitFormInscricao(e);
            }
        });

        // URL pendente (?open=)
        var url = getJson('ag-url-abrir', null);
        if (url) window.open(url, '_blank', 'noopener');
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();