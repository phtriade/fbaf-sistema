<?php
// =========================================================================
// /sys/fn_avisos.php — Avisos da diretoria (tabela sys_avisos)
//                     + regras de avisos automáticos do sistema
//
// Este arquivo fica em /sys (bloqueado via .htaccess) e só deve ser
// incluído por outros scripts PHP via require_once.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/fn_sessao.php';
require_once __DIR__ . '/fn_acesso.php';
require_once __DIR__ . '/fn_pagamento.php';

// -------------------------------------------------------------------------
// Constantes
// -------------------------------------------------------------------------
const AVISO_URGENCIAS = ['urgente', 'importante', 'noticia'];
const AVISO_CAMPOS    = ['idUsuario', 'dtIni', 'dtFim', 'urgencia', 'msg'];
const AVISO_MSG_MAX   = 5000;

// =========================================================================
// Helpers de apresentação / permissão
// =========================================================================

function aviso_urgencia_label(string $u): string
{
    return [
        'urgente'    => 'Urgente',
        'importante' => 'Importante',
        'noticia'    => 'Notícia',
    ][$u] ?? ucfirst($u);
}

function aviso_urgencias_opcoes(): array
{
    $out = [];
    foreach (AVISO_URGENCIAS as $u) {
        $out[$u] = aviso_urgencia_label($u);
    }
    return $out;
}

/**
 * Mapeia acessDiretoria do autor do aviso para um rótulo amigável.
 * Fallback: 'Diretoria'.
 */
function aviso_cargoPrefixo(?string $acessDiretoria): string
{
    $map = [
        'Presidencia' => 'Presidência',
        'Admin'       => 'Dir. Administrativa',
        'Financa'     => 'Dir. Financeira',
        'Tecnica'     => 'Dir. Técnica',
        'Saude'       => 'Área de Saúde',
        'Conselho'    => 'Conselho Fiscal',
    ];
    $dir = (string) ($acessDiretoria ?? '');
    if ($dir === '' || $dir === 'Não') return 'Diretoria';
    return $map[$dir] ?? 'Diretoria';
}

function pode_gerenciar_avisos(): bool
{
    if (!usuario_logado()) return false;
    if (usuario_tipo() !== 'usuario') return false;
    return tem_acesso_diretoria();
}

function aviso_estaAtivo(array $aviso): bool
{
    $hoje = date('Y-m-d');
    $ini  = (string) ($aviso['dtIni'] ?? '');
    $fim  = (string) ($aviso['dtFim'] ?? '');
    if ($ini === '' || $fim === '') return false;
    return $hoje >= $ini && $hoje <= $fim;
}

// =========================================================================
// Validação
// =========================================================================

function aviso_validar(array $d): array
{
    $erros = [];

    $idUsuario = (int) ($d['idUsuario'] ?? 0);
    if ($idUsuario <= 0) {
        $erros[] = 'idUsuario inválido.';
    } else {
        try {
            $stmt = db()->prepare('SELECT ID FROM cad_usuario WHERE ID = :id LIMIT 1');
            $stmt->execute([':id' => $idUsuario]);
            if ($stmt->fetch() === false) {
                $erros[] = 'Usuário autor não existe.';
            }
        } catch (PDOException $e) {
            app_log('[fn_avisos::aviso_validar] ' . $e->getMessage(), 'ERRO');
            $erros[] = 'Erro ao verificar usuário.';
        }
    }

    foreach (['dtIni' => 'Data inicial', 'dtFim' => 'Data final'] as $field => $label) {
        $v = trim((string) ($d[$field] ?? ''));
        if ($v === '') {
            $erros[] = "$label obrigatória.";
        } else {
            $dt = DateTime::createFromFormat('Y-m-d', $v);
            if ($dt === false || $dt->format('Y-m-d') !== $v) {
                $erros[] = "$label inválida.";
            }
        }
    }
    if (empty($erros)
        && !empty($d['dtIni']) && !empty($d['dtFim'])
        && $d['dtFim'] < $d['dtIni']
    ) {
        $erros[] = 'Data final não pode ser anterior à inicial.';
    }

    $urgencia = (string) ($d['urgencia'] ?? '');
    if (!in_array($urgencia, AVISO_URGENCIAS, true)) {
        $erros[] = 'Urgência inválida (use urgente, importante ou noticia).';
    }

    $msg = trim((string) ($d['msg'] ?? ''));
    if ($msg === '') {
        $erros[] = 'Mensagem obrigatória.';
    } elseif (mb_strlen($msg) > AVISO_MSG_MAX) {
        $erros[] = 'Mensagem muito longa (máx ' . AVISO_MSG_MAX . ' caracteres).';
    }

    return $erros;
}

// =========================================================================
// Leitura
// =========================================================================

function getAviso(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT a.ID, a.idUsuario, a.dtIni, a.dtFim, a.urgencia, a.msg,
                    u.nome  AS usuarioNome,
                    u.curto AS usuarioCurto
               FROM sys_avisos a
               LEFT JOIN cad_usuario u ON u.ID = a.idUsuario
              WHERE a.ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_avisos::getAviso] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Lista avisos (para admin), com filtros opcionais.
 *
 * @param  string|null $urgencia   Filtrar por urgência
 * @param  string|null $busca      LIKE em msg
 * @param  int|null    $idUsuario  Se informado, restringe a avisos criados por esse usuário
 * @return array|false
 */
function listaAviso(?string $urgencia = null, ?string $busca = null, ?int $idUsuario = null)
{
    try {
        $sql = 'SELECT a.ID, a.idUsuario, a.dtIni, a.dtFim, a.urgencia, a.msg,
                       u.nome  AS usuarioNome,
                       u.curto AS usuarioCurto
                  FROM sys_avisos a
                  LEFT JOIN cad_usuario u ON u.ID = a.idUsuario
                 WHERE 1=1';
        $params = [];

        if ($idUsuario !== null) {
            $sql .= ' AND a.idUsuario = :idUsuario';
            $params[':idUsuario'] = $idUsuario;
        }
        if ($urgencia !== null && $urgencia !== '') {
            $sql .= ' AND a.urgencia = :u';
            $params[':u'] = $urgencia;
        }
        if ($busca !== null && trim($busca) !== '') {
            $sql .= ' AND a.msg LIKE :b';
            $params[':b'] = '%' . trim($busca) . '%';
        }

        $sql .= " ORDER BY FIELD(a.urgencia, 'urgente', 'importante', 'noticia'),
                           a.dtIni DESC, a.ID DESC";

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_avisos::listaAviso] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Avisos ativos hoje (dtIni <= hoje <= dtFim), ordenados por urgência
 * (urgente → importante → noticia) e depois dtIni DESC.
 *
 * Inclui u.acessDiretoria do autor (para o prefixo de cargo).
 * Usa dois placeholders distintos (:hoje1/:hoje2) — PDO com
 * ATTR_EMULATE_PREPARES=false não aceita o mesmo placeholder repetido.
 */
function listaAvisoAtivos()
{
    try {
        $hoje = date('Y-m-d');
        $stmt = db()->prepare(
            "SELECT a.ID, a.idUsuario, a.dtIni, a.dtFim, a.urgencia, a.msg,
                    u.acessDiretoria AS usuarioAcessDir
               FROM sys_avisos a
               LEFT JOIN cad_usuario u ON u.ID = a.idUsuario
              WHERE a.dtIni <= :hoje1 AND a.dtFim >= :hoje2
              ORDER BY FIELD(a.urgencia, 'urgente', 'importante', 'noticia'),
                       a.dtIni DESC, a.ID DESC"
        );
        $stmt->execute([':hoje1' => $hoje, ':hoje2' => $hoje]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_avisos::listaAvisoAtivos] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Avisos ativos da diretoria, já agrupados por urgência e com o prefixo
 * do cargo do autor concatenado no texto.
 *
 * Retorno: ['urgente'=>[['id'=>int,'texto'=>string], ...], 'importante'=>[...], 'noticia'=>[...]]
 */
function avisosParaIndex(): array
{
    $out = [
        'urgente'    => [],
        'importante' => [],
        'noticia'    => [],
    ];
    $todos = listaAvisoAtivos();
    if (!is_array($todos)) return $out;
    foreach ($todos as $a) {
        $u = (string) ($a['urgencia'] ?? '');
        if (!isset($out[$u])) continue;
        $prefixo = aviso_cargoPrefixo($a['usuarioAcessDir'] ?? null);
        $texto   = (string) $a['msg'];
        $out[$u][] = [
            'id'    => (int) $a['ID'],
            'texto' => $prefixo . ': ' . $texto,
        ];
    }
    return $out;
}

// =========================================================================
// Regras automáticas do sistema (avisos do usuário)
// =========================================================================

/**
 * Gera avisos automáticos para o usuário logado, agrupados por urgência.
 * Todos os textos vêm prefixados com "Sistema: ".
 *
 * Regras:
 *   URGENTE
 *     • Inadimplência (sys_pagamento.status = OVERDUE/DECLINED) →
 *       "O seu pagamento '<msg>' está vencido/rejeitado"
 *     • regularidade = 'Inativo' → "Seu cadastro está inativo."
 *     • Prestação de contas (fin_pat_auditoria) reprovadas (< 15 dias via dtFim)
 *     • Prestação de contas (fin_pat_auditoria) com prazo vencido (< 15 dias via dtFim)
 *
 *   IMPORTANTE
 *     • Pagamento PENDING → "O seu pagamento '<msg>' está pra vencer em '<dtVencimento>'"
 *     • CPF/Email/dtNasc ausente ou inválido →
 *       "Seu cadastro do CPF/Email/Data de Nascimento está com problemas, favor verificar"
 *     • regularidade = 'Pendente' → "Seu cadastro está ainda sendo analisado."
 *     • regularidade = 'Inativo' + não Master + acessDiretoria Null/Não +
 *       sem anuidade PAGA no ano vigente → "Sua Anuidade está em aberto"
 *     • Prestação de contas (fin_pat_auditoria) Pendente ou Adiado (< 30 dias via dtFim)
 *
 *   NOTÍCIA
 *     • Prestação de contas (fin_pat_auditoria) Aguardando (< 15 dias via dtFim)
 *     • Prestação de contas (fin_pat_auditoria) Aprovado (< 15 dias via dtFim)
 */
function avisosSistemaParaUsuario(int $idUsuario): array
{
    $out = [
        'urgente'    => [],
        'importante' => [],
        'noticia'    => [],
    ];

    try {
        $stmt = db()->prepare(
            'SELECT regularidade, cpf, email, dtNasc, acessDiretoria, acessSistema
               FROM cad_usuario
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $idUsuario]);
        $u = $stmt->fetch();
        if ($u === false) return $out;
    } catch (PDOException $e) {
        app_log('[fn_avisos::avisosSistemaParaUsuario/u] ' . $e->getMessage(), 'ERRO');
        return $out;
    }

    $regularidade = (string) ($u['regularidade'] ?? '');
    $acessDir     = (string) ($u['acessDiretoria'] ?? 'Não');
    $acessSis     = (string) ($u['acessSistema'] ?? 'Não');
    $ehMaster     = ($acessSis === 'Master');

    // ---------------------------------------------------------------------
    // URGENTE — 1) Inadimplências (OVERDUE / DECLINED / DECLINED_BY_ISSUER)
    // ---------------------------------------------------------------------
    try {
        $stmt = db()->prepare(
            "SELECT msg, status
               FROM sys_pagamento
              WHERE idUsuario = :u
                AND status IN ('OVERDUE', 'DECLINED', 'DECLINED_BY_ISSUER')"
        );
        $stmt->execute([':u' => $idUsuario]);
        while ($p = $stmt->fetch()) {
            $st     = strtoupper((string) ($p['status'] ?? ''));
            $motivo = ($st === 'OVERDUE') ? 'vencido' : 'rejeitado';
            $msgPag = trim((string) ($p['msg'] ?? ''));
            if ($msgPag === '') $msgPag = 'sem descrição';
            $out['urgente'][] = [
                'id'    => 0,
                'texto' => "Sistema: O seu pagamento '{$msgPag}' está {$motivo}",
            ];
        }
    } catch (PDOException $e) {
        app_log('[fn_avisos::avisosSistema/inadimplencia] ' . $e->getMessage(), 'ERRO');
    }

    // ---------------------------------------------------------------------
    // URGENTE — 2) Cadastro inativo
    // ---------------------------------------------------------------------
    if ($regularidade === 'Inativo') {
        $out['urgente'][] = [
            'id'    => 0,
            'texto' => 'Sistema: Seu cadastro está inativo.',
        ];
    }

    // ---------------------------------------------------------------------
    // URGENTE — 3) Prestação de contas: Reprovado e Vencido (< 15 dias via dtFim)
    // ---------------------------------------------------------------------
    try {
        $limite15 = date('Y-m-d', strtotime('-15 days'));

        $stmt = db()->prepare(
            "SELECT
                SUM(CASE WHEN status = 'Reprovado' THEN 1 ELSE 0 END) AS qtd_reprovado,
                SUM(CASE WHEN status = 'Vencido'   THEN 1 ELSE 0 END) AS qtd_vencido
               FROM fin_pat_auditoria
              WHERE idUsuario = :u
                AND status IN ('Reprovado', 'Vencido')
                AND dtFim IS NOT NULL
                AND dtFim >= :limite"
        );
        $stmt->execute([':u' => $idUsuario, ':limite' => $limite15]);
        $row = $stmt->fetch();

        $qtdReprovado = (int) ($row['qtd_reprovado'] ?? 0);
        $qtdVencido   = (int) ($row['qtd_vencido']   ?? 0);

        if ($qtdReprovado > 0) {
            $out['urgente'][] = [
                'id'    => 0,
                'texto' => "Você possui {$qtdReprovado} solicitações de prestação de contas reprovadas",
            ];
        }
        if ($qtdVencido > 0) {
            $out['urgente'][] = [
                'id'    => 0,
                'texto' => "Você possui {$qtdVencido} solicitações de prestação de contas comprazo vencido",
            ];
        }
    } catch (PDOException $e) {
        app_log('[fn_avisos::avisosSistema/prestacao_urgente] ' . $e->getMessage(), 'ERRO');
    }

    // ---------------------------------------------------------------------
    // IMPORTANTE — 1) Pagamentos pendentes
    // ---------------------------------------------------------------------
    try {
        $stmt = db()->prepare(
            "SELECT msg, dtVencimento
               FROM sys_pagamento
              WHERE idUsuario = :u
                AND status = 'PENDING'"
        );
        $stmt->execute([':u' => $idUsuario]);
        while ($p = $stmt->fetch()) {
            $msgPag = trim((string) ($p['msg'] ?? ''));
            if ($msgPag === '') $msgPag = 'sem descrição';
            $dtVenc = (string) ($p['dtVencimento'] ?? '');
            $dtFmt  = $dtVenc !== '' ? date('d/m/Y', strtotime($dtVenc)) : '—';
            $out['importante'][] = [
                'id'    => 0,
                'texto' => "Sistema: O seu pagamento '{$msgPag}' está pra vencer em '{$dtFmt}'",
            ];
        }
    } catch (PDOException $e) {
        app_log('[fn_avisos::avisosSistema/pendentes] ' . $e->getMessage(), 'ERRO');
    }

    // ---------------------------------------------------------------------
    // IMPORTANTE — 2) Cadastro faltando/inválido (CPF, Email, dtNasc)
    // ---------------------------------------------------------------------
    $problemas = [];

    $cpf = trim((string) ($u['cpf'] ?? ''));
    if ($cpf === '') {
        $problemas[] = 'CPF';
    } else {
        $cpfChk = validarCpf($cpf);
        if (!$cpfChk['ok']) $problemas[] = 'CPF';
    }

    $email = trim((string) ($u['email'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $problemas[] = 'Email';
    }

    $dtNasc = trim((string) ($u['dtNasc'] ?? ''));
    if ($dtNasc === '') {
        $problemas[] = 'Data de Nascimento';
    }

    if (!empty($problemas)) {
        $lista = implode('/', $problemas);
        $out['importante'][] = [
            'id'    => 0,
            'texto' => "Sistema: Seu cadastro do {$lista} está com problemas, favor verificar",
        ];
    }

    // ---------------------------------------------------------------------
    // IMPORTANTE — 3) Cadastro pendente
    // ---------------------------------------------------------------------
    if ($regularidade === 'Pendente') {
        $out['importante'][] = [
            'id'    => 0,
            'texto' => 'Sistema: Seu cadastro está ainda sendo analisado.',
        ];
    }

    // ---------------------------------------------------------------------
    // IMPORTANTE — 4) Anuidade em aberto
    //
    // Condição: regularidade = 'Inativo' + não Master + acessDiretoria Null/Não
    // + sem anuidade PAGA (RECEIVED/CONFIRMED/RECEIVED_IN_CASH) no ano vigente.
    // ---------------------------------------------------------------------
    if ($regularidade === 'Inativo'
        && !$ehMaster
        && ($acessDir === '' || $acessDir === 'Não')
    ) {
        try {
            $ano = (int) date('Y');
            $stmt = db()->prepare(
                "SELECT COUNT(*)
                   FROM sys_pagamento
                  WHERE idUsuario = :u
                    AND tipo IN ('anuidade', 'anuidade_filiado', 'anuidade_competidor')
                    AND status IN ('RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH')
                    AND YEAR(COALESCE(dtVencimento, dtAberto)) = :ano"
            );
            $stmt->execute([':u' => $idUsuario, ':ano' => $ano]);
            $pagas = (int) $stmt->fetchColumn();
            if ($pagas === 0) {
                $out['importante'][] = [
                    'id'    => 0,
                    'texto' => 'Sistema: Sua Anuidade está em aberto',
                ];
            }
        } catch (PDOException $e) {
            app_log('[fn_avisos::avisosSistema/anuidade] ' . $e->getMessage(), 'ERRO');
        }
    }

    // ---------------------------------------------------------------------
    // IMPORTANTE — 5) Prestação de contas: Pendente ou Adiado (< 30 dias via dtFim)
    // ---------------------------------------------------------------------
    try {
        $limite30 = date('Y-m-d', strtotime('-30 days'));

        $stmt = db()->prepare(
            "SELECT COUNT(*) AS qtd
               FROM fin_pat_auditoria
              WHERE idUsuario = :u
                AND status IN ('Pendente', 'Adiado')
                AND dtFim IS NOT NULL
                AND dtFim >= :limite"
        );
        $stmt->execute([':u' => $idUsuario, ':limite' => $limite30]);
        $qtd = (int) $stmt->fetchColumn();

        if ($qtd > 0) {
            $out['importante'][] = [
                'id'    => 0,
                'texto' => "Sistema: Você possui {$qtd} solicitações de prestação de contas que estão pendentes ou adiadas",
            ];
        }
    } catch (PDOException $e) {
        app_log('[fn_avisos::avisosSistema/prestacao_importante] ' . $e->getMessage(), 'ERRO');
    }

    // ---------------------------------------------------------------------
    // NOTÍCIA — Prestação de contas: Aguardando e Aprovado (< 15 dias via dtFim)
    // ---------------------------------------------------------------------
    try {
        $limite15 = date('Y-m-d', strtotime('-15 days'));

        $stmt = db()->prepare(
            "SELECT
                SUM(CASE WHEN status = 'Aguardando' THEN 1 ELSE 0 END) AS qtd_aguardando,
                SUM(CASE WHEN status = 'Aprovado'   THEN 1 ELSE 0 END) AS qtd_aprovado
               FROM fin_pat_auditoria
              WHERE idUsuario = :u
                AND status IN ('Aguardando', 'Aprovado')
                AND dtFim IS NOT NULL
                AND dtFim >= :limite"
        );
        $stmt->execute([':u' => $idUsuario, ':limite' => $limite15]);
        $row = $stmt->fetch();

        $qtdAguardando = (int) ($row['qtd_aguardando'] ?? 0);
        $qtdAprovado   = (int) ($row['qtd_aprovado']   ?? 0);

        if ($qtdAprovado > 0) {
            $out['noticia'][] = [
                'id'    => 0,
                'texto' => "Sistema: Você possui {$qtdAprovado} solicitações de prestação de contas aprovadas nos últimos 15 dias",
            ];
        }
        if ($qtdAguardando > 0) {
            $out['noticia'][] = [
                'id'    => 0,
                'texto' => "Sistema: Você possui {$qtdAguardando} solicitações de prestação de contas aguardando análise",
            ];
        }
    } catch (PDOException $e) {
        app_log('[fn_avisos::avisosSistema/prestacao_noticia] ' . $e->getMessage(), 'ERRO');
    }

    return $out;
}

// =========================================================================
// Escrita
// =========================================================================

function gravaAviso(array $dados)
{
    try {
        $dados = array_intersect_key($dados, array_flip(AVISO_CAMPOS));
        $erros = aviso_validar($dados);
        if (!empty($erros)) {
            app_log('[fn_avisos::gravaAviso] Validação: ' . implode(' ', $erros), 'ERRO');
            return false;
        }

        $cols = array_keys($dados);
        $ph   = array_map(static fn($c) => ':' . $c, $cols);
        $sql  = 'INSERT INTO sys_avisos (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

        $pdo  = db();
        $stmt = $pdo->prepare($sql);
        $params = [];
        foreach ($dados as $c => $v) {
            $params[':' . $c] = $v;
        }
        $stmt->execute($params);

        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        app_log('[fn_avisos::gravaAviso] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function atualizaAviso(int $id, array $dados): bool
{
    try {
        $dados = array_intersect_key($dados, array_flip(AVISO_CAMPOS));
        if (empty($dados)) return true;

        $atual = getAviso($id);
        if ($atual === false) {
            app_log("[fn_avisos::atualizaAviso] Aviso ID $id não existe.", 'ERRO');
            return false;
        }

        $final = [
            'idUsuario' => $atual['idUsuario'],
            'dtIni'     => $atual['dtIni'],
            'dtFim'     => $atual['dtFim'],
            'urgencia'  => $atual['urgencia'],
            'msg'       => $atual['msg'],
        ];
        foreach ($dados as $k => $v) {
            $final[$k] = $v;
        }

        $erros = aviso_validar($final);
        if (!empty($erros)) {
            app_log('[fn_avisos::atualizaAviso] Validação: ' . implode(' ', $erros), 'ERRO');
            return false;
        }

        $sets   = [];
        $params = [':ID' => $id];
        foreach ($dados as $c => $v) {
            $sets[] = "$c = :$c";
            $params[":$c"] = $v;
        }
        $sql  = 'UPDATE sys_avisos SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_avisos::atualizaAviso] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function apagaAviso(int $id): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM sys_avisos WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_avisos::apagaAviso] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}