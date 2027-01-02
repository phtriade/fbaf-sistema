/* /lay/layout_fin_credito.js — abre os diálogos de registro */
document.addEventListener('click', function (e) {
    var botao = e.target.closest('[data-dialog-open]');
    if (!botao) return;
    var dlg = document.getElementById(botao.dataset.dialogOpen);
    if (dlg) dlg.showModal();
});
