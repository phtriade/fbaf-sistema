# Sistema FBAF — Federação Baiana de Arco e Flecha

Site público e sistema de gestão da federação, em PHP (sem framework) e MySQL.

## Estrutura

| Local | Função |
|---|---|
| `index.php`, `site_*.php` | Área pública, sem login: apenas apresenta dados |
| `pub/` | Área pública (prevista; ainda não está no repositório) |
| `sys/` | Configuração (`config.php`), funções comuns (`fn_*.php`) e bibliotecas (`lib/tcpdf`) |
| `lay/` | Cabeçalho, rodapé, CSS e JS |
| `cad/` | Cadastro: login, recuperação de senha, usuários e clubes |
| `adm/` | Gestão master do sistema |
| `evt/` | Eventos: feriados, competições, reuniões, votações e cursos |
| `fin/` | Financeiro: movimentações, patrimônio, custas, previsão e balanço |
| `img/` | Imagens fixas |
| `log/` | Arquivos `.log` |

## Convenções

- Arquivos `fn_*.php` contêm funções. Os comuns a todos os módulos ficam em `sys/`; os de um módulo, na pasta do módulo.
- `lay/layout.css` e `lay/layout.js`: estilos e scripts genéricos.
- `lay/layout_<mod>.css|js`: específicos de um módulo (`cad`, `evt`...).
- `lay/layout_<mod>_<pagina>.css|js`: específicos de uma página.
- Cada página define `$layCssExtra` / `$layJsExtra` antes de incluir o cabeçalho/rodapé.
- Acesso ao banco pela função `db()` (PDO), definida em `sys/config.php`.

## Login e permissões

Há dois tipos de conta: **usuário** (pessoa física, `cad_usuario`) e **clube** (`cad_clube`).
Funções de sessão em `sys/fn_sessao.php`; níveis de acesso em `sys/fn_acesso.php`.

| Campo em `cad_usuario` | Valores |
|---|---|
| `acessFiliado` | Visitante, Filiado, Competidor |
| `acessClube` | Integrante, Gestor |
| `acessDiretoria` | Não, Presidencia, Conselho, Admin, Tecnica, Financa, Saude |
| `acessSistema` | Não, Master (libera `adm/`) |

### Permissões do financeiro (`fin/_init.php`)

O módulo exige login como usuário; clubes não acessam.

| Recurso | Ver | Editar |
|---|---|---|
| Movimentação, Patrimônio | Conselho, Financa | Financa |
| Contestações | Conselho, Financa | Conselho, Financa |
| Previsão orçamentária | Presidencia, Financa | Presidencia, Financa |
| Custas, Categorias | Financa | Financa |

## Pagamentos (ASAAS)

- Cobranças registradas na tabela `sys_pagamento`; funções em `sys/fn_pagamento.php`.
- O ASAAS avisa mudanças de status em `fin/webhook_asaas.php`, validado pelo cabeçalho `asaas-access-token`.
- Configurar em `sys/config.php`: `ASAAS_API_URL`, `ASAAS_API_KEY`, `ASAAS_WEBHOOK_TOKEN`.

## Banco de dados (prefixos)

| Prefixo | Conteúdo |
|---|---|
| `cad_` | usuários, clubes, documentos, transferências, recuperação de senha |
| `evt_` | agenda, competições, inscrições, resultados, cursos, reuniões, votações |
| `fin_` | classificações, movimentos, custas, previsão, patrimônio, balanço |
| `sys_` | avisos, log, pagamentos |

## Instalação

1. Requisitos: PHP 8 com `pdo_mysql` e MySQL/MariaDB.
2. Criar `sys/config.php` com: `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_CHARSET`, as constantes do ASAAS, a função `inicia_sessao()`, `db()` e `app_log()`.
3. Importar a estrutura do banco (o script SQL ainda não está no repositório).
4. Apontar o servidor web para a raiz do projeto (os caminhos começam em `/`).
5. Bloquear o acesso web a `log/` e `sys/`.

**Nunca envie ao Git** o `sys/config.php`, logs, uploads ou cópias do banco.
