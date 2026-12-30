/* ==========================================================================
   /lay/layout_cad.js — JS específico do módulo /cad

   Depende de /lay/layout.js (LAYDialogo + delegações globais).
   Carregado automaticamente por /lay/rodape.php em páginas do módulo /cad
   (mesmo mecanismo que já carrega layout_evt.js).

   Convenção de prefixo dos globais deste arquivo: cad*
   (evt* → /evt · fin* → /fin · adm* → /adm)

   Contém:
     - cadAlternarAvisos() — expandir/recolher o bloco de avisos da home
   ========================================================================== */
(function () {
    'use strict';

    /* -------- 1. Avisos da home: expandir/recolher "Ver todos" -------- */

    window.cadAlternarAvisos = function (btn) {
        var lista = document.getElementById('aviso-lista');
        if (!lista) return;
        var expandido = lista.classList.toggle('expandido');
        btn.textContent = expandido ? 'Ver menos' : 'Ver todos avisos';
    };

    /* -------- 2. Init ------------------------------------------------- */

    function init() {
        // Sem inicialização automática por enquanto.
        // Novas funções do módulo /cad que precisem rodar no DOMContentLoaded
        // devem ser chamadas aqui.
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();