<?php
// =========================================================================
// /evt/votacao_relatorio.php — Relatório de votação (PDF) para auditoria
//
// Acesso: Presidência (opcao_diretoria_atual() === 'Presidencia')
//
// GET: ?idEvento=NNN
//
// Gera PDF com 4 blocos:
//   1) Informações: título FBAF, descrição, dtIni, dtFim, sistema + explicação
//   2) Resultado: opções ranqueadas (mais votados → menos votados),
//      verde = vencedores, vermelho = não vencedores, % sobre votantes
//      (exclui abstenções e não votaram)
//   3) Estatística: quantidade de votantes, abstenções
//   4) Data do relatório, assinatura da Presidência, não votaram
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';
require_once __DIR__ . '/../sys/fn_log.php';
require_once __DIR__ . '/fn_evento.php';

inicia_sessao();
exigir_usuario();

if (opcao_diretoria_atual() !== 'Presidencia') {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Área restrita à Presidência.'];
    header('Location: /cad/usuario_votacao.php', true, 303);
    exit;
}

$idEvento = isset($_GET['idEvento']) ? (int) $_GET['idEvento'] : 0;
if ($idEvento <= 0) {
    http_response_code(400);
    exit('Votação inválida.');
}

$votacao = getVotacao($idEvento);
if ($votacao === false) {
    http_response_code(404);
    exit('Votação não encontrada.');
}

$tcpdfPath = __DIR__ . '/../sys/lib/tcpdf/tcpdf.php';
if (!is_file($tcpdfPath)) {
    http_response_code(500);
    exit('Biblioteca TCPDF não instalada em /sys/lib/tcpdf/. Consulte o administrador.');
}
require_once $tcpdfPath;

// =========================================================================
// Helpers de apuração (mesma lógica do votacao_resultados.php)
// =========================================================================

function _rel_totalEleitores(array $votacao): int
{
    $acesso = strtolower(trim((string) ($votacao['acesso'] ?? 'aberto')));
    try {
        if ($acesso === 'atleta') {
            $stmt = db()->query(
                "SELECT COUNT(*) FROM cad_usuario
                  WHERE acessFiliado = 'Competidor' AND regularidade = 'Ativo'"
            );
            return (int) $stmt->fetchColumn();
        }
        if ($acesso === 'diretoria') {
            $stmt = db()->query(
                "SELECT COUNT(*) FROM cad_usuario
                  WHERE acessDiretoria IS NOT NULL AND acessDiretoria <> '' AND acessDiretoria <> 'Não'"
            );
            return (int) $stmt->fetchColumn();
        }
        $stmt = db()->query('SELECT COUNT(*) FROM cad_usuario');
        return (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        app_log('[votacao_relatorio::_rel_totalEleitores] ' . $e->getMessage(), 'ERRO');
        return 0;
    }
}

function _rel_apurar(array $votacao): array
{
    $idEvento = (int) $votacao['ID'];
    $sistema  = strtolower(trim((string) ($votacao['sistema'] ?? 'simples')));

    $opcoesIdx = [];
    for ($i = 1; $i <= 9; $i++) {
        $txt = trim((string) ($votacao['opcao' . $i] ?? ''));
        if ($txt !== '') $opcoesIdx[$i] = $txt;
    }

    $votosPorOpcao = [];
    $reprovacoesPorOpcao = [];
    foreach ($opcoesIdx as $i => $txt) {
        $votosPorOpcao[$i] = 0;
        $reprovacoesPorOpcao[$i] = 0;
    }

    $abstencoes = 0;
    $totalRegistros = 0;

    try {
        $stmt = db()->prepare('SELECT * FROM evt_votacao_registro WHERE idEvento = :e');
        $stmt->execute([':e' => $idEvento]);
        while ($row = $stmt->fetch()) {
            $totalRegistros++;

            if ($sistema === 'aprovacao') {
                $todosAbster = true;
                foreach ($opcoesIdx as $i => $txt) {
                    $v = $row['voto' . $i] ?? null;
                    if ($v === 'S') {
                        $votosPorOpcao[$i]++;
                        $todosAbster = false;
                    } elseif ($v === 'N') {
                        $reprovacoesPorOpcao[$i]++;
                        $todosAbster = false;
                    }
                }
                if ($todosAbster) $abstencoes++;
            } else {
                foreach ($opcoesIdx as $i => $txt) {
                    $v = $row['voto' . $i] ?? null;
                    if ($v === 'S') {
                        $votosPorOpcao[$i]++;
                    }
                }
            }
        }
    } catch (PDOException $e) {
        app_log('[votacao_relatorio::_rel_apurar] ' . $e->getMessage(), 'ERRO');
    }

    // Votantes válidos = total de registros − abstenções
    $votantesValidos = max(0, $totalRegistros - $abstencoes);

    $listaOpcoes = [];
    foreach ($opcoesIdx as $i => $txt) {
        $votos = (int) $votosPorOpcao[$i];
        $pct = $votantesValidos > 0 ? round(($votos / $votantesValidos) * 100, 1) : 0.0;
        $listaOpcoes[] = [
            'texto'       => $txt,
            'votos'       => $votos,
            'reprovacoes' => (int) $reprovacoesPorOpcao[$i],
            'pct'         => $pct,
        ];
    }

    // Ordena por votos DESC, texto ASC
    usort($listaOpcoes, static function ($a, $b) {
        if ($b['votos'] !== $a['votos']) return $b['votos'] <=> $a['votos'];
        return strcmp($a['texto'], $b['texto']);
    });

    // Vencedores = top numVencedores (mínimo 1)
    $numVencedores = max(1, (int) ($votacao['numVencedores'] ?? 1));
    foreach ($listaOpcoes as $idx => &$op) {
        $op['vencedor'] = ($idx < $numVencedores && $op['votos'] > 0);
    }
    unset($op);

    $totalEleitores = _rel_totalEleitores($votacao);
    $naoVotaram = max(0, $totalEleitores - $totalRegistros);

    return [
        'opcoes'         => $listaOpcoes,
        'abstencoes'     => $abstencoes,
        'naoVotaram'     => $naoVotaram,
        'totalRegistros' => $totalRegistros,
        'votantesValidos'=> $votantesValidos,
        'totalEleitores' => $totalEleitores,
    ];
}

function _rel_sistemaExplicacao(string $sistema): string
{
    $map = [
        'simples'     => 'Maioria Simples: cada votante escolhe uma única opção. Vence a opção mais votada.',
        'qualitativo' => 'Maioria Qualitativa: cada votante escolhe uma única opção. Vence a opção mais votada (exige quórum qualificado quando aplicável).',
        'multiplo'    => 'Seleção Múltipla: cada votante pode escolher mais de uma opção (limite definido na votação). Vencem as mais votadas.',
        'aprovacao'   => 'Aprovação/Reprovação: para cada opção, o votante escolhe Aprovo, Reprovo ou Me Abstenho. Abstenções não entram no cômputo.',
    ];
    return $map[$sistema] ?? 'Sistema não reconhecido.';
}

// =========================================================================
// Apuração
// =========================================================================
$sistema = strtolower(trim((string) ($votacao['sistema'] ?? 'simples')));
$apuracao = _rel_apurar($votacao);

$descricao = trim((string) ($votacao['descricao'] ?? ''));
$dtIniFmt = !empty($votacao['dtIni']) ? date('d/m/Y', strtotime((string) $votacao['dtIni'])) : '—';
$dtFimFmt = !empty($votacao['dtFim']) ? date('d/m/Y', strtotime((string) $votacao['dtFim'])) : '—';
$sistemaLabel = [
    'simples'     => 'Maioria Simples',
    'qualitativo' => 'Maioria Qualitativa',
    'multiplo'    => 'Seleção Múltipla',
    'aprovacao'   => 'Aprovação/Reprovação',
][$sistema] ?? ucfirst($sistema);

// =========================================================================
// Gera o PDF
// =========================================================================
$pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator('FBAF — Sistema MIRA');
$pdf->SetAuthor('Federação Baiana de Arco e Flecha');
$pdf->SetTitle('Relatório de Votação — #' . $idEvento);
$pdf->SetMargins(15, 15, 15);
$pdf->SetAutoPageBreak(true, 15);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->AddPage();

// ---- Título ----
$pdf->SetFillColor(30, 58, 95);
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('helvetica', 'B', 14);
$pdf->Cell(0, 12, 'FEDERAÇÃO BAIANA DE ARCO E FLECHA', 0, 1, 'C', true);
$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(0, 6, 'Relatório de Votação — Auditoria', 0, 1, 'C', true);
$pdf->Ln(4);
$pdf->SetTextColor(0, 0, 0);

// ---- Bloco 1: Informações ----
$pdf->SetFont('helvetica', 'B', 11);
$pdf->SetFillColor(220, 232, 245);
$pdf->Cell(0, 8, '1. Informações da Votação', 0, 1, 'L', true);
$pdf->Ln(2);

$pdf->SetFont('helvetica', '', 10);
$pdf->SetFillColor(248, 248, 248);
$pdf->MultiCell(45, 6, 'Descrição', 1, 'L', true);
$pdf->MultiCell(135, 6, $descricao !== '' ? $descricao : '—', 1, 'L', false);
$pdf->Cell(45, 6, 'Abertura', 1, 0, 'L', true);
$pdf->Cell(135, 6, $dtIniFmt, 1, 1, 'L', false);
$pdf->Cell(45, 6, 'Encerramento', 1, 0, 'L', true);
$pdf->Cell(135, 6, $dtFimFmt, 1, 1, 'L', false);
$pdf->Cell(45, 6, 'Sistema', 1, 0, 'L', true);
$pdf->Cell(135, 6, $sistemaLabel, 1, 1, 'L', false);
$pdf->MultiCell(45, 6, 'Explicação', 1, 'L', true);
$pdf->MultiCell(135, 6, _rel_sistemaExplicacao($sistema), 1, 'L', false);
$pdf->Ln(4);

// ---- Bloco 2: Resultado ----
$pdf->SetFont('helvetica', 'B', 11);
$pdf->SetFillColor(220, 232, 245);
$pdf->Cell(0, 8, '2. Resultado', 0, 1, 'L', true);
$pdf->Ln(2);

$pdf->SetFont('helvetica', 'B', 9);
$pdf->SetFillColor(240, 240, 240);
$pdf->Cell(10, 6, '#', 1, 0, 'C', true);
$pdf->Cell(110, 6, 'Opção', 1, 0, 'L', true);
$pdf->Cell(25, 6, 'Votos', 1, 0, 'C', true);
$pdf->Cell(35, 6, '% votantes', 1, 1, 'C', true);

$pdf->SetFont('helvetica', '', 9);
$rank = 1;
foreach ($apuracao['opcoes'] as $op) {
    $fill = $op['vencedor'] ? [220, 252, 231] : [254, 226, 226]; // verde claro / vermelho claro
    $txtColor = $op['vencedor'] ? [22, 101, 52] : [153, 27, 27];
    $pdf->SetFillColor($fill[0], $fill[1], $fill[2]);
    $pdf->SetTextColor($txtColor[0], $txtColor[1], $txtColor[2]);

    $pdf->Cell(10, 6, $rank++, 1, 0, 'C', true);
    $pdf->Cell(110, 6, $op['texto'], 1, 0, 'L', true);
    $pdf->Cell(25, 6, (string) $op['votos'], 1, 0, 'C', true);
    $pdf->Cell(35, 6, number_format($op['pct'], 1, ',', '.') . '%', 1, 1, 'C', true);
}
$pdf->SetTextColor(0, 0, 0);
$pdf->Ln(2);

$pdf->SetFont('helvetica', 'I', 8);
$pdf->MultiCell(0, 5, 'Verde = vencedor(es). Vermelho = não vencedor(es). Percentual calculado sobre os votantes válidos (exclui abstenções e não votaram).', 0, 'L');
$pdf->Ln(4);

// ---- Bloco 3: Estatística ----
$pdf->SetFont('helvetica', 'B', 11);
$pdf->SetFillColor(220, 232, 245);
$pdf->Cell(0, 8, '3. Estatística', 0, 1, 'L', true);
$pdf->Ln(2);

$pdf->SetFont('helvetica', '', 10);
$pdf->SetFillColor(248, 248, 248);
$pdf->Cell(90, 6, 'Quantidade de Votantes', 1, 0, 'L', true);
$pdf->Cell(90, 6, (string) $apuracao['totalRegistros'], 1, 1, 'L', false);
$pdf->Cell(90, 6, 'Abstenções', 1, 0, 'L', true);
$pdf->Cell(90, 6, (string) $apuracao['abstencoes'], 1, 1, 'L', false);
$pdf->Cell(90, 6, 'Votantes válidos (sem abstenções)', 1, 0, 'L', true);
$pdf->Cell(90, 6, (string) $apuracao['votantesValidos'], 1, 1, 'L', false);
$pdf->Ln(4);

// ---- Bloco 4: Encerramento / assinatura ----
$pdf->SetFont('helvetica', 'B', 11);
$pdf->SetFillColor(220, 232, 245);
$pdf->Cell(0, 8, '4. Encerramento', 0, 1, 'L', true);
$pdf->Ln(2);

$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(90, 6, 'Data do Relatório', 1, 0, 'L', true);
$pdf->Cell(90, 6, date('d/m/Y H:i'), 1, 1, 'L', false);
$pdf->Cell(90, 6, 'Filiados que não votaram', 1, 0, 'L', true);
$pdf->Cell(90, 6, (string) $apuracao['naoVotaram'], 1, 1, 'L', false);
$pdf->Ln(14);

$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(90, 12, '', 'B', 1, 'C');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(90, 5, 'Presidência da Federação', 0, 1, 'C');

// ---- Saída ----
$arquivo = 'votacao_' . $idEvento . '_relatorio.pdf';

@gravaLog(usuario_id(), null, 'VOT_REL_PDF', "Gerou relatório PDF da votação $idEvento");

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $arquivo . '"');
$pdf->Output($arquivo, 'D');
exit;