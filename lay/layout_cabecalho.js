// /lay/layout_cabecalho.js
function toggleMenuPublico(e) {
    if (e) e.stopPropagation();
    var dd = document.getElementById('menu-dropdown-publico');
    var btn = document.getElementById('btn-menu-publico');
    if (!dd) return;
    var aberto = dd.classList.toggle('aberto');
    if (btn) btn.setAttribute('aria-expanded', aberto ? 'true' : 'false');
}

document.addEventListener('click', function (ev) {
    var dd = document.getElementById('menu-dropdown-publico');
    var btn = document.getElementById('btn-menu-publico');
    if (!dd || !dd.classList.contains('aberto')) return;
    if (dd.contains(ev.target) || (btn && btn.contains(ev.target))) return;
    dd.classList.remove('aberto');
    if (btn) btn.setAttribute('aria-expanded', 'false');
});

document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') {
        var dd = document.getElementById('menu-dropdown-publico');
        var btn = document.getElementById('btn-menu-publico');
        if (dd && dd.classList.contains('aberto')) {
            dd.classList.remove('aberto');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        }
    }
});