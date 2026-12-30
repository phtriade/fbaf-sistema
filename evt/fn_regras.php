<?php
// =========================================================================
// /evt/fn_regras.php — Regras de negócio de competição (vagas, categorias)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';

// =========================================================================
// Domínios
// =========================================================================

const REGRAS_DIVISOES = [
    'B'  => 'Barebow',
    'C'  => 'Composto',
    'R'  => 'Recurvo',
    'PB' => 'Parabarebow',
    'PC' => 'Paracomposto',
    'PR' => 'Pararecurvo',
    'W1' => 'W1',
    'VI' => 'VI',
    'I'  => 'Iniciante',
    'PI' => 'Parainiciante',
];

const REGRAS_CLASSES = [
    ''   => 'Adulto',
    'S15' => 'Sub15',
    'S18' => 'Sub18',
    'S21' => 'Sub21',
    '50'  => '50+',
    '65'  => '65+',
];

const REGRAS_SEXOS = [
    'F' => 'Feminino',
    'M' => 'Masculino',
];

const REGRAS_DIV_SEM_CLASSE = ['I', 'PI'];
const REGRAS_DIV_SEM_SEXO   = ['VI', 'I', 'PI'];
const REGRAS_PREFIXOS_ESPECIAIS = ['P', 'W', 'V'];

const REGRAS_MODO_MULTIPLICADOR = [
    'AB'      => 2,
    'ABC'     => 3,
    'AB/CD'   => 4,
    'ABC/DEF' => 6,
];

// =========================================================================
// Mapa explícito categoria → campo alvo/dist em evt_compet_modalidades
// =========================================================================
const REGRAS_ALVO_POR_CATEGORIA = [
    // B
    'BF'       => ['alvoB',    'distB'],
    'BM'       => ['alvoB',    'distB'],
    'BS15F'    => ['alvoBS15', 'distBS15'],
    'BS15M'    => ['alvoBS15', 'distBS15'],
    'BS18F'    => ['alvoBS18', 'distBS18'],
    'BS18M'    => ['alvoBS18', 'distBS18'],
    'BS21F'    => ['alvoBS21', 'distBS21'],
    'BS21M'    => ['alvoBS21', 'distBS21'],
    'B50F'     => ['alvoB50',  'distB50'],
    'B50M'     => ['alvoB50',  'distB50'],
    'B65F'     => ['alvoB65',  'distB65'],
    'B65M'     => ['alvoB65',  'distB65'],
    // C
    'CF'       => ['alvoC',    'distC'],
    'CM'       => ['alvoC',    'distC'],
    'CS15F'    => ['alvoCS15', 'distCS15'],
    'CS15M'    => ['alvoCS15', 'distCS15'],
    'CS18F'    => ['alvoCS18', 'distCS18'],
    'CS18M'    => ['alvoCS18', 'distCS18'],
    'CS21F'    => ['alvoCS21', 'distCS21'],
    'CS21M'    => ['alvoCS21', 'distCS21'],
    'C50F'     => ['alvoC50',  'distC50'],
    'C50M'     => ['alvoC50',  'distC50'],
    'C65F'     => ['alvoC65',  'distC65'],
    'C65M'     => ['alvoC65',  'distC65'],
    // R
    'RF'       => ['alvoR',    'distR'],
    'RM'       => ['alvoR',    'distR'],
    'RS15F'    => ['alvoRS15', 'distRS15'],
    'RS15M'    => ['alvoRS15', 'distRS15'],
    'RS18F'    => ['alvoRS18', 'distRS18'],
    'RS18M'    => ['alvoRS18', 'distRS18'],
    'RS21F'    => ['alvoRS21', 'distRS21'],
    'RS21M'    => ['alvoRS21', 'distRS21'],
    'R50F'     => ['alvoR50',  'distR50'],
    'R50M'     => ['alvoR50',  'distR50'],
    'R65F'     => ['alvoR65',  'distR65'],
    'R65M'     => ['alvoR65',  'distR65'],
    // PB
    'PBF'      => ['alvoB',    'distB'],
    'PBM'      => ['alvoB',    'distB'],
    'PBS21F'   => ['alvoBS21', 'distBS21'],
    'PBS21M'   => ['alvoBS21', 'distBS21'],
    // PC
    'PCF'      => ['alvoC',    'distC'],
    'PCM'      => ['alvoC',    'distC'],
    'PCS21F'   => ['alvoCS21', 'distCS21'],
    'PCS21M'   => ['alvoCS21', 'distCS21'],
    // PR
    'PRF'      => ['alvoR',    'distR'],
    'PRM'      => ['alvoR',    'distR'],
    'PRS21F'   => ['alvoRS21', 'distRS21'],
    'PRS21M'   => ['alvoRS21', 'distRS21'],
    // W1
    'W1F'      => ['alvoW1',    'distW1'],
    'W1M'      => ['alvoW1',    'distW1'],
    'W150F'    => ['alvoW1',    'distW1'],
    'W150M'    => ['alvoW1',    'distW1'],
    'W165F'    => ['alvoW1',    'distW1'],
    'W165M'    => ['alvoW1',    'distW1'],
    'W1S15F'   => ['alvoW1S21', 'distW1S21'],
    'W1S15M'   => ['alvoW1S21', 'distW1S21'],
    'W1S18F'   => ['alvoW1S21', 'distW1S21'],
    'W1S18M'   => ['alvoW1S21', 'distW1S21'],
    'W1S21F'   => ['alvoW1S21', 'distW1S21'],
    'W1S21M'   => ['alvoW1S21', 'distW1S21'],
    // VI
    'VI'       => ['alvoVI', 'distVI'],
    'VIS15'    => ['alvoVI', 'distVI'],
    'VIS18'    => ['alvoVI', 'distVI'],
    'VIS21'    => ['alvoVI', 'distVI'],
    'VI50'     => ['alvoVI', 'distVI'],
    'VI65'     => ['alvoVI', 'distVI'],
    // I e PI
    'I'        => ['alvoI', 'distI'],
    'PI'       => ['alvoI', 'distI'],
];

// =========================================================================
// Helpers de domínio
// =========================================================================

function regras_divisoes(): array { return REGRAS_DIVISOES; }
function regras_classes(): array  { return REGRAS_CLASSES; }
function regras_sexos(): array    { return REGRAS_SEXOS; }

function regras_divisaoTexto(?string $div): string
{
    $d = strtoupper(trim((string) $div));
    return REGRAS_DIVISOES[$d] ?? $d;
}

function regras_classeTexto(?string $classe): string
{
    $c = strtoupper(trim((string) $classe));
    if ($c === 'NULL' || $c === 'ADULTO') $c = '';
    return REGRAS_CLASSES[$c] ?? $c;
}

function regras_sexoTexto(?string $sexo): string
{
    $s = strtoupper(trim((string) $sexo));
    return REGRAS_SEXOS[$s] ?? $s;
}

function regras_divisaoAceitaClasse(string $div): bool
{
    return !in_array(strtoupper(trim($div)), REGRAS_DIV_SEM_CLASSE, true);
}

function regras_divisaoAceitaSexo(string $div): bool
{
    return !in_array(strtoupper(trim($div)), REGRAS_DIV_SEM_SEXO, true);
}

// =========================================================================
// Categoria
// =========================================================================

function regras_montarCategoria(string $divisao, ?string $classe, ?string $sexo): string
{
    $div = strtoupper(trim($divisao));
    if ($div === '') return '';

    if (!regras_divisaoAceitaClasse($div)) return $div;

    $cls = strtoupper(trim((string) $classe));
    if ($cls === 'NULL' || $cls === 'ADULTO') $cls = '';

    $cat = $div . $cls;

    if (regras_divisaoAceitaSexo($div)) {
        $sx = strtoupper(trim((string) $sexo));
        if ($sx === 'F' || $sx === 'M') $cat .= $sx;
    }

    return $cat;
}

function regras_categoriaTexto(string $categoria): string
{
    $cat = strtoupper(trim($categoria));
    if ($cat === '') return '';

    $div = '';
    foreach (array_keys(REGRAS_DIVISOES) as $d) {
        if (strpos($cat, $d) === 0 && strlen($d) > strlen($div)) $div = $d;
    }
    if ($div === '') return $cat;

    $resto = substr($cat, strlen($div));
    if (!regras_divisaoAceitaClasse($div)) return regras_divisaoTexto($div);

    $classe = ''; $sexo = '';
    if (preg_match('/^(S15|S18|S21|50|65)/', $resto, $m)) {
        $classe = $m[1];
        $resto  = substr($resto, strlen($classe));
    }
    if (regras_divisaoAceitaSexo($div) && preg_match('/^([FM])$/', $resto, $m2)) {
        $sexo = $m2[1];
    }

    $partes = [regras_divisaoTexto($div)];
    if ($classe !== '') $partes[] = regras_classeTexto($classe);
    elseif ($sexo !== '') $partes[] = regras_classeTexto('');
    if ($sexo !== '') $partes[] = regras_sexoTexto($sexo);

    return implode(' ', $partes);
}

function regras_categoriaValida(string $categoria): bool
{
    $cat = strtoupper(trim($categoria));
    if ($cat === '') return false;

    $div = '';
    foreach (array_keys(REGRAS_DIVISOES) as $d) {
        if (strpos($cat, $d) === 0 && strlen($d) > strlen($div)) $div = $d;
    }
    if ($div === '') return false;

    $resto = substr($cat, strlen($div));
    if (!regras_divisaoAceitaClasse($div)) return $resto === '';

    if (preg_match('/^(S15|S18|S21|50|65)/', $resto, $m)) {
        $resto = substr($resto, strlen($m[1]));
    }
    if (regras_divisaoAceitaSexo($div)) {
        return $resto === '' || preg_match('/^[FM]$/', $resto) === 1;
    }
    return $resto === '';
}

// =========================================================================
// Habilitação por flags do evento
// =========================================================================

function regras_divisoesHabilitadas(array $competicao): array
{
    $divs = [];
    $temAlgumaClasse = !empty($competicao['adulto'])
        || !empty($competicao['sub15'])
        || !empty($competicao['sub18'])
        || !empty($competicao['sub21'])
        || !empty($competicao['mais50'])
        || !empty($competicao['mais65']);

    if ($temAlgumaClasse) { $divs[] = 'B'; $divs[] = 'C'; $divs[] = 'R'; }
    if (!empty($competicao['paraAdulto']) || !empty($competicao['parasub21'])) {
        $divs[] = 'PB'; $divs[] = 'PC'; $divs[] = 'PR';
    }
    if (!empty($competicao['w1'])) $divs[] = 'W1';
    if (!empty($competicao['vi'])) $divs[] = 'VI';
    if (!empty($competicao['ini'])) { $divs[] = 'I'; $divs[] = 'PI'; }

    return array_values(array_unique($divs));
}

function regras_classesHabilitadas(array $competicao): array
{
    $cls = [];
    if (!empty($competicao['adulto']))  $cls[] = '';
    if (!empty($competicao['sub15']))   $cls[] = 'S15';
    if (!empty($competicao['sub18']))   $cls[] = 'S18';
    if (!empty($competicao['sub21']))   $cls[] = 'S21';
    if (!empty($competicao['mais50']))  $cls[] = '50';
    if (!empty($competicao['mais65']))  $cls[] = '65';
    return $cls;
}

function regras_podeSelecionarCategoria(array $competicao, string $divisao, ?string $classe, ?string $sexo): bool
{
    $div = strtoupper(trim($divisao));
    $cls = strtoupper(trim((string) $classe));
    if ($cls === 'NULL' || $cls === 'ADULTO') $cls = '';
    $sx  = strtoupper(trim((string) $sexo));

    if (!in_array($div, regras_divisoesHabilitadas($competicao), true)) return false;
    if (!regras_divisaoAceitaClasse($div)) return !empty($competicao['ini']);

    if (in_array($div, ['PB', 'PC', 'PR'], true)) {
        if ($cls === '' && empty($competicao['paraAdulto'])) return false;
        if ($cls === 'S21' && empty($competicao['parasub21'])) return false;
        return in_array($cls, ['', 'S21'], true);
    }
    if ($div === 'W1') {
        if (empty($competicao['w1'])) return false;
        return in_array($cls, regras_classesHabilitadas($competicao), true);
    }
    if ($div === 'VI') {
        if (empty($competicao['vi'])) return false;
        return in_array($cls, regras_classesHabilitadas($competicao), true);
    }
    if (in_array($div, ['B', 'C', 'R'], true)) {
        return in_array($cls, regras_classesHabilitadas($competicao), true);
    }
    return false;
}

// =========================================================================
// Vagas base
// =========================================================================

function regras_multiplicadorModoLinha(?string $modoLinha): int
{
    $m = strtoupper(trim((string) $modoLinha));
    return REGRAS_MODO_MULTIPLICADOR[$m] ?? 0;
}

function regras_vagasBase(array $competicao): int
{
    $mult = regras_multiplicadorModoLinha((string) ($competicao['modoLinha'] ?? ''));
    $cav  = max(0, (int) ($competicao['qtdCavaletes'] ?? 0));
    return $mult * $cav;
}

// =========================================================================
// Consumo por categoria
// =========================================================================

function regras_consumoVagas(string $categoria, string $modoLinha): int
{
    $cat = strtoupper(trim($categoria));
    $mod = strtoupper(trim($modoLinha));
    if ($cat === '') return 1;
    if ($mod === 'AB' || $mod === 'ABC') return 1;

    $primeiro = substr($cat, 0, 1);
    $especial = in_array($primeiro, REGRAS_PREFIXOS_ESPECIAIS, true);
    if ($mod === 'AB/CD')   return $especial ? 2 : 1;
    if ($mod === 'ABC/DEF') return $especial ? 3 : 1;
    return 1;
}

// =========================================================================
// Alvo / distância da categoria (mapa explícito)
// =========================================================================

function regras_alvoDistCategoria(string $categoria, array $modalidade): array
{
    $cat = strtoupper(trim($categoria));
    $out = ['alvo' => null, 'dist' => null, 'campoAlvo' => '', 'campoDist' => ''];

    if ($cat === '' || !isset(REGRAS_ALVO_POR_CATEGORIA[$cat])) return $out;

    [$campoAlvo, $campoDist] = REGRAS_ALVO_POR_CATEGORIA[$cat];

    $out['campoAlvo'] = $campoAlvo;
    $out['campoDist'] = $campoDist;
    $out['alvo'] = array_key_exists($campoAlvo, $modalidade) ? (string) $modalidade[$campoAlvo] : null;
    $out['dist'] = array_key_exists($campoDist, $modalidade) ? (int) $modalidade[$campoDist] : null;

    if ($out['alvo'] === '' || $out['alvo'] === null) $out['alvo'] = null;

    return $out;
}

// =========================================================================
// Alocação em cavaletes
// =========================================================================

function regras_alocarInscricoes(array $inscricoesPagas, array $competicao, array $modalidade): array
{
    $modo   = strtoupper(trim((string) ($competicao['modoLinha'] ?? '')));
    $M      = regras_multiplicadorModoLinha($modo);
    $qtdCav = max(0, (int) ($competicao['qtdCavaletes'] ?? 0));

    $cavaletes = [];
    for ($i = 0; $i < $qtdCav; $i++) {
        $cavaletes[$i] = [
            'vagas' => $M, 'alvo' => null, 'dist' => null, 'inscricoes' => [],
        ];
    }

    $semVaga = [];

    foreach ($inscricoesPagas as $insc) {
        $div = (string) ($insc['divisao'] ?? '');
        $cls = $insc['classe'] ?? '';
        $sx  = (string) ($insc['sexo'] ?? '');
        if ($div === '') { $semVaga[] = (int) ($insc['ID'] ?? 0); continue; }

        $cat     = regras_montarCategoria($div, $cls, $sx);
        $consumo = regras_consumoVagas($cat, $modo);
        $ad      = regras_alvoDistCategoria($cat, $modalidade);
        $alvo    = $ad['alvo'];
        $dist    = $ad['dist'];

        $alocado = false;
        for ($i = 0; $i < $qtdCav; $i++) {
            $cav = &$cavaletes[$i];

            if ($cav['alvo'] === null && $cav['dist'] === null) {
                if ($cav['vagas'] >= $consumo) {
                    $cav['alvo'] = $alvo;
                    $cav['dist'] = $dist;
                    $cav['vagas'] -= $consumo;
                    $cav['inscricoes'][] = ['ID' => (int) ($insc['ID'] ?? 0), 'categoria' => $cat, 'consumo' => $consumo, 'alvo' => $alvo, 'dist' => $dist];
                    $alocado = true; unset($cav); break;
                }
                unset($cav); continue;
            }

            if ($cav['alvo'] === $alvo && $cav['dist'] === $dist) {
                if ($cav['vagas'] >= $consumo) {
                    $cav['vagas'] -= $consumo;
                    $cav['inscricoes'][] = ['ID' => (int) ($insc['ID'] ?? 0), 'categoria' => $cat, 'consumo' => $consumo, 'alvo' => $alvo, 'dist' => $dist];
                    $alocado = true; unset($cav); break;
                }
            }
            unset($cav);
        }

        if (!$alocado) $semVaga[] = (int) ($insc['ID'] ?? 0);
    }

    $restantes = 0;
    foreach ($cavaletes as $c) $restantes += $c['vagas'];

    return [
        'ok'             => empty($semVaga),
        'cavaletes'      => $cavaletes,
        'vagasRestantes' => $restantes,
        'semVaga'        => $semVaga,
    ];
}

/**
 * Vagas restantes para uma categoria solicitante (exibição).
 * Aloca as PAGAS, filtra cavaletes compatíveis com o alvo/dist da categoria
 * e soma as vagas restantes desses cavaletes. NÃO subtrai o consumo.
 */
function regras_vagasRestantesCategoria(
    string $categoria,
    array $competicao,
    array $modalidade,
    array $inscricoesPagas
): int {
    $aloc = regras_alocarInscricoes($inscricoesPagas, $competicao, $modalidade);
    if (!$aloc['ok']) return 0;

    $ad   = regras_alvoDistCategoria($categoria, $modalidade);
    $alvo = $ad['alvo'];
    $dist = $ad['dist'];

    $total = 0;
    foreach ($aloc['cavaletes'] as $cav) {
        $compat = ($cav['alvo'] === null && $cav['dist'] === null)
            || ($cav['alvo'] === $alvo && $cav['dist'] === $dist);
        if (!$compat) continue;
        $total += (int) $cav['vagas'];
    }
    return $total;
}

/**
 * Valida se a categoria solicitante pode se inscrever (total compatível >= consumo).
 */
function regras_podeSeInscrever(
    string $categoria,
    array $competicao,
    array $modalidade,
    array $inscricoesPagas
): bool {
    $total = regras_vagasRestantesCategoria($categoria, $competicao, $modalidade, $inscricoesPagas);
    if ($total <= 0) return false;

    $modo    = strtoupper(trim((string) ($competicao['modoLinha'] ?? '')));
    $consumo = regras_consumoVagas($categoria, $modo);
    return $total >= $consumo;
}

function regras_vagasRestantesTotal(
    array $competicao,
    array $modalidade,
    array $inscricoesPagas
): int {
    $aloc = regras_alocarInscricoes($inscricoesPagas, $competicao, $modalidade);
    return $aloc['ok'] ? (int) $aloc['vagasRestantes'] : 0;
}

function regras_atualizarQtdVagas(int $idEvento, array $inscricoesPagas)
{
    try {
        $comp = getCompeticao($idEvento);
        if ($comp === false) return false;

        $idMod = $comp['idModalidade'] ?? null;
        $modalidade = [];
        if ($idMod !== null && (int) $idMod > 0) {
            $mod = getCompetModalidade((int) $idMod);
            if ($mod !== false) $modalidade = $mod;
        }

        $restantes = regras_vagasRestantesTotal($comp, $modalidade, $inscricoesPagas);
        if (empty($inscricoesPagas)) $restantes = regras_vagasBase($comp);

        if (!atualizaCompeticao($idEvento, ['qtdVagas' => $restantes])) return false;
        return $restantes;
    } catch (Throwable $e) {
        app_log('[fn_regras::regras_atualizarQtdVagas] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}