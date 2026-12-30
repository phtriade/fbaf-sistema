<?php
// =========================================================================
// /fin/balanco_pdf.php — Gera o PDF do balanço de um ano
//
// GET: ?ano=YYYY
// Acesso: Presidencia ou Financa (fin_exigir('balanco_gerar','ver'))
//   → o download dos PDFs já gerados não passa por aqui; é servido
//     diretamente pela URL pública em /fin/doc/balancos/... (aba "Baixar")
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/fn_balanco.php';
require_once __DIR__ . '/../sys/fn_log.php';

// Só Presidencia ou Financa podem gerar o PDF
fin_exigir('balanco_gerar', 'ver');

$ano = isset($_GET['ano']) ? (int) $_GET['ano'] : 0;
if ($ano < 2000 || $ano > 2100) {
    http_response_code(400);
    exit('Ano inválido.');
}

$bal = calcularBalanco($ano);
if (!$bal['consistente']) {
    http_response_code(400);
    exit('Balanço inconsistente (ativo ≠ passivo). Gere o relatório e verifique antes de exportar.');
}

$tcpdfPath = __DIR__ . '/../sys/lib/tcpdf/tcpdf.php';
if (!is_file($tcpdfPath)) {
    http_response_code(500);
    exit('Biblioteca TCPDF não instalada em /sys/lib/tcpdf/. Consulte o administrador.');
}
require_once $tcpdfPath;

// -------------------------------------------------------------------------
// Gera o PDF
// -------------------------------------------------------------------------
$pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator('FBAF — Sistema MIRA');
$pdf->SetAuthor('Federação Baiana de Arco e Flecha');
$pdf->SetTitle('Balanço Patrimonial ' . $ano);
$pdf->SetMargins(15, 15, 15);
$pdf->SetAutoPageBreak(true, 15);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->AddPage();

$pdf->SetFillColor(30, 58, 95);
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('helvetica', 'B', 14);
$pdf->Cell(0, 12, 'FEDERAÇÃO BAIANA DE ARCO E FLECHA', 0, 1, 'C', true);
$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(0, 6, 'Balanço Patrimonial — ' . $ano, 0, 1, 'C', true);
$pdf->Cell(0, 6, '01/01/' . $ano . ' a 31/12/' . $ano, 0, 1, 'C', true);
$pdf->Ln(6);

$pdf->SetTextColor(0, 0, 0);

$desenhaSecao = function (string $titulo, array $secao, float $total) use ($pdf) {
    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->SetFillColor(240, 240, 240);
    $pdf->Cell(140, 8, $titulo, 0, 0, 'L', true);
    $pdf->Cell(40, 8, 'R$ ' . number_format($total, 2, ',', '.'), 0, 1, 'R', true);

    foreach ($secao as $cat) {
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->SetFillColor(248, 248, 248);
        $pdf->Cell(140, 6, $cat['categoria'], 0, 0, 'L', true);
        $pdf->Cell(40, 6, 'R$ ' . number_format($cat['total'], 2, ',', '.'), 0, 1, 'R', true);

        $pdf->SetFont('helvetica', '', 10);
        foreach ($cat['itens'] as $it) {
            $pdf->Cell(10, 5, '', 0, 0);
            $pdf->Cell(130, 5, $it['item'], 0, 0);
            $pdf->Cell(40, 5, 'R$ ' . number_format($it['valor'], 2, ',', '.'), 0, 1, 'R');
        }
    }
    $pdf->Ln(4);
};

// ATIVO
$pdf->SetFont('helvetica', 'B', 12);
$pdf->SetFillColor(220, 232, 245);
$pdf->Cell(140, 9, 'ATIVO', 0, 0, 'L', true);
$pdf->Cell(40, 9, 'R$ ' . number_format($bal['ativo']['total'], 2, ',', '.'), 0, 1, 'R', true);
$pdf->Ln(2);

$pdf->SetFont('helvetica', 'B', 11);
$pdf->Cell(0, 7, 'Circulante', 0, 1);
$desenhaSecao('', $bal['ativo']['circulante'], 0.0);
$pdf->SetFont('helvetica', 'B', 11);
$pdf->Cell(0, 7, 'Não Circulante', 0, 1);
$desenhaSecao('', $bal['ativo']['nao_circulante'], 0.0);

// PASSIVO
$pdf->SetFont('helvetica', 'B', 12);
$pdf->SetFillColor(220, 232, 245);
$pdf->Cell(140, 9, 'PASSIVO', 0, 0, 'L', true);
$pdf->Cell(40, 9, 'R$ ' . number_format($bal['passivo']['total'], 2, ',', '.'), 0, 1, 'R', true);
$pdf->Ln(2);

$pdf->SetFont('helvetica', 'B', 11);
$pdf->Cell(0, 7, 'Circulante', 0, 1);
$desenhaSecao('', $bal['passivo']['circulante'], 0.0);
$pdf->SetFont('helvetica', 'B', 11);
$pdf->Cell(0, 7, 'Não Circulante', 0, 1);
$desenhaSecao('', $bal['passivo']['nao_circulante'], 0.0);

// Rodapé
$pdf->Ln(10);
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(0, 5, 'Documento gerado em ' . date('d/m/Y H:i'), 0, 1, 'L');
$pdf->Ln(2);

$linhaAssinatura = function (string $rotulo) use ($pdf) {
    $pdf->Cell(60, 12, '', 'B', 1, 'C');
    $pdf->SetFont('helvetica', '', 9);
    $pdf->Cell(60, 5, $rotulo, 0, 1, 'C');
    $pdf->SetFont('helvetica', '', 10);
};

$pdf->SetFont('helvetica', '', 10);
$pdf->Ln(10);
$pdf->Cell(90, 5, 'Conselho Fiscal:', 0, 1);
$linhaAssinatura('Conselheiro 1');
$linhaAssinatura('Conselheiro 2');
$linhaAssinatura('Conselheiro 3');
$pdf->Ln(2);
$linhaAssinatura('Diretor de Finanças e Patrimônio');
$linhaAssinatura('Presidência da Federação');

// Grava no disco
$dir = __DIR__ . '/doc/balancos/';
if (!is_dir($dir)) @mkdir($dir, 0755, true);
$arquivo = 'balanco_' . $ano . '.pdf';
$caminhoAbsoluto = $dir . $arquivo;
$caminhoRelativo = '/fin/doc/balancos/' . $arquivo;

$pdf->Output($caminhoAbsoluto, 'F');
salvaDocBalanco($ano, $caminhoRelativo);
@gravaLog(usuario_id(), null, 'BAL_PDF', "Gerou PDF do balanço $ano");

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $arquivo . '"');
header('Content-Length: ' . filesize($caminhoAbsoluto));
readfile($caminhoAbsoluto);
exit;