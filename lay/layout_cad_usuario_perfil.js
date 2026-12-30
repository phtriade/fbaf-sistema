/* ==========================================================================
   /lay/layout_cad_usuario_perfil.js — Lógica de usuario_perfil.php
   Carregado via $js = ['layout_cad_usuario_perfil'] em cad/usuario_perfil.php

   Depende de /lay/layout.js (global):
     - data-preview-img (preview de foto)
     - data-dialog-close
     - auto-open etc.

   Aqui só o específico:
     - Repopular selects de divisão quando dtNasc muda
     - Visual .selected nos .clube-opt
     - Abrir dialog de mudança de clube (data-abrir-clube)
   ========================================================================== */
(function () {
    'use strict';

    /* ---- Cálculo de opções de divisão por idade ---------------------- */
    function calcularOpcoes(dtNasc) {
        if (!dtNasc) return ['Não'];
        var nasc = new Date(dtNasc + 'T00:00:00');
        if (isNaN(nasc.getTime())) return ['Não'];
        var hoje = new Date();
        hoje.setHours(0, 0, 0, 0);
        if (nasc > hoje) return ['Não'];
        var idade = hoje.getFullYear() - nasc.getFullYear();
        var mes = hoje.getMonth() - nasc.getMonth();
        if (mes < 0 || (mes === 0 && hoje.getDate() < nasc.getDate())) {
            idade--;
        }
        if (idade <= 14) return ['Não', 'SUB15', 'SUB18', 'SUB21', 'ADULTO'];
        if (idade <= 17) return ['Não', 'SUB18', 'SUB21', 'ADULTO'];
        if (idade <= 20) return ['Não', 'SUB21', 'ADULTO'];
        if (idade <= 49) return ['Não', 'ADULTO'];
        if (idade <= 64) return ['Não', '50+', 'ADULTO'];
        return ['Não', '65+', '50+', 'ADULTO'];
    }

    function atualizarDivisoes() {
        var dtNascEl = document.getElementById('dtNasc');
        if (!dtNascEl) return;
        var dtNasc = dtNascEl.value;
        var opcoes = calcularOpcoes(dtNasc);
        ['divBare', 'divComp', 'divRec'].forEach(function (id) {
            var sel = document.getElementById(id);
            if (!sel) return;
            var atual = sel.value;
            sel.innerHTML = '';
            opcoes.forEach(function (op) {
                var opt = document.createElement('option');
                opt.value = op;
                opt.textContent = op;
                if (op === atual) opt.selected = true;
                sel.appendChild(opt);
            });
            var achou = false;
            for (var i = 0; i < sel.options.length; i++) {
                if (sel.options[i].value === atual) { achou = true; break; }
            }
            if (!achou) sel.value = opcoes[0];
        });
    }

    /* ---- Delegação de eventos ---------------------------------------- */
    function init() {
        var dtNascEl = document.getElementById('dtNasc');
        if (dtNascEl) {
            dtNascEl.addEventListener('change', atualizarDivisoes);
        }

        // Seleção visual dos clubes no dialog
        document.addEventListener('change', function (e) {
            if (e.target.name === 'idClubePedido') {
                document.querySelectorAll('#form-clube .clube-opt').forEach(function (el) {
                    var r = el.querySelector('input[type="radio"]');
                    if (r && r.checked) el.classList.add('selected');
                    else el.classList.remove('selected');
                });
            }
        });

        // Abrir dialog de mudança de clube
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-abrir-clube]');
            if (!btn) return;
            var form = document.getElementById('form-clube');
            if (form) form.reset();
            document.querySelectorAll('#form-clube .clube-opt').forEach(function (el) {
                el.classList.remove('selected');
            });
            var dlg = document.getElementById('dialog-clube');
            if (dlg) dlg.showModal();
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();