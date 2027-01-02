<?php
// =========================================================================
// /fin/_init.php — Bootstrap do módulo financeiro
//
// Incluir no topo de TODAS as páginas de /fin:
//   require_once __DIR__ . '/_init.php';
//
// Gate do módulo:
//   - Exige login como USUÁRIO (clube → 403)
//   - NÃO exige acessFiliado != Visitante (página painel.php e download
//     de balanços ficam abertos a qualquer filiado logado)
//   - O bloqueio por "Visitante" fica em cada página que precisar
//     (ex.: movimentacao.php, previsao.php), não no gate do módulo
//
// Os botões do menu ficam em /lay/topo_federacao.php (fed_menu).
//
// CSS do módulo: /lay/layout_fin.css (auto-loaded por /lay/rodape.php)
// JS  do módulo: /lay/layout_fin.js  (auto-loaded por /lay/rodape.php)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';

inicia_sessao();

// -------------------------------------------------------------------------
// Gate de acesso ao módulo financeiro (login obrigatório, clube bloqueado)
// -------------------------------------------------------------------------
if (!usuario_logado()) {
    header('Location: /index.php', true, 303);
    exit;
}
if (usuario_tipo() !== 'usuario') {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    exit('Acesso negado. O módulo financeiro é restrito a filiados.');
}

// -------------------------------------------------------------------------
// Helpers de diretoria / menu / permissão
// -------------------------------------------------------------------------

function fin_opcao_dir_atual(): string
{
    return opcao_diretoria_atual() ?? 'Não';
}

/**
 * Mapa de permissões: chave da página → quem pode ver / editar.
 *
 * Chaves especiais:
 *   - "balanco"        → ver relatório (leitura) + baixar (todos) / editar = gerar PDF
 *   - "balanco_gerar"  → gerar relatório/PDF (Presidencia ou Financa)
 *   - "balanco_fechar" → fechar/reabrir ano (Financa)
 *   - "previsao"       → acessar a tela previsao.php (Presidencia ou Financa)
 *   - "custas"         → acessar a tela custas.php (Financa)
 *   - "categoria"      → gestão de classificações (Financa)
 *
 * O painel não tem chave — é sempre acessível para qualquer filiado logado.
 */
function fin_permissoes(): array
{
    return [
        'balanco' => [
            'ver'    => ['Não', 'Tecnica', 'Admin', 'Conselho', 'Presidencia', 'Financa'],
            'editar' => ['Presidencia', 'Financa'],   // gerar relatório / PDF
        ],
        'balanco_gerar' => [
            'ver'    => ['Presidencia', 'Financa'],
            'editar' => ['Presidencia', 'Financa'],
        ],
        'balanco_fechar' => [
            'ver'    => ['Financa'],
            'editar' => ['Financa'],
        ],
        'movimentacao' => [
            'ver'    => ['Conselho', 'Financa'],
            'editar' => ['Financa'],
        ],
        'patrimonio' => [
            'ver'    => ['Conselho', 'Financa'],
            'editar' => ['Financa'],
        ],
        'contestacao' => [
            'ver'    => ['Conselho', 'Financa'],
            'editar' => ['Conselho', 'Financa'],
        ],
        'previsao' => [
            'ver'    => ['Presidencia', 'Financa'],
            'editar' => ['Presidencia', 'Financa'],
        ],
        'custas' => [
            'ver'    => ['Financa'],
            'editar' => ['Financa'],
        ],
        'divida' => [
            'ver'    => ['Financa'],
            'editar' => ['Financa'],
        ],
        'multa' => [
            'ver'    => ['Financa'],
            'editar' => ['Financa'],
        ],
        'categoria' => [
            'ver'    => ['Financa'],
            'editar' => ['Financa'],
        ],
    ];
}

function fin_pode(string $chave, string $acao = 'ver'): bool
{
    $perm = fin_permissoes();
    if (!isset($perm[$chave][$acao])) {
        return false;
    }
    return in_array(fin_opcao_dir_atual(), $perm[$chave][$acao], true);
}

function fin_exigir(string $chave, string $acao = 'ver'): void
{
    if (!fin_pode($chave, $acao)) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        exit('Acesso negado.');
    }
}

/**
 * Exige que o usuário logado seja de uma das diretorias informadas.
 * @param string[] $opcoes
 */
function fin_exigir_diretoria(array $opcoes): void
{
    if (!in_array(fin_opcao_dir_atual(), $opcoes, true)) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        exit('Acesso negado.');
    }
}

// -------------------------------------------------------------------------
// Indicadores financeiros (ano atual) — mantidos para compatibilidade
// -------------------------------------------------------------------------

function fin_calcular_indicadores(int $ano): array
{
    $res = [
        'ano'         => $ano,
        'arrecadacao' => 0.0,
        'despesas'    => 0.0,
        'saldo'       => 0.0,
        'tem_dados'   => false,
    ];
    try {
        $stmt = db()->prepare(
            'SELECT c.sentido, SUM(m.valor) AS total
               FROM fin_movimento m
               JOIN fin_classificacao c ON c.ID = m.idClass
              WHERE YEAR(m.dt) = :ano
              GROUP BY c.sentido'
        );
        $stmt->execute([':ano' => $ano]);
        while ($row = $stmt->fetch()) {
            $res['tem_dados'] = true;
            if ($row['sentido'] === 'entrada') {
                $res['arrecadacao'] = (float) $row['total'];
            } elseif ($row['sentido'] === 'despesa') {
                $res['despesas'] = (float) $row['total'];
            }
        }
    } catch (PDOException $e) {
        app_log('[fin::fin_calcular_indicadores] ' . $e->getMessage(), 'ERRO');
    }
    $res['saldo'] = $res['arrecadacao'] - $res['despesas'];
    return $res;
}

function fin_dados_grafico(int $ano): array
{
    $labels  = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
    $entrada = array_fill(0, 12, 0.0);
    $despesa = array_fill(0, 12, 0.0);

    try {
        $stmt = db()->prepare(
            'SELECT MONTH(m.dt) AS mes, c.sentido, SUM(m.valor) AS total
               FROM fin_movimento m
               JOIN fin_classificacao c ON c.ID = m.idClass
              WHERE YEAR(m.dt) = :ano
              GROUP BY mes, c.sentido'
        );
        $stmt->execute([':ano' => $ano]);
        while ($row = $stmt->fetch()) {
            $m = ((int) $row['mes']) - 1;
            if ($m < 0 || $m > 11) continue;
            if ($row['sentido'] === 'entrada') {
                $entrada[$m] = (float) $row['total'];
            } elseif ($row['sentido'] === 'despesa') {
                $despesa[$m] = (float) $row['total'];
            }
        }
    } catch (PDOException $e) {
        app_log('[fin::fin_dados_grafico] ' . $e->getMessage(), 'ERRO');
    }

    $saldo = [];
    for ($i = 0; $i < 12; $i++) {
        $saldo[$i] = $entrada[$i] - $despesa[$i];
    }

    return ['labels' => $labels, 'entrada' => $entrada, 'despesa' => $despesa, 'saldo' => $saldo];
}