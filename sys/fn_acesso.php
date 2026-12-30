<?php
// =========================================================================
// /sys/fn_acesso.php — Controle de nível de acesso
//
// Campos (todos em cad_usuario):
//   acessFiliado   : Visitante | Filiado | Competidor
//   acessClube     : Integrante | Gestor
//   acessDiretoria : Não | Presidencia | Conselho | Admin | Tecnica | Financa | Saude
//   acessSistema   : Não | Master
//   regularidade   : Ativo | Inativo | Pendente
//   idClube        : ID do clube vinculado (nullable)
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/fn_sessao.php';

function usuario_acessos(): ?array
{
    static $cache  = null;
    static $loaded = false;

    if ($loaded) return $cache;
    $loaded = true;

    if (!usuario_logado() || usuario_tipo() !== 'usuario') {
        return $cache = null;
    }

    try {
        $stmt = db()->prepare(
            'SELECT acessFiliado, acessClube, acessDiretoria, acessSistema,
                    regularidade, idClube
               FROM cad_usuario
              WHERE ID = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => usuario_id()]);
        $row = $stmt->fetch();
        if ($row === false) return $cache = null;

        return $cache = [
            'acessFiliado'   => (string) ($row['acessFiliado']   ?? 'Visitante'),
            'acessClube'     => (string) ($row['acessClube']     ?? 'Integrante'),
            'acessDiretoria' => (string) ($row['acessDiretoria'] ?? 'Não'),
            'acessSistema'   => (string) ($row['acessSistema']   ?? 'Não'),
            'regularidade'   => (string) ($row['regularidade']   ?? ''),
            'idClube'        => ($row['idClube'] !== null) ? (int) $row['idClube'] : null,
        ];
    } catch (PDOException $e) {
        app_log('[fn_acesso::usuario_acessos] ' . $e->getMessage(), 'ERRO');
        return $cache = null;
    }
}

function tem_acesso_filiado(): bool
{
    $a = usuario_acessos();
    return $a !== null && in_array($a['acessFiliado'], ['Filiado', 'Competidor'], true);
}

function is_gestor_clube(): bool
{
    $a = usuario_acessos();
    return $a !== null
        && $a['acessClube'] === 'Gestor'
        && $a['idClube'] !== null;
}

function tem_acesso_diretoria(): bool
{
    $a = usuario_acessos();
    return $a !== null && $a['acessDiretoria'] !== '' && $a['acessDiretoria'] !== 'Não';
}

function is_master(): bool
{
    $a = usuario_acessos();
    return $a !== null && $a['acessSistema'] === 'Master';
}

function opcao_diretoria_atual(): ?string
{
    $a = usuario_acessos();
    if ($a === null || $a['acessDiretoria'] === 'Não') return null;
    return $a['acessDiretoria'];
}

function regularidade_atual(): ?string
{
    $a = usuario_acessos();
    return $a !== null ? $a['regularidade'] : null;
}

function tem_regularidade_ativa(): bool
{
    return regularidade_atual() === 'Ativo';
}

function eh_visitante(): bool
{
    $a = usuario_acessos();
    if ($a === null) return false;
    if ($a['acessFiliado'] !== 'Visitante') return false;
    if ($a['acessDiretoria'] !== 'Não' && $a['acessDiretoria'] !== '') return false;
    return true;
}

function alertas_clube(int $idClube): array
{
    return [];
}

function exigir_master(): void
{
    if (!usuario_logado()) {
        header('Location: /cad/login.php', true, 303);
        exit;
    }
    if (!is_master()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        exit('Acesso negado.');
    }
}


function opcoes_sistema(): array {
    return [
        ['rotulo' => 'Usuários', 'pagina' => '/adm/adm_usuario.php', 'icone' => '👥'],
        ['rotulo' => 'Clubes',   'pagina' => '/adm/adm_clube.php',   'icone' => '️🏛️'],
        ['rotulo' => 'Finanças', 'pagina' => '/fin/painel.php',      'icone' => '💰'],
        ['rotulo' => 'Eventos',  'pagina' => '/evt/evento.php',      'icone' => '📅'],
        ['rotulo' => 'Senhas',   'pagina' => '/adm/adm_senha.php',   'icone' => '🔑'],
        ['rotulo' => 'Diversos', 'pagina' => '/adm/adm_diverso.php', 'icone' => '⚙️'],
    ];
}


function opcoes_federacao(): array
{
    $opcaoDir = opcao_diretoria_atual() ?? 'Não';

    $todos = [
        'financas'  => ['rotulo' => 'Finanças',            'pagina' => '/fin/painel.php',    'icone' => '💰'],
        'prestacao' => ['rotulo' => 'Prestação de Contas', 'pagina' => '/fin/prestacao.php', 'icone' => '📊'],
        'eventos'   => ['rotulo' => 'Eventos',             'pagina' => '/evt/evento.php',    'icone' => '📅'],
    ];

    $permissoes = [
        'Presidencia' => ['financas', 'prestacao', 'eventos'],
        'Conselho'    => ['financas', 'prestacao'],
        'Admin'       => ['financas', 'prestacao'],
        'Financa'     => ['financas', 'prestacao'],
        'Tecnica'     => ['financas', 'prestacao', 'eventos'],
        'Saude'       => ['financas', 'prestacao'],
        'Não'         => ['financas', 'prestacao'],
    ];

    $ativas = $permissoes[$opcaoDir] ?? ['financas', 'prestacao'];

    $out = [];
    foreach ($todos as $key => $info) {
        if (in_array($key, $ativas, true)) {
            $out[] = $info;
        }
    }
    return $out;
}
