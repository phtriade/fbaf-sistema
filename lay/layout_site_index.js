/* /lay/layout_site_index.js — rolagem de fotos e janela do destaque */
(function () {
    'use strict';

    var INTERVALO = 3000;   // tempo entre uma imagem e outra
    var DESLIZE   = 700;    // duração do deslize para a esquerda

    var trilho = document.querySelector('[data-rolagem]');
    if (trilho && trilho.children.length > 1) {
        setInterval(function () {
            if (document.hidden) return;
            trilho.style.transition = 'transform ' + DESLIZE + 'ms ease-in-out';
            trilho.style.transform = 'translateX(-100%)';
            setTimeout(function () {
                // a primeira vai para o fim: looping sem salto
                trilho.style.transition = 'none';
                trilho.appendChild(trilho.firstElementChild);
                trilho.style.transform = 'translateX(0)';
            }, DESLIZE + 30);
        }, INTERVALO);
    }

    var dlg = document.getElementById('dlg-destaque');
    document.addEventListener('click', function (e) {
        if (dlg && e.target.closest('[data-abrir-destaque]')) dlg.showModal();
    });
})();
