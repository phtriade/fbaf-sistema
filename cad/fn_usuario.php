<?php
// ==================================================================================
// Funções de acesso à tabela cad_usuario
// ==================================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_anuidade.php';

/**
 * Colunas editáveis de cad_usuario (whitelist).
 * NOTA: 'senha' propositalmente FORA desta lista.
 * Use setSenhaUsuario() para gravar a senha (com hash).
 */
const USUARIO_CAMPOS = [
    'acessFiliado', 'acessClube', 'acessDiretoria', 'acessSistema',
    'cpf', 'nome', 'curto', 'email', 'foto',
    'dtFiliado', 'dtNasc', 'sexo',
    'divBare', 'divComp', 'divRec', 'classificacao',
    'projeto', 'regularidade', 'idClube',
    'matBRA', 'matAFB', 'cargo',
];

/** Tamanho mínimo da senha do usuário */
const USUARIO_SENHA_MIN_LEN = 6;

// =========================================================================
// CRUD base
// =========================================================================

/**
 * Busca um usuário pelo ID.
 * Retorna todos os campos a partir do seguinte ao ID (NÃO inclui senha), ou false.
 *
 * @param  int         $id
 * @return array|false
 */
function getUsuario(int $id)
{
    try {
        $pdo = db();
        $stmt = $pdo->prepare(
            'SELECT acessFiliado, acessClube, acessDiretoria, acessSistema,
                    cpf, nome, curto, email, foto, dtFiliado, dtNasc, sexo,
                    divBare, divComp, divRec, classificacao, projeto,
                    regularidade, idClube, matBRA, matAFB, cargo
               FROM cad_usuario
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_usuario::getUsuario] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Lista usuários com filtros opcionais.
 *
 * @param  string|null $busca        Texto a procurar em nome, curto, cpf ou email
 * @param  int|null    $idClube      Filtra por clube
 * @param  string|null $regularidade Filtra por regularidade (ex: 'Ativo')
 * @return array|false
 */
function listaUsuario(?string $busca = null, ?int $idClube = null, ?string $regularidade = null)
{
    try {
        $pdo    = db();
        $sql    = 'SELECT ID, nome, curto, cpf, email, sexo, regularidade, idClube
                     FROM cad_usuario
                    WHERE 1=1';
        $params = [];

        if ($busca !== null && trim($busca) !== '') {
            $sql .= ' AND (nome LIKE :b OR curto LIKE :b OR cpf LIKE :b OR email LIKE :b)';
            $params[':b'] = '%' . trim($busca) . '%';
        }

        if ($idClube !== null) {
            $sql .= ' AND idClube = :idClube';
            $params[':idClube'] = $idClube;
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
        app_log('[fn_usuario::listaUsuario] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Lista usuários com filtros específicos da tela administrativa (Master).
 * Faz LEFT JOIN com cad_clube para trazer nome/sigla do clube.
 * Limitado a 500 linhas para não sobrecarregar a tela.
 *
 * @param  int|null    $matricula
 * @param  string|null $nome
 * @param  string|null $regularidade
 * @return array|false
 */
function listaUsuarioAdmin(?int $matricula = null, ?string $nome = null, ?string $regularidade = null)
{
    try {
        $sql = 'SELECT u.ID, u.nome, u.curto, u.email,
                       u.acessFiliado, u.acessClube, u.acessDiretoria, u.acessSistema,
                       u.regularidade, u.idClube,
                       c.nome  AS clubeNome,
                       c.curto AS clubeCurto
                  FROM cad_usuario u
                  LEFT JOIN cad_clube c ON c.ID = u.idClube
                 WHERE 1=1';
        $params = [];

        if ($matricula !== null) {
            $sql .= ' AND u.ID = :mat';
            $params[':mat'] = $matricula;
        }
        if ($nome !== null && trim($nome) !== '') {
            $sql .= ' AND u.nome LIKE :nome';
            $params[':nome'] = '%' . trim($nome) . '%';
        }
        if ($regularidade !== null && $regularidade !== '') {
            $sql .= ' AND u.regularidade = :reg';
            $params[':reg'] = $regularidade;
        }

        $sql .= ' ORDER BY u.nome ASC LIMIT 500';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    } catch (PDOException $e) {
        app_log('[fn_usuario::listaUsuarioAdmin] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Insere um novo usuário (sem senha — use setSenhaUsuario() depois).
 * Retorna o ID inserido (int) ou false em erro.
 * "nome" é obrigatório (NOT NULL na tabela).
 *
 * @param  array<string,mixed> $dados
 * @return int|false
 */
function gravaUsuario(array $dados)
{
    try {
        if (empty($dados['nome'])) {
            app_log('[fn_usuario::gravaUsuario] Campo "nome" obrigatório ausente.', 'ERRO');
            return false;
        }

        // Mantém apenas colunas permitidas ('senha' é ignorada aqui propositalmente)
        $dados = array_intersect_key($dados, array_flip(USUARIO_CAMPOS));
        // Normaliza '' para NULL (evita erro em DATE/INT)
        foreach ($dados as $k => $v) {
            if ($v === '') {
                $dados[$k] = null;
            }
        }

        $cols  = array_keys($dados);
        $ph    = array_map(static fn($c) => ':' . $c, $cols);
        $sql   = 'INSERT INTO cad_usuario (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';

        $pdo  = db();
        $stmt = $pdo->prepare($sql);

        $params = [];
        foreach ($dados as $c => $v) {
            $params[':' . $c] = $v;
        }

        $stmt->execute($params);

        $novoId = (int) $pdo->lastInsertId();
        if (($dados['regularidade'] ?? '') === 'Ativo') anuidade_marcar_manual($novoId);

        return $novoId;
    } catch (PDOException $e) {
        app_log('[fn_usuario::gravaUsuario] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Atualiza campos de um usuário pelo ID (não altera senha — use setSenhaUsuario()).
 * Retorna true em sucesso (mesmo se nenhum campo mudou) ou false em erro.
 *
 * @param  int                 $id
 * @param  array<string,mixed> $dados
 * @return bool
 */
function atualizaUsuario(int $id, array $dados): bool
{
    try {
        $dados = array_intersect_key($dados, array_flip(USUARIO_CAMPOS));
        if (empty($dados)) {
            return true; // nada a atualizar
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

        $sql  = 'UPDATE cad_usuario SET ' . implode(', ', $sets) . ' WHERE ID = :ID';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        if (($dados['regularidade'] ?? '') === 'Ativo') anuidade_marcar_manual($id);

        return true;
    } catch (PDOException $e) {
        app_log('[fn_usuario::atualizaUsuario] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Apaga um usuário pelo ID.
 *
 * Também remove o arquivo de certificado de instrutor do disco, se houver
 * (o registro em cad_usu_instrutor é apagado via ON DELETE CASCADE,
 * mas o PDF não — por isso capturamos o "doc" antes do delete).
 *
 * @param  int  $id
 * @return bool
 */
function apagaUsuario(int $id): bool
{
    try {
        // Captura o doc de instrutor ANTES de apagar o usuário
        $docInstrutor = null;
        try {
            $stmt = db()->prepare('SELECT doc FROM cad_usu_instrutor WHERE idUsuario = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            if ($row !== false && !empty($row['doc'])) {
                $docInstrutor = $row['doc'];
            }
        } catch (PDOException $e) {
            // tabela pode não existir em instalações parciais — ignora
        }

        $stmt = db()->prepare('DELETE FROM cad_usuario WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        $apagou = $stmt->rowCount() > 0;

        if ($apagou && $docInstrutor !== null) {
            _apagarArquivoCertificado($docInstrutor);
        }
        return $apagou;
    } catch (PDOException $e) {
        app_log('[fn_usuario::apagaUsuario] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// SENHA (hash com password_hash / verificação com password_verify)
// =========================================================================

/**
 * Define (ou substitui) a senha do usuário.
 * A senha recebida é em texto puro — esta função faz o hash antes de gravar.
 * Retorna true em sucesso ou false em erro.
 *
 * @param  int    $id
 * @param  string $senha  senha em texto puro (mín. USUARIO_SENHA_MIN_LEN chars)
 * @return bool
 */
function setSenhaUsuario(int $id, string $senha): bool
{
    try {
        if (strlen($senha) < USUARIO_SENHA_MIN_LEN) {
            app_log('[fn_usuario::setSenhaUsuario] Senha muito curta (< ' . USUARIO_SENHA_MIN_LEN . ' chars).', 'ERRO');
            return false;
        }

        // Confirma que o usuário existe
        $stmt = db()->prepare('SELECT ID FROM cad_usuario WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        if ($stmt->fetch() === false) {
            app_log('[fn_usuario::setSenhaUsuario] Usuário não encontrado: ID ' . $id, 'ERRO');
            return false;
        }

        $hash = password_hash($senha, PASSWORD_DEFAULT);
        if ($hash === false) {
            app_log('[fn_usuario::setSenhaUsuario] Falha ao gerar hash.', 'ERRO');
            return false;
        }

        $stmt = db()->prepare('UPDATE cad_usuario SET senha = :senha WHERE ID = :id');
        $stmt->execute([':senha' => $hash, ':id' => $id]);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_usuario::setSenhaUsuario] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Verifica se a senha informada confere com o hash armazenado.
 * Inclui rehash automático se o algoritmo padrão do PHP mudou
 * (password_needs_rehash) — transparente para o chamador.
 *
 * Retorna true se confere, false caso contrário (senha errada,
 * usuário inexistente, usuário sem senha, ou erro).
 *
 * @param  int    $id
 * @param  string $senha  senha em texto puro
 * @return bool
 */
function verificaSenhaUsuario(int $id, string $senha): bool
{
    try {
        $stmt = db()->prepare('SELECT senha FROM cad_usuario WHERE ID = :id LIMIT 1');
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
                $stmt2 = db()->prepare('UPDATE cad_usuario SET senha = :senha WHERE ID = :id');
                $stmt2->execute([':senha' => $novoHash, ':id' => $id]);
            }
        }

        return true;
    } catch (PDOException $e) {
        app_log('[fn_usuario::verificaSenhaUsuario] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Remove a senha do usuário (volta a ficar NULL).
 * Útil para "forçar redefinição no próximo acesso".
 *
 * @param  int  $id
 * @return bool
 */
function removeSenhaUsuario(int $id): bool
{
    try {
        $stmt = db()->prepare('UPDATE cad_usuario SET senha = NULL WHERE ID = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log('[fn_usuario::removeSenhaUsuario] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Indica se o usuário possui senha definida (sem expor o hash).
 *
 * @param  int  $id
 * @return bool
 */
function temSenhaUsuario(int $id): bool
{
    try {
        $stmt = db()->prepare('SELECT senha FROM cad_usuario WHERE ID = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false && !empty($row['senha']);
    } catch (PDOException $e) {
        app_log('[fn_usuario::temSenhaUsuario] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// BUSCAS PARA LOGIN
// =========================================================================

/**
 * Busca usuário pelo CPF (para fluxo de login).
 * Retorna ID + todos os campos (exceto senha), ou false.
 *
 * @param  string $cpf
 * @return array|false
 */
function getUsuarioByCpf(string $cpf)
{
    try {
        $cpf = trim($cpf);
        if ($cpf === '') {
            return false;
        }
        $stmt = db()->prepare(
            'SELECT ID, acessFiliado, acessClube, acessDiretoria, acessSistema,
                    cpf, nome, curto, email, foto, dtFiliado, dtNasc, sexo,
                    divBare, divComp, divRec, classificacao, projeto,
                    regularidade, idClube, matBRA, matAFB
               FROM cad_usuario
              WHERE cpf = :cpf
              LIMIT 1'
        );
        $stmt->execute([':cpf' => $cpf]);
        $row = $stmt->fetch();

        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_usuario::getUsuarioByCpf] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

/**
 * Busca usuário pelo email (para fluxo de login).
 * ATENÇÃO: o campo cad_usuario.email tem UNIQUE no schema atual.
 *
 * @param  string $email
 * @return array|false
 */
function getUsuarioByEmail(string $email)
{
    try {
        $email = trim($email);
        if ($email === '') {
            return false;
        }
        $stmt = db()->prepare(
            'SELECT ID, acessFiliado, acessClube, acessDiretoria, acessSistema,
                    cpf, nome, curto, email, foto, dtFiliado, dtNasc, sexo,
                    divBare, divComp, divRec, classificacao, projeto,
                    regularidade, idClube, matBRA, matAFB
               FROM cad_usuario
              WHERE email = :email
              LIMIT 1'
        );
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch();

        return $row === false ? false : $row;
    } catch (PDOException $e) {
        app_log('[fn_usuario::getUsuarioByEmail] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// Funções para tabelas vinculadas:
//   cad_usu_instrutor, cad_usu_classificador, cad_usu_juiz
// =========================================================================

/**
 * Whitelist de tabelas de papéis (anti-SQL-injection).
 * @return string[]
 */
function _tabelasPapelPermitidas(): array
{
    return ['cad_usu_instrutor', 'cad_usu_classificador', 'cad_usu_juiz'];
}

// -------------------------------------------------------------------------
// 1) LEITURA DO NÍVEL
// -------------------------------------------------------------------------

/**
 * Retorna o campo "nivel" do usuário em cad_usu_instrutor.
 *   string → nivel preenchido
 *   null   → registro existe mas nivel está NULL
 *   false  → não existe registro ou erro
 *
 * @param  int  $idUsuario
 * @return string|null|false
 */
function getInstrutor(int $idUsuario)
{
    return _getNivelPorUsuario('cad_usu_instrutor', $idUsuario);
}

function getClassificador(int $idUsuario)
{
    return _getNivelPorUsuario('cad_usu_classificador', $idUsuario);
}

function getJuiz(int $idUsuario)
{
    return _getNivelPorUsuario('cad_usu_juiz', $idUsuario);
}

/**
 * Helper interno: busca "nivel" em uma das tabelas cad_usu_*.
 * @param  string $tabela
 * @param  int    $idUsuario
 * @return string|null|false
 */
function _getNivelPorUsuario(string $tabela, int $idUsuario)
{
    if (!in_array($tabela, _tabelasPapelPermitidas(), true)) {
        return false;
    }
    try {
        $stmt = db()->prepare("SELECT nivel FROM $tabela WHERE idUsuario = :id LIMIT 1");
        $stmt->execute([':id' => $idUsuario]);
        $row = $stmt->fetch();
        if ($row === false) {
            return false;
        }
        return $row['nivel'];
    } catch (PDOException $e) {
        app_log("[fn_usuario::_getNivelPorUsuario($tabela)] " . $e->getMessage(), 'ERRO');
        return false;
    }
}

// -------------------------------------------------------------------------
// 2) LEITURA DO CERTIFICADO (somente instrutor)
// -------------------------------------------------------------------------

/**
 * Retorna o campo "doc" do instrutor (endereço do certificado).
 *   string → caminho relativo (ex.: /cad/doc/instrutores/...)
 *   null   → instrutor existe mas doc está NULL
 *   false  → não existe registro ou erro
 *
 * @param  int  $idUsuario
 * @return string|null|false
 */
function getCertificado(int $idUsuario)
{
    try {
        $stmt = db()->prepare('SELECT doc FROM cad_usu_instrutor WHERE idUsuario = :id LIMIT 1');
        $stmt->execute([':id' => $idUsuario]);
        $row = $stmt->fetch();
        if ($row === false) {
            return false;
        }
        return $row['doc'];
    } catch (PDOException $e) {
        app_log('[fn_usuario::getCertificado] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// -------------------------------------------------------------------------
// 3) GRAVAÇÃO (UPSERT) DO NÍVEL
// -------------------------------------------------------------------------

/**
 * Grava/atualiza o nível do usuário em cad_usu_instrutor.
 * Se idUsuario já existir, atualiza "nivel"; senão insere nova linha.
 *
 * @param  int    $idUsuario
 * @param  string $nivel      (máx. 20 chars)
 * @return bool
 */
function gravaInstrutor(int $idUsuario, string $nivel): bool
{
    return _gravaNivel('cad_usu_instrutor', $idUsuario, $nivel);
}

function gravaClassificador(int $idUsuario, string $nivel): bool
{
    return _gravaNivel('cad_usu_classificador', $idUsuario, $nivel);
}

function gravaJuiz(int $idUsuario, string $nivel): bool
{
    return _gravaNivel('cad_usu_juiz', $idUsuario, $nivel);
}

/**
 * Helper interno: upsert de "nivel" em uma das tabelas cad_usu_*.
 * @param  string $tabela
 * @param  int    $idUsuario
 * @param  string $nivel
 * @return bool
 */
function _gravaNivel(string $tabela, int $idUsuario, string $nivel): bool
{
    if (!in_array($tabela, _tabelasPapelPermitidas(), true)) {
        return false;
    }

    $nivel = trim($nivel);
    if ($nivel === '' || strlen($nivel) > 20) {
        app_log("[fn_usuario::_gravaNivel($tabela)] Nivel vazio ou > 20 chars.", 'ERRO');
        return false;
    }

    try {
        $pdo = db();

        // Verifica se já existe
        $stmt = $pdo->prepare("SELECT ID FROM $tabela WHERE idUsuario = :id LIMIT 1");
        $stmt->execute([':id' => $idUsuario]);
        $existe = $stmt->fetch();

        if ($existe === false) {
            $stmt = $pdo->prepare("INSERT INTO $tabela (idUsuario, nivel) VALUES (:id, :nivel)");
            $stmt->execute([':id' => $idUsuario, ':nivel' => $nivel]);
        } else {
            $stmt = $pdo->prepare("UPDATE $tabela SET nivel = :nivel WHERE idUsuario = :id");
            $stmt->execute([':id' => $idUsuario, ':nivel' => $nivel]);
        }

        return true;
    } catch (PDOException $e) {
        app_log("[fn_usuario::_gravaNivel($tabela)] " . $e->getMessage(), 'ERRO');
        return false;
    }
}

// -------------------------------------------------------------------------
// 4) GRAVAÇÃO DO CERTIFICADO (somente instrutor)
// -------------------------------------------------------------------------

/**
 * Arquiva o certificado do instrutor e salva o endereço no campo "doc".
 *
 * O 2º parâmetro pode ser:
 *   - array  : uma entrada de $_FILES (ex.: $_FILES['certificado']).
 *              A função valida, move o arquivo para /cad/doc/instrutores/
 *              e salva o caminho relativo.
 *   - string : caminho já existente (deve começar com "/cad/doc/").
 *              A função apenas grava o valor no campo "doc".
 *
 * Se o instrutor ainda não existir em cad_usu_instrutor, cria a linha
 * com "doc" preenchido e "nivel" = NULL. Se já existir, atualiza o "doc"
 * e remove o arquivo antigo (se era um upload gerenciado e diferente).
 *
 * @param  int          $idUsuario
 * @param  array|string $arquivo
 * @return bool
 */
function gravaCertificado(int $idUsuario, $arquivo): bool
{
    $novoCaminho       = null;
    $arquivoRecemSalvo = null;

    try {
        // 1) Resolve o caminho do certificado
        if (is_array($arquivo)) {
            $novoCaminho = _salvarArquivoCertificado($arquivo, $idUsuario);
            if ($novoCaminho === false) {
                return false;
            }
            $arquivoRecemSalvo = $novoCaminho;
        } elseif (is_string($arquivo) && trim($arquivo) !== '') {
            $novoCaminho = trim($arquivo);
            // Segurança: só aceita caminhos sob /cad/doc/
            if (strpos($novoCaminho, '/cad/doc/') !== 0) {
                app_log('[fn_usuario::gravaCertificado] Caminho fora de /cad/doc/: ' . $novoCaminho, 'ERRO');
                return false;
            }
        } else {
            app_log('[fn_usuario::gravaCertificado] Parâmetro de arquivo inválido.', 'ERRO');
            return false;
        }

        // 2) Upsert no banco
        $pdo  = db();
        $stmt = $pdo->prepare('SELECT ID, doc FROM cad_usu_instrutor WHERE idUsuario = :id LIMIT 1');
        $stmt->execute([':id' => $idUsuario]);
        $existente = $stmt->fetch();

        $docAntigo = null;

        if ($existente === false) {
            $stmt = $pdo->prepare('INSERT INTO cad_usu_instrutor (idUsuario, doc) VALUES (:id, :doc)');
            $stmt->execute([':id' => $idUsuario, ':doc' => $novoCaminho]);
        } else {
            $docAntigo = $existente['doc'];
            $stmt = $pdo->prepare('UPDATE cad_usu_instrutor SET doc = :doc WHERE idUsuario = :id');
            $stmt->execute([':id' => $idUsuario, ':doc' => $novoCaminho]);

            // 3) Remove arquivo antigo, se era diferente e gerenciado
            if (!empty($docAntigo) && $docAntigo !== $novoCaminho) {
                _apagarArquivoCertificado($docAntigo);
            }
        }

        return true;
    } catch (PDOException $e) {
        app_log('[fn_usuario::gravaCertificado] ' . $e->getMessage(), 'ERRO');
        // Rollback: se o arquivo novo foi salvo em disco mas o BD falhou, remove
        if ($arquivoRecemSalvo !== null) {
            _apagarArquivoCertificado($arquivoRecemSalvo);
        }
        return false;
    }
}

/**
 * Helper interno: valida e move um upload de certificado para
 * /cad/doc/instrutores/. Retorna o caminho relativo (ex.:
 * "/cad/doc/instrutores/cert_1001_20260101120000_ab12cd34.pdf")
 * ou false em caso de erro.
 *
 * @param  array $files      Entrada de $_FILES
 * @param  int   $idUsuario
 * @return string|false
 */
function _salvarArquivoCertificado(array $files, int $idUsuario)
{
    if (!isset($files['tmp_name'], $files['error'], $files['size'], $files['name'])) {
        app_log('[fn_usuario::_salvarArquivoCertificado] Estrutura de $_FILES inválida.', 'ERRO');
        return false;
    }

    if ($files['error'] !== UPLOAD_ERR_OK) {
        app_log('[fn_usuario::_salvarArquivoCertificado] Erro no upload: código ' . $files['error'], 'ERRO');
        return false;
    }

    // Tamanho máximo: 5 MB
    if ($files['size'] > 5 * 1024 * 1024) {
        app_log('[fn_usuario::_salvarArquivoCertificado] Arquivo > 5MB.', 'ERRO');
        return false;
    }

    // Extensão permitida
    $ext = strtolower(pathinfo($files['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
        app_log('[fn_usuario::_salvarArquivoCertificado] Extensão não permitida: ' . $ext, 'ERRO');
        return false;
    }

    // MIME real (defesa extra contra extensão forjada)
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $files['tmp_name']);
        finfo_close($finfo);
        $permitidos = ['application/pdf', 'image/jpeg', 'image/png'];
        if (!in_array($mime, $permitidos, true)) {
            app_log('[fn_usuario::_salvarArquivoCertificado] MIME não permitido: ' . $mime, 'ERRO');
            return false;
        }
    }

    // Pasta destino
    $baseDir = __DIR__ . '/doc/instrutores/';
    if (!is_dir($baseDir)) {
        if (!@mkdir($baseDir, 0755, true)) {
            app_log('[fn_usuario::_salvarArquivoCertificado] Falha ao criar pasta de upload.', 'ERRO');
            return false;
        }
    }

    // Nome único
    $nomeArquivo = 'cert_' . $idUsuario . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destino     = $baseDir . $nomeArquivo;

    if (!move_uploaded_file($files['tmp_name'], $destino)) {
        app_log('[fn_usuario::_salvarArquivoCertificado] Falha ao mover arquivo.', 'ERRO');
        return false;
    }
    @chmod($destino, 0644);

    // Caminho relativo à raiz do site (é o que vai para o campo doc)
    return '/cad/doc/instrutores/' . $nomeArquivo;
}

/**
 * Helper interno: remove um arquivo de certificado do disco.
 * Só atua se o caminho estiver sob /cad/doc/instrutores/ (proteção
 * contra path traversal).
 *
 * @param  string $caminhoRelativo
 * @return void
 */
function _apagarArquivoCertificado(string $caminhoRelativo): void
{
    if (strpos($caminhoRelativo, '/cad/doc/instrutores/') !== 0) {
        return;
    }
    $absoluto = dirname(__DIR__) . $caminhoRelativo;
    if (is_file($absoluto)) {
        @unlink($absoluto);
    }
}

// -------------------------------------------------------------------------
// 5) APAGAR REGISTRO (por idUsuario)
// -------------------------------------------------------------------------

/**
 * Apaga o registro de instrutor (e o arquivo de certificado, se houver).
 *
 * @param  int  $idUsuario
 * @return bool  true se apagou; false se não existia ou em erro
 */
function apagaInstrutor(int $idUsuario): bool
{
    try {
        // Busca doc antes de apagar, para limpar o arquivo do disco
        $stmt = db()->prepare('SELECT doc FROM cad_usu_instrutor WHERE idUsuario = :id LIMIT 1');
        $stmt->execute([':id' => $idUsuario]);
        $row = $stmt->fetch();

        $stmt = db()->prepare('DELETE FROM cad_usu_instrutor WHERE idUsuario = :id');
        $stmt->execute([':id' => $idUsuario]);
        $apagou = $stmt->rowCount() > 0;

        if ($apagou && $row !== false && !empty($row['doc'])) {
            _apagarArquivoCertificado($row['doc']);
        }
        return $apagou;
    } catch (PDOException $e) {
        app_log('[fn_usuario::apagaInstrutor] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

function apagaClassificador(int $idUsuario): bool
{
    return _apagaRegistroUsu('cad_usu_classificador', $idUsuario);
}

function apagaJuiz(int $idUsuario): bool
{
    return _apagaRegistroUsu('cad_usu_juiz', $idUsuario);
}

/**
 * Helper interno: delete por idUsuario em uma das tabelas cad_usu_*.
 * @param  string $tabela
 * @param  int    $idUsuario
 * @return bool
 */
function _apagaRegistroUsu(string $tabela, int $idUsuario): bool
{
    if (!in_array($tabela, _tabelasPapelPermitidas(), true)) {
        return false;
    }
    try {
        $stmt = db()->prepare("DELETE FROM $tabela WHERE idUsuario = :id");
        $stmt->execute([':id' => $idUsuario]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        app_log("[fn_usuario::_apagaRegistroUsu($tabela)] " . $e->getMessage(), 'ERRO');
        return false;
    }
}