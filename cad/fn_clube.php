<?php
// ==================================================================================
// Funções de acesso à tabela cad_clube
// ==================================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';

/**
 * Colunas editáveis de cad_clube (whitelist).
 * NOTA: 'senha' propositalmente FORA desta lista.
 * Use setSenhaClube() para gravar a senha (com hash).
 */
const CLUBE_CAMPOS = [
    'cnpj', 'nome', 'curto', 'email', 'logo', 'dtFundacao', 'regularidade',
    'descricao', 'telefone', 'instagram', 'idMunicipio',
];

/** Tamanho mínimo da senha do clube */
const CLUBE_SENHA_MIN_LEN = 6;

// =========================================================================
// Dados da página pública
// =========================================================================

/** Lista de municípios para o formulário (vazia se ainda não importados). */
function listaMunicipios(): array
{
    try {
        return db()->query('SELECT ID, nome FROM cad_municipio ORDER BY nome ASC')->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_clube::listaMunicipios] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}

/** Clubes com regularidade Ativo, somente com os campos que podem ser públicos. */
function listaClubesPublicos(): array
{
    try {
        return db()->query(
            "SELECT c.ID, c.nome, c.curto, c.email, c.logo, c.descricao, c.telefone,
                    c.instagram, c.dtFundacao, m.nome AS municipio
               FROM cad_clube c
               LEFT JOIN cad_municipio m ON m.ID = c.idMunicipio
              WHERE c.regularidade = 'Ativo'"
        )->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_clube::listaClubesPublicos] ' . $e->getMessage(), 'ERRO');
        return [];
    }
}

/** Lê os campos públicos enviados pelo formulário. */
function clubeSiteDoPost(array $post): array
{
    return [
        'descricao'   => trim(str_replace("\r\n", "\n", (string) ($post['descricao'] ?? ''))),
        'telefone'    => trim((string) ($post['telefone'] ?? '')),
        'instagram'   => trim((string) ($post['instagram'] ?? '')),
        'idMunicipio' => trim((string) ($post['idMunicipio'] ?? '')),
    ];
}

/**
 * Valida e normaliza os campos públicos.
 *
 * @return array{0: array<string,mixed>, 1: string[]} [dados para gravar, erros]
 */
function clubeSiteValidar(array $f): array
{
    $erros = [];

    if (mb_strlen($f['descricao']) > 500) {
        $erros[] = 'A apresentação deve ter no máximo 500 caracteres.';
    }

    // WhatsApp: guarda só DDD + número
    $fone = preg_replace('/\D/', '', $f['telefone']);
    if (strlen($fone) > 11 && strpos($fone, '55') === 0) $fone = substr($fone, 2);
    if ($f['telefone'] !== '' && (strlen($fone) < 10 || strlen($fone) > 11)) {
        $erros[] = 'WhatsApp inválido: informe DDD e número.';
    }

    // Instagram: aceita @nome, nome ou o endereço completo; guarda só o nome
    $insta = preg_replace('~^(https?://)?(www\.)?instagram\.com/~i', '', $f['instagram']);
    $insta = ltrim((string) preg_replace('~[/?#].*$~', '', $insta), '@');
    if ($f['instagram'] !== '' && !preg_match('/^[A-Za-z0-9._]{1,30}$/', $insta)) {
        $erros[] = 'Instagram inválido.';
    }

    $idMun = (int) $f['idMunicipio'];
    if ($idMun > 0 && !in_array($idMun, array_map('intval', array_column(listaMunicipios(), 'ID')), true)) {
        $erros[] = 'Município inválido.';
    }

    return [[
        'descricao'   => $f['descricao'] !== '' ? $f['descricao'] : null,
        'telefone'    => $fone !== '' ? $fone : null,
        'instagram'   => $insta !== '' ? $insta : null,
        'idMunicipio' => $idMun > 0 ? $idMun : null,
    ], $erros];
}

// =========================================================================
// CRUD base
// =========================================================================

/**
 * Busca um clube pelo ID (todos os campos após o ID, exceto senha) ou false.
 *
 * @param  int         $id
 * @return array|false
 */
function getClube(int $id)
{
    try {
        $stmt = db()->prepare(
            'SELECT cnpj, nome, curto, email, logo, dtFundacao, regularidade,
                    descricao, telefone, instagram, idMunicipio
               FROM cad_clube
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_clube::getClube] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Lista clubes com filtros opcionais.
 *
 * @param  string|null $busca
 * @param  string|null $regularidade
 * @return array|false
 */
function listaClube(?string $busca = null, ?string $regularidade = null)
{
    try {
        $pdo    = db();
        $sql    = 'SELECT ID, cnpj, nome, curto, email, logo, dtFundacao, regularidade
                     FROM cad_clube
                    WHERE 1=1';
        $params = [];

        if ($busca !== null && trim($busca) !== '') {
            $sql .= ' AND (nome LIKE :b OR curto LIKE :b OR cnpj LIKE :b OR email LIKE :b)';
            $params[':b'] = '%' . trim($busca) . '%';
        }

        if ($regularidade !== null && $regularidade !== '') {
            $sql .= ' AND regularidade = :regularidade';
            $params[':regularidade'] = $regularidade;
        }

        $sql .= ' ORDER BY nome ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_clube::listaClube] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Insere um novo clube (sem senha — use setSenhaClube() depois).
 * "nome" é obrigatório. Retorna ID inserido ou false.
 *
 * @param  array<string,mixed> $dados
 * @return int|false
 */
function gravaClube(array $dados)
{
    try {
        if (empty($dados['nome'])) {
            app_log('[fn_clube::gravaClube] Campo "nome" obrigatório ausente.', 'ERRO');
            return false;
        }

        // 'senha' é ignorada aqui propositalmente (fora da whitelist)
        $dados = array_intersect_key($dados, array_flip(CLUBE_CAMPOS));
        foreach ($dados as $k => $v) {
            if ($v === '') {
                $dados[$k] = null;
            }
        }

        $cols = array_keys($dados);
        $ph   = array_map(static fn($c) => ':' . $c, $cols);
        $sql  = 'INSERT INTO cad_clube (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

        $pdo  = db();
        $stmt = $pdo->prepare($sql);

        $params = [];
        foreach ($dados as $c => $v) {
            $params[':' . $c] = $v;
        }

        $stmt->execute($params);

        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        app_log('[fn_clube::gravaClube] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Atualiza campos de um clube pelo ID (não altera senha — use setSenhaClube()).
 *
 * @param  int                 $id
 * @param  array<string,mixed> $dados
 * @return bool
 */
function atualizaClube(int $id, array $dados): bool
{
    try {
        $dados = array_intersect_key($dados, array_flip(CLUBE_CAMPOS));
        if (empty($dados)) {
            return true;
        }
        foreach ($dados as $k => $v) {
            if ($v === '') {
                $dados[$k] = null;
            }
        }

        $sets   = [];
        $params = [':ID' => $id];
        foreach ($dados as $c => $v) {
            $sets[] = "$c = :$c";
            $params[":$c"] = $v;
        }

        $sql  = 'UPDATE cad_clube SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);

        return true;
    } catch (PDOException $e) {
        app_log('[fn_clube::atualizaClube] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Apaga um clube pelo ID.
 *
 * @param  int  $id
 * @return bool
 */
function apagaClube(int $id): bool
{
    try {
        $stmt = db()->prepare('DELETE FROM cad_clube WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_clube::apagaClube] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// SENHA (hash com password_hash / verificação com password_verify)
// =========================================================================

/**
 * Define (ou substitui) a senha do clube.
 * A senha recebida é em texto puro — esta função faz o hash antes de gravar.
 *
 * @param  int    $id
 * @param  string $senha  senha em texto puro (mín. CLUBE_SENHA_MIN_LEN chars)
 * @return bool
 */
function setSenhaClube(int $id, string $senha): bool
{
    try {
        if (strlen($senha) < CLUBE_SENHA_MIN_LEN) {
            app_log('[fn_clube::setSenhaClube] Senha muito curta (< ' . CLUBE_SENHA_MIN_LEN . ' chars).', 'ERRO');
            return false;
        }

        // Confirma que o clube existe
        $stmt = db()->prepare('SELECT ID FROM cad_clube WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        if ($stmt->fetch() === false) {
            app_log('[fn_clube::setSenhaClube] Clube não encontrado: ID ' . $id, 'ERRO');
            return false;
        }

        $hash = password_hash($senha, PASSWORD_DEFAULT);
        if ($hash === false) {
            app_log('[fn_clube::setSenhaClube] Falha ao gerar hash.', 'ERRO');
            return false;
        }

        $stmt = db()->prepare('UPDATE cad_clube SET senha = :senha WHERE ID = :id');
        $stmt->execute([':senha' => $hash, ':id' => $id]);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_clube::setSenhaClube] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Verifica se a senha informada confere com o hash armazenado.
 * Inclui rehash automático se o algoritmo padrão do PHP mudou.
 *
 * @param  int    $id
 * @param  string $senha  senha em texto puro
 * @return bool
 */
function verificaSenhaClube(int $id, string $senha): bool
{
    try {
        $stmt = db()->prepare('SELECT senha FROM cad_clube WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        if ($row === false || empty($row['senha'])) {
            return false;
        }
        if (!password_verify($senha, $row['senha'])) {
            return false;
        }

        // Rehash transparente se o algoritmo padrão mudou
        if (password_needs_rehash($row['senha'], PASSWORD_DEFAULT)) {
            $novoHash = password_hash($senha, PASSWORD_DEFAULT);
            if ($novoHash !== false) {
                $stmt2 = db()->prepare('UPDATE cad_clube SET senha = :senha WHERE ID = :id');
                $stmt2->execute([':senha' => $novoHash, ':id' => $id]);
            }
        }

        return true;
    } catch (PDOException $e) {
        app_log('[fn_clube::verificaSenhaClube] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Remove a senha do clube (volta a ficar NULL).
 *
 * @param  int  $id
 * @return bool
 */
function removeSenhaClube(int $id): bool
{
    try {
        $stmt = db()->prepare('UPDATE cad_clube SET senha = NULL WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_clube::removeSenhaClube] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Indica se o clube possui senha definida (sem expor o hash).
 *
 * @param  int  $id
 * @return bool
 */
function temSenhaClube(int $id): bool
{
    try {
        $stmt = db()->prepare('SELECT senha FROM cad_clube WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false && !empty($row['senha']);
    } catch (PDOException $e) {
        app_log('[fn_clube::temSenhaClube] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// BUSCAS PARA LOGIN
// =========================================================================

/**
 * Busca clube pelo "curto" (sigla/abreviação) — é UNIQUE no schema.
 * Retorna ID + todos os campos (exceto senha), ou false.
 *
 * @param  string $curto
 * @return array|false
 */
function getClubeByCurto(string $curto)
{
    try {
        $curto = trim($curto);
        if ($curto === '') {
            return false;
        }
        $stmt = db()->prepare(
            'SELECT ID, cnpj, nome, curto, email, logo, dtFundacao, regularidade
               FROM cad_clube
              WHERE curto = :curto
              LIMIT 1'
        );
        $stmt->execute([':curto' => $curto]);
        $row = $stmt->fetch();

        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_clube::getClubeByCurto] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Busca clube pelo CNPJ — é UNIQUE no schema.
 * Retorna ID + todos os campos (exceto senha), ou false.
 *
 * @param  string $cnpj
 * @return array|false
 */
function getClubeByCnpj(string $cnpj)
{
    try {
        $cnpj = trim($cnpj);
        if ($cnpj === '') {
            return false;
        }
        $stmt = db()->prepare(
            'SELECT ID, cnpj, nome, curto, email, logo, dtFundacao, regularidade
               FROM cad_clube
              WHERE cnpj = :cnpj
              LIMIT 1'
        );
        $stmt->execute([':cnpj' => $cnpj]);
        $row = $stmt->fetch();

        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_clube::getClubeByCnpj] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Busca clube pelo email.
 * ATENÇÃO: cad_clube.email NÃO tem UNIQUE no schema atual.
 * Se dois clubes compartilharem o mesmo email, esta função retorna
 * apenas o primeiro encontrado.
 *
 * @param  string $email
 * @return array|false
 */
function getClubeByEmail(string $email)
{
    try {
        $email = trim($email);
        if ($email === '') {
            return false;
        }
        $stmt = db()->prepare(
            'SELECT ID, cnpj, nome, curto, email, logo, dtFundacao, regularidade
               FROM cad_clube
              WHERE email = :email
              LIMIT 1'
        );
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch();

        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_clube::getClubeByEmail] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}