<?php
// =========================================================================
// /evt/fn_evento.php — Tabelas evt_* (agenda + eventos + resultados/inscrições/votos)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';

const EVT_TIPOS = [
    'competicao' => 'Competição',
    'reuniao'    => 'Reunião',
    'votacao'    => 'Votação',
    'curso'      => 'Curso',
    'feriado'    => 'Feriado',
    'externo'    => 'Evento Externo',
];

const EVT_AGENDA_CAMPOS = ['tipo', 'idEvento', 'nota', 'status'];

const EVT_COMPETICAO_CAMPOS = [
    'dtIni', 'dtFim', 'dataIniInsc', 'datafimInsc', 'descricao',
    'idModalidade', 'nomeComp', 'nomeEtapa', 'modoLinha', 'idItem',
    'adulto', 'sub15', 'sub18', 'sub21', 'mais50', 'mais65',
    'paraAdulto', 'parasub21', 'w1', 'vi', 'ini',
    'qtdVagas', 'qtdCavaletes', 'sessao', 'ianseo',
];

const EVT_COMP_MODAL_TIPOS = ['Indoor', 'Outdoor', 'Field'];

const EVT_COMP_MODAL_CAMPOS = [
    'nome', 'tipo',
    'alvoB', 'alvoBS15', 'alvoBS18', 'alvoBS21', 'alvoB50', 'alvoB65',
    'alvoC', 'alvoCS15', 'alvoCS18', 'alvoCS21', 'alvoC50', 'alvoC65',
    'alvoR', 'alvoRS15', 'alvoRS18', 'alvoRS21', 'alvoR50', 'alvoR65',
    'alvoW1', 'alvoW1S21', 'alvoVI', 'alvoVIS21', 'alvoI',
    'distB', 'distBS15', 'distBS18', 'distBS21', 'distB50', 'distB65',
    'distC', 'distCS15', 'distCS18', 'distCS21', 'distC50', 'distC65',
    'distR', 'distRS15', 'distRS18', 'distRS21', 'distR50', 'distR65',
    'distW1', 'distW1S21', 'distVI', 'distVIS21', 'distI',
];

const EVT_MODOLINHA_OPCOES = ['AB', 'ABC', 'AB/CD', 'ABC/DEF'];

const EVT_REUNIAO_CAMPOS = ['dtIni', 'dtFim', 'descricao', 'link', 'ata'];

const EVT_VOTACAO_CAMPOS = [
    'dtIni', 'dtFim', 'descricao', 'ata', 'auditoria',
    'opcao1', 'opcao2', 'opcao3', 'opcao4', 'opcao5',
    'opcao6', 'opcao7', 'opcao8', 'opcao9',
    'sistema', 'numVencedores', 'numVotos', 'acesso',
];

const EVT_CURSO_CAMPOS   = ['dtIni', 'dtFim', 'dataIniInsc', 'datafimInsc', 'descricao', 'idItem'];
const EVT_FERIADO_CAMPOS = ['dtIni', 'dtFim', 'descricao'];
const EVT_EXTERNO_CAMPOS = ['dtIni', 'dtFim', 'descricao', 'link'];

const EVT_RESULTADO_CAMPOS = [
    'idEvento', 'idUsuario', 'sessao', 'idClube',
    'd1Pont', 'd1Desempate1', 'd1Desempate2',
    'd2Pont', 'd2Desempate1', 'd2Desempate2',
    'd3Pont', 'd3Desempate1', 'd3Desempate2',
    'd4Pont', 'd4Desempate1', 'd4Desempate2',
    'pontuacaoFinal', 'desempate1Final', 'desempate2Final',
];

const EVT_INSCRICAO_CAMPOS = [
    'idEvento', 'idUsuario', 'idPagamento', 'sessao', 'idClube',
    'sexo', 'divisao', 'classe', 'status', 'tempo',
];

const EVT_VOTO_CAMPOS = [
    'idEvento', 'idUsuario', 'idClube',
    'voto1', 'voto2', 'voto3', 'voto4', 'voto5',
    'voto6', 'voto7', 'voto8', 'voto9',
];

const EVT_CURSO_INSCRICAO_CAMPOS = [
    'idEvento', 'idUsuario', 'idPagamento', 'idClube', 'status',
];

// =========================================================================
// Helpers de apresentação
// =========================================================================

function evt_tipo_label(string $tipo): string
{
    return EVT_TIPOS[$tipo] ?? ucfirst($tipo);
}

function evt_date_badge(?string $dtIni, ?string $dtFim): string
{
    if (empty($dtIni)) return '—';
    $tsIni = strtotime($dtIni);
    if ($tsIni === false) return '—';

    if (empty($dtFim) || $dtFim === $dtIni) {
        return date('d/m', $tsIni);
    }
    $tsFim = strtotime($dtFim);
    if ($tsFim === false) return date('d/m', $tsIni);

    if (date('Y-m', $tsIni) === date('Y-m', $tsFim)) {
        return date('d', $tsIni) . '–' . date('d/m', $tsFim);
    }
    return date('d/m', $tsIni) . '–' . date('d/m', $tsFim);
}

// =========================================================================
// Helpers genéricos de CRUD (whitelist + placeholders)
// =========================================================================

function _evt_grava(string $tabela, array $dados, array $whitelist)
{
    $dados = array_intersect_key($dados, array_flip($whitelist));
    if (empty($dados)) {
        return false;
    }
    foreach ($dados as $k => $v) {
        if ($v === '') $dados[$k] = null;
    }
    $cols = array_keys($dados);
    $ph   = array_map(static fn($c) => ':' . $c, $cols);
    $sql  = 'INSERT INTO ' . $tabela . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

    try {
        $pdo  = db();
        $stmt = $pdo->prepare($sql);
        $params = [];
        foreach ($dados as $c => $v) $params[':' . $c] = $v;
        $stmt->execute($params);
        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        app_log('[fn_evento::_evt_grava(' . $tabela . ')] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function _evt_atualiza(string $tabela, int $id, array $dados, array $whitelist): bool
{
    $dados = array_intersect_key($dados, array_flip($whitelist));
    if (empty($dados)) return true;
    foreach ($dados as $k => $v) {
        if ($v === '') $dados[$k] = null;
    }
    $sets   = [];
    $params = [':ID' => $id];
    foreach ($dados as $c => $v) {
        $sets[] = "$c = :$c";
        $params[":$c"] = $v;
    }
    $sql = 'UPDATE ' . $tabela . ' SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
    try {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_evento::_evt_atualiza(' . $tabela . ')] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function _evt_apaga(string $tabela, int $id): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM ' . $tabela . ' WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_evento::_evt_apaga(' . $tabela . ')] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// evt_agenda — CRUD
// =========================================================================

function getAgenda(int $id)
{
    try {
        $stmt = db()->prepare('SELECT ID, tipo, idEvento, nota, status FROM evt_agenda WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_evento::getAgenda] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function gravaAgenda(array $dados)
{
    return _evt_grava('evt_agenda', $dados, EVT_AGENDA_CAMPOS);
}

function atualizaAgenda(int $id, array $dados): bool
{
    return _evt_atualiza('evt_agenda', $id, $dados, EVT_AGENDA_CAMPOS);
}

function apagaAgenda(int $id): bool
{
    $ag = getAgenda($id);
    if ($ag === false) return false;

    $tipo     = (string) $ag['tipo'];
    $idEvento = (int)    $ag['idEvento'];

    $tabelaPorTipo = [
        'competicao' => 'evt_competicao',
        'reuniao'    => 'evt_reuniao',
        'votacao'    => 'evt_votacao',
        'curso'      => 'evt_curso',
        'feriado'    => 'evt_feriado',
        'externo'    => 'evt_externo',
    ];
    if (isset($tabelaPorTipo[$tipo])) {
        _evt_apaga($tabelaPorTipo[$tipo], $idEvento);
    }

    return _evt_apaga('evt_agenda', $id);
}

// =========================================================================
// evt_compet_modalidades — CRUD
// =========================================================================

function getCompetModalidade(int $id)
{
    try {
        $stmt = db()->prepare('SELECT * FROM evt_compet_modalidades WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_evento::getCompetModalidade] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function listaCompetModalidades(?string $tipo = null)
{
    try {
        $sql = 'SELECT * FROM evt_compet_modalidades WHERE 1=1';
        $params = [];
        if ($tipo !== null && $tipo !== '') {
            $sql .= ' AND tipo = :t';
            $params[':t'] = $tipo;
        }
        $sql .= ' ORDER BY nome ASC, ID ASC';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_evento::listaCompetModalidades] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function listaCompetModalidadesParaCombo(): array
{
    $out = [];
    try {
        $stmt = db()->query('SELECT ID, nome, tipo FROM evt_compet_modalidades ORDER BY tipo ASC, nome ASC');
        while ($row = $stmt->fetch()) {
            $out[] = [
                'ID'   => (int) $row['ID'],
                'nome' => (string) $row['nome'],
                'tipo' => (string) $row['tipo'],
            ];
        }
    } catch (PDOException $e) {
        app_log('[fn_evento::listaCompetModalidadesParaCombo] ' . $e->getMessage(), 'ERRO');
    }
    return $out;
}

function gravaCompetModalidade(array $dados)
{
    $dados = array_intersect_key($dados, array_flip(EVT_COMP_MODAL_CAMPOS));

    $nome = trim((string) ($dados['nome'] ?? ''));
    if ($nome === '') {
        app_log('[fn_evento::gravaCompetModalidade] nome obrigatório.', 'ERRO');
        return false;
    }
    $dados['nome'] = $nome;

    $tipo = trim((string) ($dados['tipo'] ?? ''));
    if (!in_array($tipo, EVT_COMP_MODAL_TIPOS, true)) {
        app_log('[fn_evento::gravaCompetModalidade] tipo inválido: ' . $tipo, 'ERRO');
        return false;
    }
    $dados['tipo'] = $tipo;

    foreach ($dados as $k => $v) {
        if (strpos($k, 'dist') === 0) {
            $n = (int) $v;
            if ($n < 0) $n = 0;
            if ($n > 100) $n = 100;
            $dados[$k] = $n;
        }
    }

    return _evt_grava('evt_compet_modalidades', $dados, EVT_COMP_MODAL_CAMPOS);
}

function atualizaCompetModalidade(int $id, array $dados): bool
{
    $dados = array_intersect_key($dados, array_flip(EVT_COMP_MODAL_CAMPOS));
    if (empty($dados)) return true;

    if (array_key_exists('nome', $dados)) {
        $dados['nome'] = trim((string) $dados['nome']);
        if ($dados['nome'] === '') unset($dados['nome']);
    }
    if (array_key_exists('tipo', $dados)) {
        $tipo = trim((string) $dados['tipo']);
        if (!in_array($tipo, EVT_COMP_MODAL_TIPOS, true)) {
            unset($dados['tipo']);
        } else {
            $dados['tipo'] = $tipo;
        }
    }

    foreach ($dados as $k => $v) {
        if (strpos($k, 'dist') === 0) {
            $n = (int) $v;
            if ($n < 0) $n = 0;
            if ($n > 100) $n = 100;
            $dados[$k] = $n;
        }
    }

    return _evt_atualiza('evt_compet_modalidades', $id, $dados, EVT_COMP_MODAL_CAMPOS);
}

function apagaCompetModalidade(int $id): bool
{
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM evt_competicao WHERE idModalidade = :id');
        $stmt->execute([':id' => $id]);
        if ((int) $stmt->fetchColumn() > 0) {
            app_log("[fn_evento::apagaCompetModalidade] Modalidade $id em uso por competição.", 'AVISO');
            return false;
        }
    } catch (PDOException $e) {
        app_log('[fn_evento::apagaCompetModalidade/check] ' . $e->getMessage(), 'ERRO');
        return false;
    }

    return _evt_apaga('evt_compet_modalidades', $id);
}

// =========================================================================
// Normalização/validação de competição (antes de gravar/atualizar)
// =========================================================================

function _evt_normCompeticao(array $dados): array
{
    $dados = array_intersect_key($dados, array_flip(EVT_COMPETICAO_CAMPOS));

    $bool = ['adulto', 'sub15', 'sub18', 'sub21', 'mais50', 'mais65',
             'paraAdulto', 'parasub21', 'w1', 'vi', 'ini'];
    foreach ($bool as $c) {
        if (array_key_exists($c, $dados)) {
            $dados[$c] = !empty($dados[$c]) ? 1 : 0;
        }
    }

    if (array_key_exists('idModalidade', $dados)) {
        $v = $dados['idModalidade'];
        if ($v === null || $v === '' || (int) $v <= 0) {
            $dados['idModalidade'] = null;
        } else {
            $dados['idModalidade'] = (int) $v;
        }
    }

    if (array_key_exists('modoLinha', $dados)) {
        $m = trim((string) $dados['modoLinha']);
        if ($m === '') {
            $dados['modoLinha'] = null;
        } elseif (!in_array($m, EVT_MODOLINHA_OPCOES, true)) {
            $dados['modoLinha'] = null;
        } else {
            $dados['modoLinha'] = $m;
        }
    }

    if (array_key_exists('qtdVagas', $dados)) {
        $n = (int) $dados['qtdVagas'];
        if ($n < 0) $n = 0;
        if ($n > 999) $n = 999;
        $dados['qtdVagas'] = $n;
    }

    if (array_key_exists('qtdCavaletes', $dados)) {
        $n = (int) $dados['qtdCavaletes'];
        if ($n < 0) $n = 0;
        if ($n > 100) $n = 100;
        $dados['qtdCavaletes'] = $n;
    }

    if (array_key_exists('sessao', $dados)) {
        $n = (int) $dados['sessao'];
        if ($n < 1) $n = 1;
        if ($n > 999) $n = 999;
        $dados['sessao'] = $n;
    }

    return $dados;
}

// =========================================================================
// CRUD específicos
// =========================================================================

function getCompeticao(int $id)
{
    try {
        $stmt = db()->prepare('SELECT * FROM evt_competicao WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_evento::getCompeticao] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function gravaCompeticao(array $dados)
{
    $dados = _evt_normCompeticao($dados);
    return _evt_grava('evt_competicao', $dados, EVT_COMPETICAO_CAMPOS);
}

function atualizaCompeticao(int $id, array $dados): bool
{
    $dados = _evt_normCompeticao($dados);
    return _evt_atualiza('evt_competicao', $id, $dados, EVT_COMPETICAO_CAMPOS);
}

function apagaCompeticao(int $id): bool
{
    try {
        db()->prepare("DELETE FROM evt_agenda WHERE tipo = 'competicao' AND idEvento = :id")
            ->execute([':id' => $id]);
    } catch (PDOException $e) { app_log('[fn_evento::apagaCompeticao/agenda] ' . $e->getMessage(), 'ERRO'); }
    return _evt_apaga('evt_competicao', $id);
}

function getReuniao(int $id)
{
    try {
        $stmt = db()->prepare('SELECT * FROM evt_reuniao WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) { app_log('[fn_evento::getReuniao] ' . $e->getMessage(), 'ERRO'); return false; }
}
function gravaReuniao(array $dados) { return _evt_grava('evt_reuniao', $dados, EVT_REUNIAO_CAMPOS); }
function atualizaReuniao(int $id, array $dados): bool { return _evt_atualiza('evt_reuniao', $id, $dados, EVT_REUNIAO_CAMPOS); }
function apagaReuniao(int $id): bool {
    try {
        db()->prepare("DELETE FROM evt_agenda WHERE tipo = 'reuniao' AND idEvento = :id")->execute([':id' => $id]);
    } catch (PDOException $e) { app_log('[fn_evento::apagaReuniao/agenda] ' . $e->getMessage(), 'ERRO'); }
    return _evt_apaga('evt_reuniao', $id);
}

function getVotacao(int $id)
{
    try {
        $stmt = db()->prepare('SELECT * FROM evt_votacao WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) { app_log('[fn_evento::getVotacao] ' . $e->getMessage(), 'ERRO'); return false; }
}
function gravaVotacao(array $dados) { return _evt_grava('evt_votacao', $dados, EVT_VOTACAO_CAMPOS); }
function atualizaVotacao(int $id, array $dados): bool { return _evt_atualiza('evt_votacao', $id, $dados, EVT_VOTACAO_CAMPOS); }
function apagaVotacao(int $id): bool {
    try {
        db()->prepare("DELETE FROM evt_agenda WHERE tipo = 'votacao' AND idEvento = :id")->execute([':id' => $id]);
    } catch (PDOException $e) { app_log('[fn_evento::apagaVotacao/agenda] ' . $e->getMessage(), 'ERRO'); }
    return _evt_apaga('evt_votacao', $id);
}

function getCurso(int $id)
{
    try {
        $stmt = db()->prepare('SELECT * FROM evt_curso WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) { app_log('[fn_evento::getCurso] ' . $e->getMessage(), 'ERRO'); return false; }
}
function gravaCurso(array $dados) { return _evt_grava('evt_curso', $dados, EVT_CURSO_CAMPOS); }
function atualizaCurso(int $id, array $dados): bool { return _evt_atualiza('evt_curso', $id, $dados, EVT_CURSO_CAMPOS); }
function apagaCurso(int $id): bool {
    try {
        db()->prepare("DELETE FROM evt_agenda WHERE tipo = 'curso' AND idEvento = :id")->execute([':id' => $id]);
    } catch (PDOException $e) { app_log('[fn_evento::apagaCurso/agenda] ' . $e->getMessage(), 'ERRO'); }
    return _evt_apaga('evt_curso', $id);
}

function getFeriado(int $id)
{
    try {
        $stmt = db()->prepare('SELECT * FROM evt_feriado WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) { app_log('[fn_evento::getFeriado] ' . $e->getMessage(), 'ERRO'); return false; }
}
function gravaFeriado(array $dados) { return _evt_grava('evt_feriado', $dados, EVT_FERIADO_CAMPOS); }
function atualizaFeriado(int $id, array $dados): bool { return _evt_atualiza('evt_feriado', $id, $dados, EVT_FERIADO_CAMPOS); }
function apagaFeriado(int $id): bool {
    try {
        db()->prepare("DELETE FROM evt_agenda WHERE tipo = 'feriado' AND idEvento = :id")->execute([':id' => $id]);
    } catch (PDOException $e) { app_log('[fn_evento::apagaFeriado/agenda] ' . $e->getMessage(), 'ERRO'); }
    return _evt_apaga('evt_feriado', $id);
}

function getExterno(int $id)
{
    try {
        $stmt = db()->prepare('SELECT * FROM evt_externo WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) { app_log('[fn_evento::getExterno] ' . $e->getMessage(), 'ERRO'); return false; }
}
function gravaExterno(array $dados) { return _evt_grava('evt_externo', $dados, EVT_EXTERNO_CAMPOS); }
function atualizaExterno(int $id, array $dados): bool { return _evt_atualiza('evt_externo', $id, $dados, EVT_EXTERNO_CAMPOS); }
function apagaExterno(int $id): bool {
    try {
        db()->prepare("DELETE FROM evt_agenda WHERE tipo = 'externo' AND idEvento = :id")->execute([':id' => $id]);
    } catch (PDOException $e) { app_log('[fn_evento::apagaExterno/agenda] ' . $e->getMessage(), 'ERRO'); }
    return _evt_apaga('evt_externo', $id);
}

function gravaCompetResultado(array $d)  { return _evt_grava('evt_compet_resultados',  $d, EVT_RESULTADO_CAMPOS); }
function atualizaCompetResultado(int $id, array $d): bool { return _evt_atualiza('evt_compet_resultados',  $id, $d, EVT_RESULTADO_CAMPOS); }
function apagaCompetResultado(int $id): bool { return _evt_apaga('evt_compet_resultados', $id); }

function gravaCompetInscricao(array $d)  { return _evt_grava('evt_compet_inscricoes',  $d, EVT_INSCRICAO_CAMPOS); }
function atualizaCompetInscricao(int $id, array $d): bool { return _evt_atualiza('evt_compet_inscricoes', $id, $d, EVT_INSCRICAO_CAMPOS); }
function apagaCompetInscricao(int $id): bool { return _evt_apaga('evt_compet_inscricoes', $id); }

function gravaVotacaoRegistro(array $d)  { return _evt_grava('evt_votacao_registro', $d, EVT_VOTO_CAMPOS); }
function atualizaVotacaoRegistro(int $id, array $d): bool { return _evt_atualiza('evt_votacao_registro', $id, $d, EVT_VOTO_CAMPOS); }
function apagaVotacaoRegistro(int $id): bool { return _evt_apaga('evt_votacao_registro', $id); }

function getCursoInscricao(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT idEvento, idUsuario, idPagamento, idClube, status
               FROM evt_curso_inscricoes
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_evento::getCursoInscricao] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function buscaCursoInscricaoPorUsuario(int $idUsuario, int $idEvento): ?array
{
    try {
        $stmt = db()->prepare(
            'SELECT ID, status, idPagamento
               FROM evt_curso_inscricoes
              WHERE idUsuario = :u AND idEvento = :e
              ORDER BY ID DESC
              LIMIT 1'
        );
        $stmt->execute([':u' => $idUsuario, ':e' => $idEvento]);
        $row = $stmt->fetch();
        if ($row === false) return null;
        return [
            'ID'          => (int) $row['ID'],
            'status'      => (string) ($row['status'] ?? ''),
            'idPagamento' => ($row['idPagamento'] !== null) ? (int) $row['idPagamento'] : null,
        ];
    } catch (PDOException $e) {
        app_log('[fn_evento::buscaCursoInscricaoPorUsuario] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

function gravaCursoInscricao(array $d)  { return _evt_grava('evt_curso_inscricoes', $d, EVT_CURSO_INSCRICAO_CAMPOS); }
function atualizaCursoInscricao(int $id, array $d): bool { return _evt_atualiza('evt_curso_inscricoes', $id, $d, EVT_CURSO_INSCRICAO_CAMPOS); }
function apagaCursoInscricao(int $id): bool { return _evt_apaga('evt_curso_inscricoes', $id); }

function criarEvento(string $tipo, array $dadosEspecificos, string $nota = '', string $status = 'ativo'): array
{
    $map = [
        'competicao' => ['evt_competicao', 'gravaCompeticao'],
        'reuniao'    => ['evt_reuniao',    'gravaReuniao'],
        'votacao'    => ['evt_votacao',    'gravaVotacao'],
        'curso'      => ['evt_curso',      'gravaCurso'],
        'feriado'    => ['evt_feriado',    'gravaFeriado'],
        'externo'    => ['evt_externo',    'gravaExterno'],
    ];
    if (!isset($map[$tipo])) {
        return ['ok' => false, 'erro' => 'Tipo de evento inválido.'];
    }
    $fn = $map[$tipo][1];
    $idEspec = $fn($dadosEspecificos);
    if ($idEspec === false) {
        return ['ok' => false, 'erro' => 'Falha ao gravar a tabela específica do evento.'];
    }
    $idAg = gravaAgenda([
        'tipo'     => $tipo,
        'idEvento' => (int) $idEspec,
        'nota'     => $nota,
        'status'   => $status,
    ]);
    if ($idAg === false) {
        $fnApaga = 'apaga' . ucfirst(str_replace('grava', '', $fn));
        if (function_exists($fnApaga)) {
            $fnApaga((int) $idEspec);
        }
        return ['ok' => false, 'erro' => 'Falha ao gravar em evt_agenda.'];
    }
    return ['ok' => true, 'agendaId' => (int) $idAg, 'eventoId' => (int) $idEspec];
}

function anosAgendaDisponiveis(): array
{
    $anos = [(int) date('Y')];
    try {
        $stmt = db()->query("
            SELECT DISTINCT YEAR(COALESCE(c.dtIni, r.dtIni, v.dtIni, cu.dtIni, f.dtIni, e.dtIni)) AS ano
              FROM evt_agenda a
              LEFT JOIN evt_competicao c ON a.tipo = 'competicao' AND c.ID  = a.idEvento
              LEFT JOIN evt_reuniao    r ON a.tipo = 'reuniao'    AND r.ID  = a.idEvento
              LEFT JOIN evt_votacao    v ON a.tipo = 'votacao'    AND v.ID  = a.idEvento
              LEFT JOIN evt_curso     cu ON a.tipo = 'curso'      AND cu.ID = a.idEvento
              LEFT JOIN evt_feriado    f ON a.tipo = 'feriado'    AND f.ID  = a.idEvento
              LEFT JOIN evt_externo    e ON a.tipo = 'externo'    AND e.ID  = a.idEvento
             WHERE a.status = 'ativo'
             ORDER BY ano DESC
        ");
        while ($r = $stmt->fetch()) {
            $a = (int) $r['ano'];
            if ($a > 0) $anos[] = $a;
        }
    } catch (PDOException $e) {
        app_log('[fn_evento::anosAgendaDisponiveis] ' . $e->getMessage(), 'ERRO');
    }
    $anos = array_values(array_unique($anos));
    rsort($anos);
    return $anos;
}

function listaAgendaPorAno(int $ano, ?string $tipo = null, ?string $status = 'ativo')
{
    try {
        $sql = "
            SELECT
                a.ID AS agendaId, a.tipo, a.idEvento, a.nota, a.status AS agendaStatus,
                c.dtIni AS c_dtIni, c.dtFim AS c_dtFim, c.nomeComp, c.nomeEtapa,
                c.idModalidade AS c_idModalidade, c.descricao AS c_descricao,
                c.dataIniInsc AS c_dataIniInsc, c.datafimInsc AS c_datafimInsc,
                c.idItem AS c_idItem, c.modoLinha AS c_modoLinha, c.ini AS c_ini,
                c.qtdVagas AS c_qtdVagas, c.qtdCavaletes AS c_qtdCavaletes, c.sessao AS c_sessao,
                r.dtIni AS r_dtIni, r.dtFim AS r_dtFim, r.descricao AS r_descricao, r.link AS r_link,
                v.dtIni AS v_dtIni, v.dtFim AS v_dtFim, v.descricao AS v_descricao,
                cu.dtIni AS cu_dtIni, cu.dtFim AS cu_dtFim, cu.descricao AS cu_descricao,
                cu.dataIniInsc AS cu_dataIniInsc, cu.datafimInsc AS cu_datafimInsc,
                cu.idItem AS cu_idItem,
                f.dtIni AS f_dtIni, f.dtFim AS f_dtFim, f.descricao AS f_descricao,
                e.dtIni AS e_dtIni, e.dtFim AS e_dtFim, e.descricao AS e_descricao, e.link AS e_link
              FROM evt_agenda a
              LEFT JOIN evt_competicao c ON a.tipo = 'competicao' AND c.ID  = a.idEvento
              LEFT JOIN evt_reuniao    r ON a.tipo = 'reuniao'    AND r.ID  = a.idEvento
              LEFT JOIN evt_votacao    v ON a.tipo = 'votacao'    AND v.ID  = a.idEvento
              LEFT JOIN evt_curso     cu ON a.tipo = 'curso'      AND cu.ID = a.idEvento
              LEFT JOIN evt_feriado    f ON a.tipo = 'feriado'    AND f.ID  = a.idEvento
              LEFT JOIN evt_externo    e ON a.tipo = 'externo'    AND e.ID  = a.idEvento
             WHERE 1=1
        ";
        $params = [];

        if ($status !== null && $status !== '') {
            $sql .= ' AND a.status = :st';
            $params[':st'] = $status;
        }
        if ($tipo !== null && $tipo !== '') {
            $sql .= ' AND a.tipo = :tp';
            $params[':tp'] = $tipo;
        }

        $sql .= ' AND YEAR(COALESCE(c.dtIni, r.dtIni, v.dtIni, cu.dtIni, f.dtIni, e.dtIni)) = :ano';
        $params[':ano'] = $ano;

        $sql .= ' ORDER BY COALESCE(c.dtIni, r.dtIni, v.dtIni, cu.dtIni, f.dtIni, e.dtIni) ASC, a.ID ASC';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $out = [];
        foreach ($rows as $r) {
            $item = _evt_normalize($r);
            if ($item !== null) $out[] = $item;
        }
        return $out;
    } catch (PDOException $e) {
        app_log('[fn_evento::listaAgendaPorAno] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function _evt_normalize(array $r): ?array
{
    $tipo = (string) $r['tipo'];

    $dtIni = null;
    $dtFim = null;
    $titulo = '';
    $descricao = '';
    $link = '';
    $extra = [];

    switch ($tipo) {
        case 'competicao':
            $dtIni = $r['c_dtIni'];
            $dtFim = $r['c_dtFim'];
            $titulo = trim((string) ($r['nomeComp'] ?? ''));
            if (!empty($r['nomeEtapa'])) {
                $titulo .= ($titulo !== '' ? ' — ' : '') . $r['nomeEtapa'];
            }
            $descricao = (string) ($r['c_descricao'] ?? '');
            $extra = [
                'idModalidade'  => ($r['c_idModalidade'] !== null) ? (int) $r['c_idModalidade'] : null,
                'dataIniInsc'   => (string) ($r['c_dataIniInsc'] ?? ''),
                'datafimInsc'   => (string) ($r['c_datafimInsc'] ?? ''),
                'idItem'        => ($r['c_idItem'] !== null) ? (int) $r['c_idItem'] : null,
                'modoLinha'     => (string) ($r['c_modoLinha'] ?? ''),
                'ini'           => (int) ($r['c_ini'] ?? 0),
                'qtdVagas'      => (int) ($r['c_qtdVagas'] ?? 0),
                'qtdCavaletes'  => (int) ($r['c_qtdCavaletes'] ?? 0),
                'sessao'        => (int) ($r['c_sessao'] ?? 0),
            ];
            break;

        case 'reuniao':
            $dtIni = $r['r_dtIni'];
            $dtFim = $r['r_dtFim'];
            $descricao = (string) ($r['r_descricao'] ?? '');
            $link = (string) ($r['r_link'] ?? '');
            break;

        case 'votacao':
            $dtIni = $r['v_dtIni'];
            $dtFim = $r['v_dtFim'];
            $descricao = (string) ($r['v_descricao'] ?? '');
            break;

        case 'curso':
            $dtIni = $r['cu_dtIni'];
            $dtFim = $r['cu_dtFim'];
            $descricao = (string) ($r['cu_descricao'] ?? '');
            $extra = [
                'dataIniInsc' => (string) ($r['cu_dataIniInsc'] ?? ''),
                'datafimInsc' => (string) ($r['cu_datafimInsc'] ?? ''),
                'idItem'      => ($r['cu_idItem'] !== null) ? (int) $r['cu_idItem'] : null,
            ];
            break;

        case 'feriado':
            $dtIni = $r['f_dtIni'];
            $dtFim = $r['f_dtFim'];
            $descricao = (string) ($r['f_descricao'] ?? '');
            break;

        case 'externo':
            $dtIni = $r['e_dtIni'];
            $dtFim = $r['e_dtFim'];
            $descricao = (string) ($r['e_descricao'] ?? '');
            $link = (string) ($r['e_link'] ?? '');
            break;

        default:
            return null;
    }

    if (trim($titulo) === '' && $descricao !== '') {
        $linhas = preg_split('/\r?\n/', trim($descricao));
        $titulo = trim((string) ($linhas[0] ?? ''));
    }
    if (trim($titulo) === '') {
        $titulo = evt_tipo_label($tipo);
    }

    return [
        'agendaId'  => (int) $r['agendaId'],
        'tipo'      => $tipo,
        'tipoLabel' => evt_tipo_label($tipo),
        'idEvento'  => (int) $r['idEvento'],
        'nota'      => (string) ($r['nota'] ?? ''),
        'dtIni'     => $dtIni,
        'dtFim'     => $dtFim,
        'titulo'    => $titulo,
        'descricao' => $descricao,
        'link'      => $link,
        'extra'     => $extra,
    ];
}

function pode_gerenciar_eventos(): bool
{
    if (!usuario_logado() || usuario_tipo() !== 'usuario') return false;
    if (is_master()) return true;
    $dir = opcao_diretoria_atual() ?? 'Não';
    return in_array($dir, ['Presidencia', 'Tecnica'], true);
}

function contaResultadosEvento(int $idEvento): int
{
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM evt_compet_resultados WHERE idEvento = :id');
        $stmt->execute([':id' => $idEvento]);
        return (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        app_log('[fn_evento::contaResultadosEvento] ' . $e->getMessage(), 'ERRO');
        return 0;
    }
}

function contaVotosEvento(int $idEvento): int
{
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM evt_votacao_registro WHERE idEvento = :id');
        $stmt->execute([':id' => $idEvento]);
        return (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        app_log('[fn_evento::contaVotosEvento] ' . $e->getMessage(), 'ERRO');
        return 0;
    }
}

function podeApagarEvento(string $tipo, int $idEvento): array
{
    if (is_master()) {
        return ['ok' => true, 'motivo' => '', 'precisa_master' => false];
    }
    if ($tipo === 'competicao') {
        $n = contaResultadosEvento($idEvento);
        if ($n > 0) {
            return [
                'ok' => false,
                'motivo' => "Esta competição possui $n resultado(s) lançado(s). Apenas um usuário Master pode apagar um evento com resultados.",
                'precisa_master' => true,
            ];
        }
    } elseif ($tipo === 'votacao') {
        $n = contaVotosEvento($idEvento);
        if ($n > 0) {
            return [
                'ok' => false,
                'motivo' => "Esta votação possui $n voto(s) registrado(s). Apenas um usuário Master pode apagar um evento com votos registrados.",
                'precisa_master' => true,
            ];
        }
    }
    return ['ok' => true, 'motivo' => '', 'precisa_master' => false];
}

function listaEventosAdmin()
{
    try {
        $sql = "
            SELECT
                a.ID AS agendaId, a.tipo, a.idEvento, a.nota, a.status AS agendaStatus,
                c.dtIni AS c_dtIni, c.dtFim AS c_dtFim, c.nomeComp, c.nomeEtapa,
                c.idModalidade AS c_idModalidade, c.descricao AS c_descricao,
                r.dtIni AS r_dtIni, r.dtFim AS r_dtFim, r.descricao AS r_descricao, r.link AS r_link,
                v.dtIni AS v_dtIni, v.dtFim AS v_dtFim, v.descricao AS v_descricao,
                cu.dtIni AS cu_dtIni, cu.dtFim AS cu_dtFim, cu.descricao AS cu_descricao,
                f.dtIni AS f_dtIni, f.dtFim AS f_dtFim, f.descricao AS f_descricao,
                e.dtIni AS e_dtIni, e.dtFim AS e_dtFim, e.descricao AS e_descricao, e.link AS e_link
              FROM evt_agenda a
              LEFT JOIN evt_competicao c ON a.tipo = 'competicao' AND c.ID  = a.idEvento
              LEFT JOIN evt_reuniao    r ON a.tipo = 'reuniao'    AND r.ID  = a.idEvento
              LEFT JOIN evt_votacao    v ON a.tipo = 'votacao'    AND v.ID  = a.idEvento
              LEFT JOIN evt_curso     cu ON a.tipo = 'curso'      AND cu.ID = a.idEvento
              LEFT JOIN evt_feriado    f ON a.tipo = 'feriado'    AND f.ID  = a.idEvento
              LEFT JOIN evt_externo    e ON a.tipo = 'externo'    AND e.ID  = a.idEvento
             WHERE a.status = 'ativo'
             ORDER BY COALESCE(c.dtFim, r.dtFim, v.dtFim, cu.dtFim, f.dtFim, e.dtFim) DESC, a.ID DESC
        ";
        $stmt = db()->query($sql);
        $rows = $stmt->fetchAll();

        $out = [];
        foreach ($rows as $r) {
            $n = _evt_normalize($r);
            if ($n !== null) $out[] = $n;
        }
        return $out;
    } catch (PDOException $e) {
        app_log('[fn_evento::listaEventosAdmin] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function getItemCustaDoEvento(string $tipo, int $idEvento): ?int
{
    if (!in_array($tipo, ['competicao', 'curso'], true)) return null;

    $tabela = ($tipo === 'competicao') ? 'evt_competicao' : 'evt_curso';
    try {
        $stmt = db()->prepare("SELECT idItem FROM $tabela WHERE ID = :id LIMIT 1");
        $stmt->execute([':id' => $idEvento]);
        $row = $stmt->fetch();
        if ($row === false) return null;
        $idItem = $row['idItem'] ?? null;
        return ($idItem !== null && (int) $idItem > 0) ? (int) $idItem : null;
    } catch (PDOException $e) {
        app_log('[fn_evento::getItemCustaDoEvento] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}