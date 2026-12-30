/* ==========================================================================
   /lay/layout.js — JS global do site FBAF

   Consolidou:
     - /lay/layout_dialogo.js (LAYDialogo namespace)
     - Helpers duplicados de layout_cad_pagamento.js e layout_cad_recupera.js

   Carregado em TODAS as páginas via /lay/rodape.php.

   Contém:
     - Namespace window.LAYDialogo (helpers para diálogos modais)
     - Auto-open de <dialog data-auto-open="1">
     - Fechar dialog via [data-dialog-close="id-do-dialog"]
     - Confirm em submit via <form data-confirm="mensagem">
     - Seleção visual de cards com radio escondido
       (.lay-dialogo-tipo-option e .lay-dialogo-metodo-card)
   ========================================================================== */
(function () {
    'use strict';

    /* -------- 1. Namespace LAYDialogo ---------------------------------- */

    window.LAYDialogo = (function () {
        function fmtBR(v) {
            return 'R$ ' + Number(v).toFixed(2).replace('.', ',');
        }

        function abrir(id) {
            var d = document.getElementById(id);
            if (d) d.showModal();
        }

        function fechar(id) {
            var d = document.getElementById(id);
            if (d) d.close();
        }

        function metodoSelecionado(formSelector) {
            var el = document.querySelector(formSelector + ' input[name="billing_type"]:checked');
            return el ? el.value : null;
        }

        /* Atualiza .selected nos cards de radio (tipo + método).
           Aceita seletor opcional para restringir o escopo. */
        function atualizarSelecaoVisual(formSelector) {
            var scope = formSelector || '';
            var sel1 = scope ? scope + ' .lay-dialogo-tipo-option'   : '.lay-dialogo-tipo-option';
            var sel2 = scope ? scope + ' .lay-dialogo-metodo-card'   : '.lay-dialogo-metodo-card';

            document.querySelectorAll(sel1).forEach(function (card) {
                var radio = card.querySelector('input[type="radio"]');
                if (radio && radio.checked) card.classList.add('selected');
                else card.classList.remove('selected');
            });
            document.querySelectorAll(sel2).forEach(function (card) {
                var radio = card.querySelector('input[type="radio"]');
                if (radio && radio.checked) card.classList.add('selected');
                else card.classList.remove('selected');
            });
        }

        /* Popula <select> de parcelas por faixa de valor:
           < 50 → 1x; 50..89 → 2x; ≥ 90 → 6x */
        function popularParcelas(valor, sel) {
            if (!sel) return;
            var maxP = 1;
            if (valor >= 90) maxP = 6;
            else if (valor >= 50) maxP = 2;
            sel.innerHTML = '';
            for (var i = 1; i <= maxP; i++) {
                var opt = document.createElement('option');
                opt.value = i;
                opt.textContent = i + 'x de ' + fmtBR(valor / i) + (i === 1 ? ' (à vista)' : '');
                sel.appendChild(opt);
            }
        }

        return {
            fmtBR: fmtBR,
            abrir: abrir,
            fechar: fechar,
            metodoSelecionado: metodoSelecionado,
            atualizarSelecaoVisual: atualizarSelecaoVisual,
            popularParcelas: popularParcelas
        };
    })();

    /* -------- 2. Auto-open de dialogs --------------------------------- */
    function autoAbrirDialogs() {
        document.querySelectorAll('dialog[data-auto-open="1"]').forEach(function (d) {
            try { d.showModal(); } catch (e) { /* já aberto */ }
        });
    }

    /* -------- 3. Delegação global de eventos -------------------------- */
    function initDelegacao() {
    // [data-dialog-close="id"] — fecha o dialog indicado
    document.addEventListener('click', function (e) {
        var closer = e.target.closest('[data-dialog-close]');
        if (!closer) return;
        var id = closer.dataset.dialogClose;
        if (!id) return;
        var dlg = document.getElementById(id);
        if (dlg) dlg.close();
    });

    // <form data-confirm="msg"> — confirmação nativa antes do submit
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (form && form.dataset && form.dataset.confirm) {
            if (!confirm(form.dataset.confirm)) e.preventDefault();
        }
    });

    // Seleção visual de radio-cards (delegação por change)
    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t && t.type === 'radio' && t.closest('.lay-dialogo-tipo-option, .lay-dialogo-metodo-card')) {
            LAYDialogo.atualizarSelecaoVisual();
        }
    });

    // Auto-submit de <select data-auto-submit>
    document.addEventListener('change', function (e) {
        if (e.target.matches && e.target.matches('select[data-auto-submit]')) {
            if (e.target.form) e.target.form.submit();
        }
    });

    // Preview de imagem em <input type="file" data-preview-img="idImg"
    //                                     [data-preview-placeholder="idPh"]>
    document.addEventListener('change', function (e) {
        var input = e.target;
        if (!input.matches || !input.matches('input[type="file"][data-preview-img]')) return;
        var imgId = input.dataset.previewImg;
        var phId  = input.dataset.previewPlaceholder;
        var img = document.getElementById(imgId);
        var ph  = phId ? document.getElementById(phId) : null;
        if (input.files && input.files[0] && img) {
            var reader = new FileReader();
            reader.onload = function (ev) {
                img.src = ev.target.result;
                img.classList.remove('u-hidden');
                if (ph) ph.classList.add('u-hidden');
            };
            reader.readAsDataURL(input.files[0]);
        }
    });
}

/* -------- Avisos: expandir/recolher "Ver todos" -------------------- */
window.evtAlternarAvisos = function (btn) {
    var lista = document.getElementById('aviso-lista');
    if (!lista) return;
    var expandido = lista.classList.toggle('expandido');
    if (expandido) {
        btn.textContent = 'Ver menos';
    } else {
        btn.textContent = 'Ver todos avisos (' + btn.dataset.total + ')';
    }
};


    /* -------- 4. Init ------------------------------------------------- */
    function init() {
        autoAbrirDialogs();
        initDelegacao();
        // marca .selected em cards cujos radios já vieram checados do HTML
        LAYDialogo.atualizarSelecaoVisual();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
