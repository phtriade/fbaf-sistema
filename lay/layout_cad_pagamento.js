/* ==========================================================================
   /lay/layout_cad_pagamento.js — Lógica exclusiva de usuario_pagamento.php
   Carregado via $js = ['layout_cad_pagamento'] em cad/usuario_pagamento.php

   Depende de /lay/layout.js (global) já carregado via rodape.php:
     - window.LAYDialogo (fmtBR, atualizarSelecaoVisual, popularParcelas)
     - auto-open de dialogs, [data-dialog-close], [data-confirm]
     - seleção visual de radio-cards

   Aqui só fica o que é específico do fluxo de anuidade:
     - Leitura do JSON #pag-valores-anuidade
     - Recálculo de valor (base / desconto / final) ao trocar tipo/método
     - Recálculo de parcelas a partir dos VALORES
     - Prosseguir (PIX/Boleto → submit; Cartão → abre dialog do cartão)
     - Voltar do dialog do cartão para o dialog de método
     - Abertura automática de URL via #pag-url-abrir
   ========================================================================== */
(function () {
    'use strict';

    var _VALORES = null;

    function getJson(id, fallback) {
        var el = document.getElementById(id);
        if (!el) return fallback;
        try { return JSON.parse(el.textContent); } catch (e) { return fallback; }
    }

    function getValores() {
        if (_VALORES === null) _VALORES = getJson('pag-valores-anuidade', {});
        return _VALORES;
    }

    /* ---- Recalcula a caixa de valor (base / % / final) --------------- */
    function atualizarValor() {
        var tipoEl = document.querySelector('input[name="tipo_anuidade"]:checked');
        var metodoEl = document.querySelector('input[name="billing_type"]:checked');
        var box = document.getElementById('anu-valor-box');
        if (!box) return;

        if (!tipoEl) { box.classList.add('u-hidden'); return; }
        var dados = getValores()[tipoEl.value];
        if (!dados) { box.classList.add('u-hidden'); return; }

        var usarComVista = (metodoEl && (metodoEl.value === 'PIX' || metodoEl.value === 'BOLETO'));
        var pct        = usarComVista ? dados.pct_com_vista   : dados.pct_sem_vista;
        var valorFinal = usarComVista ? dados.valor_com_vista : dados.valor_sem_vista;

        document.getElementById('anu-val-base').textContent  = LAYDialogo.fmtBR(dados.base);
        document.getElementById('anu-val-pct').textContent   = pct + '%';
        document.getElementById('anu-val-final').textContent = LAYDialogo.fmtBR(valorFinal);
        box.classList.remove('u-hidden');
    }

    /* ---- Recalcula o <select> de parcelas (só Cartão) ---------------- */
    function atualizarParcelas() {
        var tipoEl = document.querySelector('input[name="tipo_anuidade"]:checked');
        var metodoEl = document.querySelector('input[name="billing_type"]:checked');
        var wrap = document.getElementById('anu-parcelas-wrap');
        var sel  = document.getElementById('anu-installments');
        if (!wrap || !sel) return;

        if (!metodoEl || metodoEl.value !== 'CREDIT_CARD' || !tipoEl) {
            wrap.classList.add('u-hidden');
            return;
        }

        var dados = getValores()[tipoEl.value];
        if (!dados) { wrap.classList.add('u-hidden'); return; }

        // Cartão NÃO recebe desconto à vista → usa valor_sem_vista
        LAYDialogo.popularParcelas(dados.valor_sem_vista, sel);
        wrap.classList.remove('u-hidden');
    }

    function onChange() {
        LAYDialogo.atualizarSelecaoVisual();
        atualizarValor();
        atualizarParcelas();
    }

    /* ---- Prosseguir: PIX/Boleto → submit; Cartão → abre dialog ------- */
    function handleProsseguir() {
        var tipoEl = document.querySelector('input[name="tipo_anuidade"]:checked');
        if (!tipoEl) { alert('Escolha o tipo de anuidade.'); return; }
        var metodoEl = document.querySelector('input[name="billing_type"]:checked');
        if (!metodoEl) { alert('Escolha a forma de pagamento.'); return; }

        if (metodoEl.value === 'CREDIT_CARD') {
            var sel = document.getElementById('anu-installments');
            var parcelas = sel ? sel.value : '1';

            var dlgMetodo = document.getElementById('dialog-anuidade-metodo');
            if (dlgMetodo) dlgMetodo.close();

            document.getElementById('card-anu-tipo').value = tipoEl.value;
            document.getElementById('card-anu-installments').value = parcelas;

            var titulo = document.getElementById('card-anu-titulo');
            if (titulo) {
                titulo.textContent = 'Cartão — Anuidade ' + tipoEl.value + ' (' + parcelas + 'x)';
            }

            var dados = getValores()[tipoEl.value];
            var info = document.getElementById('card-anu-info');
            if (info && dados) {
                var valorTotal = dados.valor_sem_vista;
                var vlParc = valorTotal / parseInt(parcelas, 10);
                if (parseInt(parcelas, 10) === 1) {
                    info.textContent = 'À vista: ' + LAYDialogo.fmtBR(valorTotal);
                } else {
                    info.textContent = parcelas + 'x de ' + LAYDialogo.fmtBR(vlParc) +
                                       ' (total ' + LAYDialogo.fmtBR(valorTotal) + ')';
                }
            }

            var formCard = document.getElementById('form-anuidade-cartao');
            if (formCard) formCard.reset();
            document.getElementById('card-anu-tipo').value = tipoEl.value;
            document.getElementById('card-anu-installments').value = parcelas;

            document.getElementById('dialog-anuidade-cartao').showModal();
        } else {
            document.getElementById('form-anuidade-metodo').submit();
        }
    }

    /* ---- Voltar do dialog do cartão → dialog de método --------------- */
    function handleVoltar() {
        var cartao = document.getElementById('dialog-anuidade-cartao');
        if (cartao && cartao.open) cartao.close();
        var metodo = document.getElementById('dialog-anuidade-metodo');
        if (metodo) metodo.showModal();
    }

    /* ---- Init -------------------------------------------------------- */
    function init() {
        // Delegação de cliques específicos desta página
        document.addEventListener('click', function (e) {
            if (e.target.closest('[data-prosseguir-anuidade]'))       { handleProsseguir(); return; }
            if (e.target.closest('[data-voltar-metodo-anuidade]'))   { handleVoltar();     return; }
        });

        // Change nos radios do dialog de anuidade
        document.addEventListener('change', function (e) {
            if (e.target.name === 'tipo_anuidade' || e.target.name === 'billing_type') {
                onChange();
            }
        });

        // Inicializa defaults do dialog "Escolher Anuidade" (se presente)
        var dlg = document.getElementById('dialog-anuidade-metodo');
        if (dlg) {
            var com = document.getElementById('opt-competidor');
            var fil = document.getElementById('opt-filiado');
            if (com && !com.querySelector('input').disabled) {
                com.querySelector('input').checked = true;
            } else if (fil && !fil.querySelector('input').disabled) {
                fil.querySelector('input').checked = true;
            }
            var metPix = document.getElementById('met-pix');
            if (metPix) metPix.querySelector('input').checked = true;
            onChange();
        }

        // Abre URL em nova aba (se pag-url-abrir existir)
        var url = getJson('pag-url-abrir', null);
        if (url) {
            window.open(url, '_blank', 'noopener');
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();