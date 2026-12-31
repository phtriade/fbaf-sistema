/* /lay/layout_site_clube.js — abre a apresentação completa do clube.
   O botão "Fechar" é tratado pelo layout.js (data-dialog-close). */
(function () {
    'use strict';
    document.addEventListener('click', function (e) {
        var botao = e.target.closest('[data-abrir-clube]');
        if (botao) {
            var dlg = document.getElementById(botao.getAttribute('data-abrir-clube'));
            if (dlg) dlg.showModal();
            return;
        }
        // clique fora da janela também fecha
        if (e.target.matches('dialog.clube-dialog')) {
            var r = e.target.getBoundingClientRect();
            if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) {
                e.target.close();
            }
        }
    });
})();
