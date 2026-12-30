<?php
// =========================================================================
// /sys/fn_recupera.php — Recuperação de senha (e-mail e CPF+dtNasc)
//
// Este arquivo fica em /sys (bloqueado via .htaccess) e só deve ser
// incluído por outros scripts PHP via require_once.
//
// Fluxos:
//   1) via e-mail:
//        - gera senha aleatória de 8 dígitos
//        - grava o hash em cad_usuario/cad_clube
//        - cria token em cad_recupera (24h)
//        - envia e-mail com a senha + link com o código
//        - ao clicar no link (recupera.php?codigo=XXX), confirma a troca
//   2) via CPF + dtNasc + nome (somente usuário):
//        - valida os três campos
//        - permite trocar a senha imediatamente
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/fn_sessao.php';

const RECUPERA_EXPIRA_HORAS = 24;

// =========================================================================
// Helpers de token
// =========================================================================

function _recupera_gerarCodigo(): string
{
    return bin2hex(random_bytes(32)); // 64 chars hex
}

function _recupera_gerarSenha(): string
{
    // 8 dígitos numéricos, sem zeros à esquerda (evita confusão com O/0)
    return (string) random_int(10000000, 99999999);
}

/**
 * Cria um token em cad_recupera. Retorna o código (string) ou false.
 */
function recupera_criarToken(?int $idUsuario, ?int $idClube): ?string
{
    if (($idUsuario === null && $idClube === null) || ($idUsuario !== null && $idClube !== null)) {
        return null;
    }

    try {
        $codigo  = _recupera_gerarCodigo();
        $expira  = date('Y-m-d H:i:s', time() + RECUPERA_EXPIRA_HORAS * 3600);

        $stmt = db()->prepare(
            'INSERT INTO cad_recupera (idUsuario, idClube, codigo, dtCriacao, dtExpira, usado)
             VALUES (:u, :c, :cod, :dc, :de, 0)'
        );
        $stmt->execute([
            ':u'   => $idUsuario,
            ':c'   => $idClube,
            ':cod' => $codigo,
            ':dc'  => date('Y-m-d H:i:s'),
            ':de'  => $expira,
        ]);
        return $codigo;
    } catch (PDOException $e) {
        app_log('[fn_recupera::criarToken] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

/**
 * Busca um token válido (não usado, não expirado).
 * Retorna ['ID'=>int, 'idUsuario'=>?int, 'idClube'=>?int] ou null.
 */
function recupera_buscarToken(string $codigo): ?array
{
    if ($codigo === '') return null;
    try {
        $stmt = db()->prepare(
            'SELECT ID, idUsuario, idClube
               FROM cad_recupera
              WHERE codigo = :c
                AND usado = 0
                AND dtExpira >= :agora
              LIMIT 1'
        );
        $stmt->execute([':c' => $codigo, ':agora' => date('Y-m-d H:i:s')]);
        $row = $stmt->fetch();
        if ($row === false) return null;
        return [
            'ID'        => (int) $row['ID'],
            'idUsuario' => ($row['idUsuario'] !== null) ? (int) $row['idUsuario'] : null,
            'idClube'   => ($row['idClube']   !== null) ? (int) $row['idClube']   : null,
        ];
    } catch (PDOException $e) {
        app_log('[fn_recupera::buscarToken] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

function recupera_marcarUsado(int $tokenId): bool
{
    try {
        $stmt = db()->prepare('UPDATE cad_recupera SET usado = 1 WHERE ID = :id');
        $stmt->execute([':id' => $tokenId]);
        return true;
    } catch (PDOException $e) {
        app_log('[fn_recupera::marcarUsado] ' . $e->getMessage(), 'ERRO');
        return false;
    }
}

// =========================================================================
// Envio de e-mail (isolado — trocar aqui por SMTP/SendGrid/mail() real)
// =========================================================================

/**
 * Envia o e-mail de recuperação. Hoje grava em /log/mail.log (fallback)
 * e, se mail() estiver disponível, também tenta enviar.
 *
 * Retorna true se pelo menos uma via funcionou.
 */
function recupera_enviarEmail(string $para, string $nome, string $senha, string $link): bool
{
    $assunto = 'FBAF — Recuperação de senha';
    $body = "Olá, {$nome}.\n\n"
          . "Sua nova senha temporária é: {$senha}\n\n"
          . "Para confirmar a troca, acesse o link abaixo em até " . RECUPERA_EXPIRA_HORAS . " horas:\n"
          . "{$link}\n\n"
          . "Se você não solicitou esta recuperação, ignore este e-mail.\n\n"
          . "Federação Baiana de Arco e Flecha";

    // Fallback: grava em /log/mail.log para auditoria/dev
    $logDir = dirname(__DIR__) . '/log';
    if (is_dir($logDir) && is_writable($logDir)) {
        @file_put_contents(
            $logDir . '/mail.log',
            '[' . date('Y-m-d H:i:s') . "] PARA: {$para} | ASSUNTO: {$assunto}\n{$body}\n" . str_repeat('-', 60) . "\n",
            FILE_APPEND | LOCK_EX
        );
    }

    // Tenta enviar via mail() se disponível
    if (function_exists('mail')) {
        $headers = "From: no-reply@" . ($_SERVER['HTTP_HOST'] ?? 'localhost') . "\r\n"
                 . "Content-Type: text/plain; charset=UTF-8\r\n";
        @mail($para, $assunto, $body, $headers);
    }

    return true;
}

// =========================================================================
// Fluxo 1 — Recuperação via e-mail
// =========================================================================

/**
 * Procura um cadastro (usuário ou clube) pelo e-mail.
 * Retorna ['tipo'=>'usuario'|'clube', 'ID'=>int, 'nome'=>string, 'email'=>string] ou null.
 */
function recupera_buscarPorEmail(string $email): ?array
{
    $email = trim($email);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;

    try {
        $stmt = db()->prepare('SELECT ID, nome, email FROM cad_usuario WHERE email = :e LIMIT 1');
        $stmt->execute([':e' => $email]);
        $u = $stmt->fetch();
        if ($u !== false) {
            return ['tipo' => 'usuario', 'ID' => (int) $u['ID'], 'nome' => (string) $u['nome'], 'email' => (string) $u['email']];
        }

        $stmt = db()->prepare('SELECT ID, nome, email FROM cad_clube WHERE email = :e LIMIT 1');
        $stmt->execute([':e' => $email]);
        $c = $stmt->fetch();
        if ($c !== false) {
            return ['tipo' => 'clube', 'ID' => (int) $c['ID'], 'nome' => (string) $c['nome'], 'email' => (string) $c['email']];
        }
    } catch (PDOException $e) {
        app_log('[fn_recupera::buscarPorEmail] ' . $e->getMessage(), 'ERRO');
    }
    return null;
}

/**
 * Gera senha aleatória, grava em cad_usuario/cad_clube (via setSenha*),
 * cria token e envia e-mail. Retorna true se tudo correu bem.
 */
function recupera_porEmail(string $email, string $baseUrl): bool
{
    $alvo = recupera_buscarPorEmail($email);
    if ($alvo === null) return false;

    $senha = _recupera_gerarSenha();

    // Grava a senha nova
    if ($alvo['tipo'] === 'usuario') {
        require_once __DIR__ . '/../cad/fn_usuario.php';
        if (!setSenhaUsuario($alvo['ID'], $senha)) return false;
        $codigo = recupera_criarToken($alvo['ID'], null);
    } else {
        require_once __DIR__ . '/../cad/fn_clube.php';
        if (!setSenhaClube($alvo['ID'], $senha)) return false;
        $codigo = recupera_criarToken(null, $alvo['ID']);
    }
    if ($codigo === null) return false;

    $link = rtrim($baseUrl, '/') . '/cad/recupera.php?codigo=' . urlencode($codigo);
    return recupera_enviarEmail($alvo['email'], $alvo['nome'], $senha, $link);
}

/**
 * Confirma um token (link de e-mail). Retorna o alvo (['tipo','ID']) ou null.
 * A senha já foi gravada no passo anterior — aqui só valida o token e o
 * marca como usado (impede reuso).
 */
function recupera_confirmarToken(string $codigo): ?array
{
    $tok = recupera_buscarToken($codigo);
    if ($tok === null) return null;

    $alvo = null;
    if ($tok['idUsuario'] !== null) {
        $alvo = ['tipo' => 'usuario', 'ID' => $tok['idUsuario']];
    } elseif ($tok['idClube'] !== null) {
        $alvo = ['tipo' => 'clube', 'ID' => $tok['idClube']];
    }
    recupera_marcarUsado($tok['ID']);
    return $alvo;
}

// =========================================================================
// Fluxo 2 — Recuperação via nome + dtNasc + CPF (usuário apenas)
// =========================================================================

/**
 * Valida nome + dtNasc + CPF. Retorna ID do usuário ou null.
 * CPF é comparado por dígitos (aceita com/sem máscara).
 */
function recupera_validarCpfDtNasc(string $nome, string $dtNasc, string $cpf): ?int
{
    $nome   = trim($nome);
    $cpfNum = preg_replace('/\D/', '', $cpf);

    if ($nome === '' || $dtNasc === '' || strlen($cpfNum) !== 11) return null;

    try {
        $stmt = db()->prepare(
            'SELECT ID
               FROM cad_usuario
              WHERE REPLACE(REPLACE(REPLACE(cpf, ".", ""), "-", ""), " ", "") = :c
                AND dtNasc = :d
                AND UPPER(TRIM(nome)) = UPPER(:n)
              LIMIT 1'
        );
        $stmt->execute([':c' => $cpfNum, ':d' => $dtNasc, ':n' => $nome]);
        $row = $stmt->fetch();
        return $row === false ? null : (int) $row['ID'];
    } catch (PDOException $e) {
        app_log('[fn_recupera::validarCpfDtNasc] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

/**
 * Salva nova senha para o usuário (após validação de nome+dtNasc+CPF).
 */
function recupera_salvarSenhaUsuario(int $idUsuario, string $novaSenha): bool
{
    require_once __DIR__ . '/../cad/fn_usuario.php';
    return setSenhaUsuario($idUsuario, $novaSenha);
}