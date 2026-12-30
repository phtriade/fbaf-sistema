/* ==========================================================================
   /lay/layout_fin.js — JS específico do módulo /fin

   Depende de /lay/layout.js (LAYDialogo + delegações globais).
   Carregado automaticamente por /lay/rodape.php em páginas do módulo /fin.

   Convenção de prefixo dos globais deste arquivo: fin*
   (evt* → /evt · cad* → /cad · adm* → /adm)

   Contém:
     - Gráficos Chart.js do painel (linha de evolução + barras prev x real)
     - Requer Chart.js carregado pela página (CDN) — early-return se ausente
     - Dados injetados pela página via window.FIN_GRAFICO / window.FIN_PREV_REAL
   ========================================================================== */
(function () {
    'use strict';

    /* -------- 1. Gráfico de evolução (linha) -------------------------- */

    function graficoEvolucao(canvasId, dados) {
        var el = document.getElementById(canvasId);
        if (!el) return;

        new Chart(el.getContext('2d'), {
            type: 'line',
            data: {
                labels: dados.labels,
                datasets: [
                    {
                        label: 'Entradas (acumulado)',
                        data: dados.entrada,
                        borderColor: '#15803d',
                        backgroundColor: 'rgba(21,128,61,.1)',
                        tension: .3, borderWidth: 2, pointRadius: 3, fill: false
                    },
                    {
                        label: 'Despesas (acumulado)',
                        data: dados.despesa,
                        borderColor: '#b91c1c',
                        backgroundColor: 'rgba(185,28,28,.1)',
                        tension: .3, borderWidth: 2, pointRadius: 3, fill: false
                    },
                    {
                        label: 'Saldo acumulado',
                        data: dados.saldo,
                        borderColor: '#1e3a5f',
                        backgroundColor: 'rgba(30,58,95,.1)',
                        tension: .3, borderWidth: 2, pointRadius: 3, borderDash: [5, 4], fill: false
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'bottom' },
                    tooltip: {
                        callbacks: {
                            label: function (item) {
                                return item.dataset.label + ': R$ ' +
                                    Number(item.parsed.y || 0).toLocaleString('pt-BR', {
                                        minimumFractionDigits: 2, maximumFractionDigits: 2
                                    });
                            }
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function (v) {
                                return 'R$ ' + Number(v).toLocaleString('pt-BR', {
                                    minimumFractionDigits: 0, maximumFractionDigits: 0
                                });
                            }
                        }
                    }
                }
            }
        });
    }

    /* -------- 2. Gráfico de barras (previsão x realizado) ------------- */

    function graficoBarras(canvasId, serie, corPrev) {
        var el = document.getElementById(canvasId);
        if (!el) return;

        var coresReal = serie.erro.map(function (e) {
            if (e >= 30) return '#dc2626';
            if (e >= 10) return '#f59e0b';
            return '#6b7280';
        });

        new Chart(el.getContext('2d'), {
            type: 'bar',
            data: {
                labels: serie.labels,
                datasets: [
                    { label: 'Previsto',  data: serie.previsto,  backgroundColor: corPrev,   borderRadius: 4, maxBarThickness: 42 },
                    { label: 'Realizado', data: serie.realizado, backgroundColor: coresReal, borderRadius: 4, maxBarThickness: 42 }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'bottom' },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                var i = ctx.dataIndex;
                                var lbl = ctx.dataset.label;
                                var v = Number(ctx.parsed.y || 0).toLocaleString('pt-BR', {
                                    minimumFractionDigits: 2, maximumFractionDigits: 2
                                });
                                var pct = serie.diff_pct[i];
                                var sinal = pct > 0 ? '+' : '';
                                var pctFmt = sinal + pct.toFixed(1).replace('.', ',') + '%';
                                return lbl + ': R$ ' + v +
                                    (lbl === 'Realizado' ? '  (' + pctFmt + ' vs previsto)' : '');
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        ticks: {
                            maxRotation: 40, minRotation: 0,
                            autoSkip: false,
                            font: { size: 11 }
                        }
                    },
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function (v) {
                                return 'R$ ' + Number(v).toLocaleString('pt-BR', {
                                    minimumFractionDigits: 0, maximumFractionDigits: 0
                                });
                            }
                        }
                    }
                }
            }
        });
    }

        /* -------- 3. Categoria (categoria.php) ---------------------------- */

    window.finCatAbrirNova = function () {
        document.getElementById('form-cat-action').value = 'insert';
        document.getElementById('form-cat-id').value = '';
        document.getElementById('form-cat-title').textContent = 'Incluir categoria';
        document.getElementById('form-cat').reset();
        document.getElementById('cat-sentido').value = 'entrada';
        document.getElementById('cat-bloco').value = 'ativo';
        document.getElementById('cat-circulante').value = 'sim';
        document.getElementById('dialog-cat').showModal();
    };

    window.finCatAbrirEditar = function (btn) {
        var d = btn.dataset;
        document.getElementById('form-cat-action').value = 'update';
        document.getElementById('form-cat-id').value = d.id || '';
        document.getElementById('form-cat-title').textContent = 'Editar categoria #' + (d.id || '');
        document.getElementById('cat-sentido').value = d.sentido || 'entrada';
        document.getElementById('cat-bloco').value = d.bloco || 'ativo';
        var circ = (d.circulante || 'sim').toLowerCase();
        document.getElementById('cat-circulante').value =
            (circ === 'não' || circ === 'nao') ? 'não' : 'sim';
        document.getElementById('cat-item').value = d.item || '';
        document.getElementById('cat-categoria').value = d.categoria || '';
        document.getElementById('dialog-cat').showModal();
    };

    /* -------- 4. Custas (custas.php) ---------------------------------- */

    window.finCustasAbrirNovoItem = function () {
        var d = document.getElementById('dialog-novo-item');
        document.getElementById('itemNovo').value = '';
        d.showModal();
        setTimeout(function () { document.getElementById('itemNovo').focus(); }, 50);
    };

    /* -------- 5. Movimentação (movimentacao.php) ---------------------- */

    window.finMovAbrirNovo = function () {
        document.getElementById('form-mov-action').value = 'insert';
        document.getElementById('form-mov-id').value = '';
        document.getElementById('form-mov-title').textContent = 'Incluir movimentação';
        document.getElementById('form-mov').reset();
        document.getElementById('dialog-mov').showModal();
    };

    window.finMovAbrirEditar = function (btn) {
        var d = btn.dataset;
        document.getElementById('form-mov-action').value = 'update';
        document.getElementById('form-mov-id').value = d.id || '';
        document.getElementById('form-mov-title').textContent =
            'Editar movimentação #' + (d.id || '');
        document.getElementById('mov-idClass').value = d.idclass || '';
        document.getElementById('mov-dt').value      = d.dt || '';
        document.getElementById('mov-valor').value   = d.valor || '';
        document.getElementById('mov-descricao').value = d.descricao || '';
        document.getElementById('dialog-mov').showModal();
    };

    window.finMovAbrirCsv = function () {
        document.getElementById('dialog-csv').showModal();
    };

    /* -------- 6. Arquivos (arquivos.php) ------------------------------ */

    window.finArqAbrirFoto = function (btn) {
        var idPat = btn.dataset.patId;
        var nome  = btn.dataset.patNome || '';

        document.getElementById('arq-form-foto').reset();
        document.getElementById('arq-foto-idpat').value = idPat;
        document.getElementById('arq-foto-titulo').textContent = 'Editar foto — ' + nome;

        var wrap = document.getElementById('arq-foto-thumbs');
        wrap.innerHTML = '';

        var itens = window.FIN_ARQ_ITENS || {};
        var item  = itens[idPat];
        if (item && item.fotos) {
            item.fotos.forEach(function (url, idx) {
                if (!url) return;
                var div = document.createElement('div');
                div.className = 'fin-dialog-thumb fin-dialog-thumb--clickable';
                div.title = 'Foto ' + (idx + 1) + ' — clique para ampliar';
                div.onclick = function () { finArqAbrirPreview(url); };
                var img = document.createElement('img');
                img.src = url;
                img.alt = 'Foto ' + (idx + 1);
                div.appendChild(img);
                wrap.appendChild(div);
            });
        }
        if (wrap.children.length === 0) {
            var v = document.createElement('div');
            v.className = 'fin-dialog-thumb-slot';
            v.textContent = 'Nenhuma foto cadastrada ainda.';
            wrap.appendChild(v);
        }
        document.getElementById('arq-dialog-foto').showModal();
    };

    window.finArqAbrirNota = function (btn) {
        var idPat   = btn.dataset.patId;
        var nome    = btn.dataset.patNome || '';
        var notaUrl = btn.dataset.notaUrl || '';

        document.getElementById('arq-form-nota').reset();
        document.getElementById('arq-nota-idpat').value = idPat;
        document.getElementById('arq-nota-titulo').textContent = 'Editar nota fiscal — ' + nome;

        var infoDiv  = document.getElementById('arq-nota-atual');
        var infoLink = document.getElementById('arq-nota-atual-link');
        if (notaUrl) {
            infoLink.href = notaUrl;
            infoDiv.classList.remove('u-hidden');
        } else {
            infoDiv.classList.add('u-hidden');
            infoLink.href = '#';
        }
        document.getElementById('arq-dialog-nota').showModal();
    };

    window.finArqAbrirPreview = function (url) {
        document.getElementById('arq-preview-img').src = url;
        document.getElementById('arq-dialog-preview').showModal();
    };

    /* fecha o preview via data-dialog-close já trata; este é fallback caso
       queiram limpar o src depois de fechar */
    document.addEventListener('close', function (e) {
        if (e.target && e.target.id === 'arq-dialog-preview') {
            var img = document.getElementById('arq-preview-img');
            if (img) img.src = '';
        }
    }, true);

    /* -------- 7. Prestação (prestacao.php) ---------------------------- */

    window.finPrestAbrirFoto = function (btn) {
        var idAud = btn.dataset.audId;
        var nome  = btn.dataset.patNome || '';

        document.getElementById('prest-form-foto').reset();
        document.getElementById('prest-foto-aud').value = idAud;
        document.getElementById('prest-foto-titulo').textContent = 'Enviar foto — ' + nome;

        var wrap = document.getElementById('prest-foto-thumbs');
        wrap.innerHTML = '';

        var itens = window.FIN_PREST_ITENS || {};
        var item  = itens[idAud];
        if (item && item.fotos) {
            item.fotos.forEach(function (url, idx) {
                if (!url) return;
                var div = document.createElement('div');
                div.className = 'fin-dialog-thumb';
                div.title = 'Foto ' + (idx + 1);
                var img = document.createElement('img');
                img.src = url;
                img.alt = 'Foto ' + (idx + 1);
                div.appendChild(img);
                wrap.appendChild(div);
            });
        }
        if (wrap.children.length === 0) {
            var v = document.createElement('div');
            v.className = 'fin-dialog-thumb-slot';
            v.textContent = 'Nenhuma foto ainda';
            wrap.appendChild(v);
        }
        document.getElementById('prest-dialog-foto').showModal();
    };

    window.finPrestAbrirMsg = function (btn) {
        var idAud = btn.dataset.audId;
        var nome  = btn.dataset.patNome || '';
        var msg   = btn.dataset.msg || '';

        document.getElementById('prest-form-msg').reset();
        document.getElementById('prest-msg-aud').value = idAud;
        document.getElementById('prest-msg-titulo').textContent = 'Relatório — ' + nome;
        var ta = document.getElementById('prest-msg-texto');
        ta.value = msg;
        var cont = document.getElementById('prest-msg-cont');
        if (cont) cont.textContent = String(msg.length);

        document.getElementById('prest-dialog-msg').showModal();
    };

    /* Contador genérico: <textarea data-counter-target="id-do-span"> */
    document.addEventListener('input', function (e) {
        if (e.target && e.target.matches && e.target.matches('textarea[data-counter-target]')) {
            var alvo = document.getElementById(e.target.dataset.counterTarget);
            if (alvo) alvo.textContent = String(e.target.value.length);
        }
    });


    /* -------- 8. Init ------------------------------------------------- */

    function init() {
        if (typeof Chart === 'undefined') return;

        if (window.FIN_GRAFICO) {
            graficoEvolucao('fin-grafico-evolucao', window.FIN_GRAFICO);
        }

        if (window.FIN_PREV_REAL) {
            var d = window.FIN_PREV_REAL;
            if (d.entrada && d.entrada.labels && d.entrada.labels.length > 0) {
                graficoBarras('fin-grafico-prev-entrada', d.entrada, '#86efac');
            }
            if (d.despesa && d.despesa.labels && d.despesa.labels.length > 0) {
                graficoBarras('fin-grafico-prev-despesa', d.despesa, '#fca5a5');
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
