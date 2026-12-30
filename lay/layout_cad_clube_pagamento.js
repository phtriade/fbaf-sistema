/* ==========================================================================
   /lay/layout_cad_clube_pagamento.js — Lógica de clube_pagamento.php
   Carregado via $js = ['layout_cad_clube_pagamento'] em cad/clube_pagamento.php

   Depende de /lay/layout.js (global):
     - LAYDialogo.fmtBR / popularParcelas / atualizarSelecaoVisual
     - auto-open de dialogs, [data-dialog-close], [data-confirm]
     - seleção visual de radio-cards (.lay-dialogo-metodo-card)

   Fluxo de 3 dialogs:
     D1 (evento+membro) → prosseguir → D2 (método+valor)
     D2 → PIX/Boleto  → submit do form-metodo
     D2 → Cartão      → D3 (cartão) → submit do form-cartao
     D3 → voltar → D2
     D2 → voltar → D1
   ========================================================================== */
(function () {
    'use strict';

    var _COMBOS = null;

    function getCombos() {
        if (_COMBOS === null) {
            var el = document.getElementById('cp-combos');
            try { _COMBOS = JSON.parse(el.textContent); } catch (e) { _COMBOS = {}; }
        }
        return _COMBOS;
    }

    function comboDe(eventoKey, membroId) {
        return getCombos()[eventoKey + ':' + membroId] || null;
    }

    /* ---- D1: abrir --------------------------------------------------- */
    function handleAbrirInscricao() {
        var form = document.getElementById('cp-form-evm');
        if (form) form.reset();
        document.getElementById('cp-dialog-evm').showModal();
    }

    /* ---- D2: recálculo de valor ------------------------------------- */
    function atualizarValorMetodo() {
        var ev = document.getElementById('cp-met-evento').value;
        var mem = document.getElementById('cp-met-membro').value;
        var combo = comboDe(ev, mem);
        if (!combo) return;

        var metodoEl = document.querySelector('#cp-form-metodo input[name="billing_type"]:checked');
        var usarVista = (metodoEl && (metodoEl.value === 'PIX' || metodoEl.value === 'BOLETO'));
        var pct = usarVista ? combo.pct_com_vista : combo.pct_sem_vista;
        var val = usarVista ? combo.valor_com_vista : combo.valor_sem_vista;

        document.getElementById('cp-val-base').textContent  = LAYDialogo.fmtBR(combo.base);
        document.getElementById('cp-val-pct').textContent   = pct + '%';
        document.getElementById('cp-val-final').textContent = LAYDialogo.fmtBR(val);
    }

    /* ---- D2: parcelas (só Cartão) ----------------------------------- */
    function atualizarParcelasMetodo() {
        var ev = document.getElementById('cp-met-evento').value;
        var mem = document.getElementById('cp-met-membro').value;
        var combo = comboDe(ev, mem);
        var wrap = document.getElementById('cp-parcelas-wrap');
        var sel = document.getElementById('cp-installments');

        var metodoEl = document.querySelector('#cp-form-metodo input[name="billing_type"]:checked');
        if (!combo || !metodoEl || metodoEl.value !== 'CREDIT_CARD') {
            wrap.classList.add('u-hidden');
            return;
        }

        LAYDialogo.popularParcelas(combo.valor_sem_vista, sel);
        wrap.classList.remove('u-hidden');
    }

    function onChangeMetodo() {
        atualizarValorMetodo();
        atualizarParcelasMetodo();
    }

    /* ---- D1 → D2 ---------------------------------------------------- */
    function handleProsseguirEventoMembro() {
        var ev = document.getElementById('cp-evento').value;
        var mem = document.getElementById('cp-membro').value;
        if (!ev) { alert('Selecione um evento.'); return; }
        if (!mem) { alert('Selecione um integrante.'); return; }

        var combo = comboDe(ev, mem);
        if (!combo) {
            alert('Não foi possível calcular o valor (item de custa ausente ou dados incompletos).');
            return;
        }

        document.getElementById('cp-dialog-evm').close();

        document.getElementById('cp-met-evento').value = ev;
        document.getElementById('cp-met-membro').value = mem;

        var titulo = document.getElementById('cp-met-titulo');
        if (titulo) titulo.textContent = 'Forma de pagamento — ' + combo.membroNome;

        document.getElementById('cp-val-nome').textContent = combo.eventoNome;

        var metPix = document.getElementById('cp-met-pix');
        if (metPix) metPix.querySelector('input').checked = true;

        LAYDialogo.atualizarSelecaoVisual('#cp-form-metodo');
        onChangeMetodo();
        document.getElementById('cp-dialog-metodo').showModal();
    }

    /* ---- D2 → D3 (cartão) ou submit (PIX/Boleto) -------------------- */
    function handleProsseguirMetodo() {
        var ev = document.getElementById('cp-met-evento').value;
        var mem = document.getElementById('cp-met-membro').value;
        var combo = comboDe(ev, mem);
        if (!combo) { alert('Dados do combo não encontrados.'); return; }

        var metodoEl = document.querySelector('#cp-form-metodo input[name="billing_type"]:checked');
        if (!metodoEl) { alert('Escolha a forma de pagamento.'); return; }

        if (metodoEl.value === 'CREDIT_CARD') {
            var sel = document.getElementById('cp-installments');
            var parcelas = sel ? sel.value : '1';

            document.getElementById('cp-dialog-metodo').close();

            document.getElementById('cp-card-evento').value = ev;
            document.getElementById('cp-card-membro').value = mem;
            document.getElementById('cp-card-installments').value = parcelas;

            var info = document.getElementById('cp-card-info');
            var valorTotal = combo.valor_sem_vista;
            if (info) {
                if (parseInt(parcelas, 10) === 1) {
                    info.textContent = 'À vista: ' + LAYDialogo.fmtBR(valorTotal);
                } else {
                    info.textContent = parcelas + 'x de '
                        + LAYDialogo.fmtBR(valorTotal / parseInt(parcelas, 10))
                        + ' (total ' + LAYDialogo.fmtBR(valorTotal) + ')';
                }
            }

            var formCard = document.getElementById('cp-form-cartao');
            if (formCard) formCard.reset();
            document.getElementById('cp-card-evento').value = ev;
            document.getElementById('cp-card-membro').value = mem;
            document.getElementById('cp-card-installments').value = parcelas;

            document.getElementById('cp-dialog-cartao').showModal();
        } else {
            document.getElementById('cp-form-metodo').submit();
        }
    }

    /* ---- Voltar: D2 → D1 e D3 → D2 ---------------------------------- */
    function handleVoltarEventoMembro() {
        document.getElementById('cp-dialog-metodo').close();
        document.getElementById('cp-dialog-evm').showModal();
    }

    function handleVoltarMetodo() {
        var dCartao = document.getElementById('cp-dialog-cartao');
        if (dCartao && dCartao.open) dCartao.close();
        document.getElementById('cp-dialog-metodo').showModal();
    }

    /* ---- Init ------------------------------------------------------- */
    function init() {
        document.addEventListener('click', function (e) {
            if (e.target.closest('[data-abrir-inscricao]'))  { handleAbrirInscricao(); return; }
            if (e.target.closest('[data-prosseguir-evm]'))   { handleProsseguirEventoMembro(); return; }
            if (e.target.closest('[data-voltar-evm]'))       { handleVoltarEventoMembro(); return; }
            if (e.target.closest('[data-prosseguir-metodo]')){ handleProsseguirMetodo(); return; }
            if (e.target.closest('[data-voltar-metodo]'))    { handleVoltarMetodo(); return; }
        });

        document.addEventListener('change', function (e) {
            if (e.target.closest && e.target.closest('#cp-form-metodo')
                && e.target.name === 'billing_type'
            ) {
                onChangeMetodo();
            }
        });

        // Auto-open de URL pendente
        var elUrl = document.getElementById('cp-url-abrir');
        if (elUrl) {
            try {
                var url = JSON.parse(elUrl.textContent);
                if (url) window.open(url, '_blank', 'noopener');
            } catch (e) { /* ignore */ }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();