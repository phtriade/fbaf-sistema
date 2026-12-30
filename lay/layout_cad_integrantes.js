/* ==========================================================================
   /lay/layout_cad_integrantes.js — Lógica de clube_integrantes.php
   Carregado via $js = ['layout_cad_integrantes'] em cad/clube_integrantes.php

   Depende de /lay/layout.js (global):
     - LAYDialogo.fmtBR
     - auto-open de dialogs, [data-dialog-close]
     - seleção visual de radio-cards

   Aqui só o que é específico de "gerar anuidade para integrante do clube":
     - Leitura do JSON #int-anuidades (mapa membro → valores)
     - Abrir dialog de anuidade a partir de botão [data-abrir-anuidade]
     - Recálculo de valor/parcelas ao trocar tipo/método
     - Prosseguir → submit (PIX/Boleto) ou abre dialog de cartão
     - Voltar do cartão para o dialog de anuidade
     - Auto-open de URL pendente via #int-url-abrir
   ========================================================================== */
(function () {
    'use strict';

    var _ANUIDADES = null;

    function getAnuidades() {
        if (_ANUIDADES === null) {
            var el = document.getElementById('int-anuidades');
            try { _ANUIDADES = JSON.parse(el.textContent); } catch (e) { _ANUIDADES = {}; }
        }
        return _ANUIDADES;
    }

    function dadosMembro(id) {
        return getAnuidades()[String(id)] || null;
    }

    function tipoSelecionado() {
        var r = document.querySelector('#form-anuidade input[name="tipo_anuidade"]:checked');
        return r ? r.value : '';
    }

    function metodoSelecionado() {
        var r = document.querySelector('#form-anuidade input[name="billing_type"]:checked');
        return r ? r.value : '';
    }

    /* ---- Recalcula caixa de valor ------------------------------------ */
    function atualizarValor() {
        var mId = document.getElementById('anu-membro-id').value;
        var tipo = tipoSelecionado();
        var met = metodoSelecionado();
        var dados = dadosMembro(mId);
        if (!dados || !tipo) return;
        var d = dados[tipo];
        if (!d) return;

        var usarComVista = (met === 'PIX' || met === 'BOLETO');
        var pct = usarComVista ? d.pct_com_vista : d.pct_sem_vista;
        var val = usarComVista ? d.valor_com_vista : d.valor_sem_vista;

        document.getElementById('anu-item-nome').textContent = 'Anuidade de ' + tipo;
        document.getElementById('anu-val-base').textContent = LAYDialogo.fmtBR(d.base);
        document.getElementById('anu-val-pct').textContent = pct + '%';
        document.getElementById('anu-val-final').textContent = LAYDialogo.fmtBR(val);
    }

    /* ---- Recalcula parcelas (regra: floor(valor/10), 1..6) ----------- */
    function atualizarParcelas() {
        var mId = document.getElementById('anu-membro-id').value;
        var tipo = tipoSelecionado();
        var met = metodoSelecionado();
        var wrap = document.getElementById('anu-parcelas-wrap');
        var sel = document.getElementById('anu-installments');
        if (!wrap || !sel) return;

        if (met !== 'CREDIT_CARD' || !tipo) {
            wrap.classList.add('u-hidden');
            return;
        }
        var dados = dadosMembro(mId);
        if (!dados || !dados[tipo]) {
            wrap.classList.add('u-hidden');
            return;
        }

        var valorCartao = dados[tipo].valor_sem_vista;
        var maxP = Math.max(1, Math.min(6, Math.floor(valorCartao / 10)));
        sel.innerHTML = '';
        for (var i = 1; i <= maxP; i++) {
            var opt = document.createElement('option');
            opt.value = i;
            opt.textContent = i + 'x de ' + LAYDialogo.fmtBR(valorCartao / i)
                            + (i === 1 ? ' (à vista)' : '');
            sel.appendChild(opt);
        }
        wrap.classList.remove('u-hidden');
    }

    function onChange() {
        atualizarValor();
        atualizarParcelas();
    }

    /* ---- Abrir dialog de anuidade para um membro -------------------- */
    function handleAbrir(btn) {
        var mId = btn.dataset.membroId;
        var dados = dadosMembro(mId);
        if (!dados) { alert('Integrante não encontrado.'); return; }

        if (!dados.Filiado && !dados.Competidor) {
            alert('Anuidade não configurada em Regime de Custas. Contate o administrador.');
            return;
        }

        var form = document.getElementById('form-anuidade');
        form.reset();
        document.getElementById('anu-membro-id').value = mId;

        var nomeExibir = dados.curto || dados.nome || '—';
        document.getElementById('anu-titulo').textContent = 'Pagar Anuidade — ' + nomeExibir;
        document.getElementById('anu-membro-nome').textContent = nomeExibir;
        document.getElementById('anu-reg-atual').textContent = dados.regularidade || '—';

        var optFil = document.getElementById('opt-filiado');
        var optCom = document.getElementById('opt-competidor');
        optFil.classList.toggle('disabled', !dados.Filiado);
        optFil.querySelector('input').disabled = !dados.Filiado;
        optCom.classList.toggle('disabled', !dados.Competidor);
        optCom.querySelector('input').disabled = !dados.Competidor;

        if (dados.Competidor) {
            optCom.querySelector('input').checked = true;
        } else if (dados.Filiado) {
            optFil.querySelector('input').checked = true;
        }

        var metPix = document.getElementById('met-pix');
        if (metPix) metPix.querySelector('input').checked = true;

        LAYDialogo.atualizarSelecaoVisual();
        onChange();
        document.getElementById('dialog-anuidade').showModal();
    }

    /* ---- Prosseguir: PIX/Boleto → submit; Cartão → dialog do cartão -- */
    function handleProsseguir() {
        var mId = document.getElementById('anu-membro-id').value;
        var tipo = tipoSelecionado();
        var met = metodoSelecionado();
        if (!tipo) { alert('Escolha o tipo de anuidade.'); return; }
        if (!met) { alert('Escolha a forma de pagamento.'); return; }

        var dados = dadosMembro(mId);
        if (!dados || !dados[tipo]) { alert('Dados do combo não encontrados.'); return; }

        if (met === 'CREDIT_CARD') {
            var sel = document.getElementById('anu-installments');
            var parcelas = sel ? sel.value : '1';

            document.getElementById('dialog-anuidade').close();

            document.getElementById('card-anu-membro-id').value = mId;
            document.getElementById('card-anu-tipo').value = tipo;
            document.getElementById('card-anu-installments').value = parcelas;

            var titulo = document.getElementById('card-anu-titulo');
            if (titulo) {
                titulo.textContent = 'Cartão — Anuidade ' + tipo
                    + ' (' + parcelas + 'x) — ' + (dados.curto || dados.nome);
            }

            var info = document.getElementById('card-anu-info');
            var valorTotal = dados[tipo].valor_sem_vista;
            if (info) {
                if (parseInt(parcelas, 10) === 1) {
                    info.textContent = 'À vista: ' + LAYDialogo.fmtBR(valorTotal);
                } else {
                    info.textContent = parcelas + 'x de '
                        + LAYDialogo.fmtBR(valorTotal / parseInt(parcelas, 10))
                        + ' (total ' + LAYDialogo.fmtBR(valorTotal) + ')';
                }
            }

            var formCard = document.getElementById('form-anu-cartao');
            if (formCard) formCard.reset();
            document.getElementById('card-anu-membro-id').value = mId;
            document.getElementById('card-anu-tipo').value = tipo;
            document.getElementById('card-anu-installments').value = parcelas;

            document.getElementById('dialog-anu-cartao').showModal();
        } else {
            document.getElementById('form-anuidade').submit();
        }
    }

    /* ---- Voltar: cartão → dialog de anuidade ----------------------- */
    function handleVoltar() {
        var dCartao = document.getElementById('dialog-anu-cartao');
        if (dCartao && dCartao.open) dCartao.close();
        document.getElementById('dialog-anuidade').showModal();
    }

    /* ---- Init ------------------------------------------------------- */
    function init() {
        // Delegação de cliques: abrir / prosseguir / voltar
        document.addEventListener('click', function (e) {
            var abrir = e.target.closest('[data-abrir-anuidade]');
            if (abrir) { handleAbrir(abrir); return; }
            if (e.target.closest('[data-prosseguir-anuidade]')) { handleProsseguir(); return; }
            if (e.target.closest('[data-voltar-anuidade]'))     { handleVoltar();     return; }
        });

        // Change nos radios do dialog de anuidade
        document.addEventListener('change', function (e) {
            if (e.target.closest && e.target.closest('#form-anuidade')
                && (e.target.name === 'tipo_anuidade' || e.target.name === 'billing_type')
            ) {
                onChange();
            }
        });

        // Auto-open de URL pendente
        var elUrl = document.getElementById('int-url-abrir');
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