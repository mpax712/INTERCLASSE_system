# Base fictícia e backups PostgreSQL

Os arquivos abaixo são criados na raiz deste projeto e ficam fora do Git e da publicação:

- `backup_original_<data_hora>.dump`: cópia privada do schema `public` antes da substituição, incluindo os dados originais, índices, sequências, funções, views e restrições.
- `modelo_ficticio_<data_hora>.dump`: esquema completo com somente os dados fictícios, para reutilizar em projetos compatíveis.
- `credenciais_demo_<data_hora>.json`: acessos fictícios, com senhas aleatórias e perfis de administrador, professor e representante.
- `manifesto_demo_<data_hora>.json`: contagens, checksums SHA-256, resultados de validação e indicação de aplicação no banco conectado.
- `validacao_demo_<data_hora>.json`: verificações da interface na cópia restaurada.

O modelo contém 12 turmas, 23 usuários, 228 equipes, 744 jogadores e mais de 500 jogos em seis eventos. Todos os e-mails usam `demo.invalid`. A semente `20261020` fixa os resultados esportivos; senhas e timestamps são gerados em cada execução. O Clash Royale usa partida única com coroas fictícias válidas.

## Requisitos

Python 3.11+, PHP com PDO PostgreSQL, utilitários PostgreSQL 17 (`pg_dump`, `pg_restore`, `psql`, `createdb`, `initdb`, `pg_ctl`) e Playwright para os testes de interface. Aponte `PG_BIN` para a pasta desses executáveis quando não estiverem no PATH. Em instalações extraídas sem privilégios, configure também `LD_LIBRARY_PATH` para a pasta da libpq correspondente. O processo exige as portas locais 55439 e 18089 disponíveis.

Informe `DATABASE_URL` no ambiente do processo, sem colocar a senha no código ou em comandos versionados. O utilitário recusa configuração conflitante em `includes/config.local.php`. `PLAYWRIGHT_MODULE` pode indicar o caminho absoluto do módulo instalado fora do projeto.

## Preparar e aplicar

```bash
python3 scripts/demo_database.py prepare --seed 20261020
```

Esse comando faz backup do original, restaura e verifica as duas cópias em PostgreSQL local, testa novos INSERTs e valida login, filtros, paginação e eventos na interface. Não altera a origem.

Para aplicar o manifesto gerado na mesma origem:

```bash
python3 scripts/demo_database.py apply manifesto_demo_DATA_HORA.json --replace-source
```

Também é possível executar a preparação e a aplicação autorizada em sequência:

```bash
python3 scripts/demo_database.py prepare --seed 20261020 --replace-source
```

A substituição ocorre em uma transação, bloqueia as tabelas da aplicação e compara a origem com a cópia restaurada do backup. Se a origem mudou, o comando cancela em vez de substituir dados novos. Sessões e históricos antigos ficam somente no backup original. O código e os schemas internos do Supabase não são substituídos.

## Restaurar em outro projeto

Configure `DATABASE_URL` para um banco PostgreSQL de destino vazio e execute:

```bash
python3 scripts/demo_database.py restore modelo_ficticio_DATA_HORA.dump
```

O destino deve ter o schema `public` vazio. A restauração inclui estrutura e dados, não precisa importar previamente o SQL base do projeto. O dump usa o usuário conectado como proprietário e não depende dos papéis internos do Supabase.

Para recuperar o original em um destino vazio, use o mesmo comando com `backup_original_DATA_HORA.dump`. Para substituir explicitamente um banco compatível já preenchido:

```bash
python3 scripts/demo_database.py restore backup_original_DATA_HORA.dump --replace
```

A opção `--replace` cria primeiro outro backup do destino. A restauração usa uma única transação. Os hashes podem ser conferidos com `sha256sum` e comparados ao manifesto. Não importe os dois dumps no mesmo destino.

## Acessar o sistema local

Com a conexão desejada no ambiente, use o roteador que impede acesso HTTP aos arquivos privados da raiz:

```bash
php -S 127.0.0.1:8080 scripts/demo_router.php
```

Abra `/index.php?page=login` e consulte o arquivo privado de credenciais para o acesso escolhido. No Apache, a regra em `.htaccess` também bloqueia esses arquivos. O backup original contém os dados reais e deve permanecer privado; somente o modelo fictício deve ser usado como base de demonstração.
