# BioFrequência API

API PHP do sistema BioFrequência (TCC): registra as **entradas
atrasadas** e as **saídas antecipadas** dos alunos (as faltas ficam na
Sala do Futuro), avisa os responsáveis quando um aluno passa do limite
da escola e cuida da biometria do app da coordenação. Também: escolas
do catálogo da SEDUC-SP, contas por escola com aprovação da gestão,
calendário e horários das turmas, alertas, acompanhamento e a
administração do sistema.

Ver `AUDITORIA.md` para o histórico completo de diagnóstico, bugs
encontrados/corrigidos e o que foi testado em cada rodada.

## Dependências

- PHP >= 8.1 (com extensões `pdo` e `pdo_pgsql`; `zip` e `gd` para a importação por planilha)
- Composer
- PostgreSQL

## Configuração

```bash
composer install
cp config/config_example.php config/config.php
```

Edite `config/config.php` com os dados reais do banco e um
`JWT_SECRET_KEY` aleatório (ex.: `php -r "echo bin2hex(random_bytes(32));"`).
Esse arquivo é ignorado pelo git de propósito - nunca commite credenciais
reais.

**Se `DB_HOST` for do Supabase, use o *connection pooler* (PgBouncer),
não a conexão direta.** Cada requisição desta API abre sua própria
conexão PDO; o site chega a disparar 2-6 requisições ao mesmo tempo ao
carregar uma única tela, e a conexão direta do Supabase tem um limite
baixo de conexões simultâneas (mais apertado ainda no plano gratuito) -
isso já causou 500 intermitentes de verdade num teste real (ver
AUDITORIA.md). No painel do Supabase: Project Settings → Database →
Connection pooling → copie a *connection string* do modo "Transaction"
(porta `6543`) e use o host/porta/usuário de lá em `DB_HOST`/`DB_PORT`/
`DB_USER` (o usuário muda de formato, normalmente
`postgres.<referência-do-projeto>`).

## Banco de dados

**Passo obrigatório, fácil de esquecer**: `dashboard.php`,
`notificacao/listarNotificacoes.php` e `digital/*` usam tabelas
(`tb_acompanhamento`, `tb_alerta_encerrado`, `tb_biometria_facial`,
`tb_verificacao_facial`, `tb_codigo_vinculo`, `tb_dispositivo_aluno`,
`tb_checkin_biometrico`) que **não existem** no schema original do
Supabase - elas foram criadas só durante este projeto. Sem rodar a
migração abaixo no banco de produção, esses endpoints (e as telas do
desktop/site que dependem deles) respondem "Erro no servidor" (500). Ver
"Causa raiz de dias de erro 500" em `AUDITORIA.md` para o diagnóstico
completo (isto já aconteceu de verdade e ficou sem solução por dias).

Rode `database/migracao-completa.sql` inteiro no SQL Editor do Supabase
(ou via `psql`) contra o banco de produção - é seguro mesmo que algumas
tabelas já existam (todo `CREATE TABLE` usa `IF NOT EXISTS`, e o único
`ALTER TABLE` está protegido contra "já existe"; testado rodando duas
vezes seguidas sem erro):

```bash
psql -U seu_usuario -d seu_banco -f database/migracao-completa.sql
```

O script já inclui as migrações **005** (escopo por escola, fila de
ocorrências do app e níveis de alerta), da qual o código atual depende
em quase todo endpoint, **006** (presença, consentimento e biometria cifrada do app da
coordenação), **007** (sessões e dispositivos conectados, preferências
da conta e chamados de suporte) e **008** (catálogo de escolas, papel e
aprovação das contas, saída antecipada, horário das turmas, calendário e
configuração da escola, avisos por limite), **009** (confirmação do e-mail
no cadastro), **010** (senhas mais seguras e cargo na equipe) e **011**
(avisos aos responsáveis por tipo e mensagens da coordenação, com o
histórico de quem enviou). Em 30/10/2026 o banco de produção **ainda não
tinha nenhuma das duas**. Para saber se falta alguma migração, abra
`/health.php`: ele responde 503 com `"schema": "desatualizado"` e a
lista em `"faltando"`.

**A partir da migração 015 a própria API aplica o que falta**, a cada
início do container (`database/migrar.php`, chamado pelo
`docker-entrypoint.sh`): cada migração numa transação, registrada em
`tb_migracao`. Se uma falhar, nada dela fica no banco e o container não
sobe - o Render mantém a versão anterior no ar. Ou seja: **o merge na
`master` é o momento em que o banco muda**. `php database/migrar.php
--listar` mostra o que falta sem aplicar. Regras das migrações
automáticas (sem `BEGIN`/`COMMIT`, idempotentes, sem `CONCURRENTLY`) em
`helpers/migracoes.php`; os testes unitários conferem cada arquivo.

> **Migração 016 (ciclo de vida):** além das tabelas e colunas novas, ela
> **converte para maiúsculas o nome de todos os alunos** (pedido da
> escola), guardando cada nome original em `tb_backup_nome_aluno`. Para
> desfazer: `UPDATE tb_aluno a SET nome_aluno = b.nome_original FROM
> tb_backup_nome_aluno b WHERE b.id_aluno = a.id_aluno;`. Ver
> `docs/ARQUITETURA.md`, item 11.

> **Migração 017 (contato comercial):** só cria `tb_contato_comercial`, das
> mensagens do formulário do site público (ver "Contato comercial do site
> público"). Para desfazer: `DROP TABLE tb_contato_comercial; DELETE FROM
> tb_migracao WHERE numero = 17;`.

> **Migração 018 (responsável por escola):** cada escola passa a ter o
> próprio cadastro do responsável (`tb_responsavel.id_escola`). CPF,
> telefone e e-mail são únicos dentro da escola, não mais no banco
> inteiro: o pai com um filho em cada escola é cadastrado nas duas, com
> os mesmos dados, e uma escola nunca vê nem altera o cadastro da outra.
> O responsável que estava vinculado (ou tinha mensagens) a alunos de duas
> escolas vira um cadastro em cada uma; a linha sem escola possível (sem
> vínculo, sem aluno e sem mensagem) é apagada. O cadastro que fica sem
> aluno nenhum (agora e depois, ao remover o último vínculo ou excluir o
> aluno) perde o telefone e o e-mail, para não impedir outro cadastro com
> o mesmo contato na escola; o nome e o CPF ficam para o histórico.
> `001_schema_base.sql` e `004` não recriam a unicidade global depois dela.

Alternativamente, os arquivos individuais em `database/migrations/`
(`001_schema_base.sql` reproduz o schema original de produção, com as
mesmas restrições CHECK/UNIQUE - não precisa rodar lá; `002`, `003`,
`005` a `011` são os que faltavam; `004_responsavel_cpf_unique.sql` é
opcional e não faz nada depois da 018). Todos podem ser rodados mais de uma vez sem erro. As tabelas
novas já saem com RLS ligado e sem política, como as que existem no
Supabase: só a API (dona das tabelas) as acessa, e não a API REST
pública do Supabase.

## Rodando localmente

```bash
php -S 127.0.0.1:8089
```

A API fica disponível em `http://127.0.0.1:8089/`. O desktop aponta pra
ela via `appsettings.json` (ver o repositório `SoftwareDesktop`).

## Testes

```bash
php tests/helpers_test.php
```

Testes unitários puros (sem banco): validação, CPF, fuso da escola,
CORS, status de notificação, calendário escolar (Páscoa, feriados,
horário e tolerância), indicadores e alertas, avisos, catálogo de
escolas, equipe e escalonamento.

Testes de integração (requisições HTTP de verdade + conferência no
banco): `tests/integracao_test.php`. **Apaga todos os dados do banco
apontado** - só roda com `BANCO_DE_TESTE=1` e banco em localhost. O CI
(`.github/workflows/api.yml`) roda tudo contra um Postgres 17 com as
restrições de produção, com `php -S` e com a imagem Docker (Apache); veja
lá as variáveis usadas. Para rodar na sua máquina, com um Postgres de
teste e a API no ar:

```bash
php -S 127.0.0.1:8099 tests/mock_provedores.php &   # WhatsApp, e-mail, Asaas e Workers AI falsos
BANCO_DE_TESTE=1 API_URL=http://127.0.0.1:8080 API_COBRANCA_URL=http://127.0.0.1:8081 DB_NAME=biofrequencia_teste \
  JWT_SECRET_KEY=... SITE_URL=https://site-teste.example CORS_ORIGENS=https://site-teste.example \
  EMAIL_API_TOKEN=... ASAAS_API_URL=http://127.0.0.1:8099/asaas/v3 ASAAS_API_KEY='$aact_teste' \
  ASAAS_WEBHOOK_TOKEN=... php tests/integracao_test.php
```

A seção "Planos e cobrança" precisa da mesma API rodando uma segunda vez,
com `COBRANCA_ATIVA=1` e `DIAS_DE_TESTE=14`, no mesmo banco (`API_COBRANCA_URL`), e das
variáveis `ASAAS_*` apontando para o Asaas falso. A do assistente com IA
precisa das duas APIs com `IA_ATIVA=1`, `IA_LIMITE_DIARIO=6`, `IA_LIMITE_DIARIO_TOTAL=8`,
`IA_API_URL=http://127.0.0.1:8099/cloudflare/client/v4` e
`CLOUDFLARE_ACCOUNT_ID`/`CLOUDFLARE_AI_TOKEN` de teste (os mesmos no teste,
com `IA_LOG`). O jeito mais simples é o Docker:

```bash
docker compose -f docker-compose.teste.yml up -d --build --wait api api-cobranca provedores-falsos
docker compose -f docker-compose.teste.yml run --rm testes
docker compose -f docker-compose.teste.yml down -v
```

Arquitetura e fluxos entre site, app, API e banco: `docs/ARQUITETURA.md`.

## Estrutura

```
Authentication/   autenticação (JWT)
biometria/        cadastro/verificação de biometria facial
biometria/        app da coordenação: consentimento, cadastro e identificação facial, digital
presenca/         presenças registradas pelo app (facial, digital ou manual)
digital/          check-in pelo celular do próprio aluno (fluxo anterior)
acompanhamento/   registro de contatos com responsáveis
user/             coordenação, alunos, turmas, entradas atrasadas e saídas antecipadas, alertas, dashboard
registro/         registros do dia (entradas atrasadas e saídas), remoção pela gestão e importação
                  do que foi anotado sem internet (modelo .xlsx, prévia e confirmação)
escola/           busca no catálogo de escolas, configuração, horários, calendário e equipe da escola
admin/            painel da equipe do sistema (ADMIN_EMAILS): escolas, contas, chamados, catálogo,
                  contatos do site
publico/          o que o site público chama sem login: formulário de contato
conta/            minha conta: perfil, senha, preferências, dispositivos conectados,
                  confirmação do e-mail (link do cadastro e da troca de e-mail)
suporte/          chamados de suporte abertos pela coordenação
ia/               Assistente BioFrequência: perguntas sobre os dados da escola (plano Pro, docs/IA.md)
helpers/          validação, respostas, calendário escolar, indicadores, alertas e avisos
database/         conexão PDO, migrações SQL e o catálogo de escolas (dados/escolas-sp.csv)
config/           configuração (config.php é local, não versionado)
ocorrencia/       ocorrências enviadas pelo app e revisão pela coordenação
notificacao/      mensagens aos responsáveis: histórico, envio pela coordenação (modelos,
                  contatos, prévia, envio) e "tentar de novo"
responsavel/      cadastro e vínculo de responsáveis
familia/          app BioFrequência Família (responsáveis, só leitura, autenticação própria):
                  código por e-mail, filhos, registros e avisos (docs/APP-FAMILIA.md)
relatorio/        exportação XML
importacao/       importação de turmas e alunos por planilha: modelo .xlsx, prévia e confirmação
tests/            testes unitários e de integração
docs/             arquitetura
```

## Importação de turmas e alunos por planilha

A coordenação cadastra turmas e alunos em lote a partir de uma planilha
(Excel `.xlsx`/`.xls`, LibreOffice `.ods` ou `.csv`, até 2 MB), lida com o
[PhpSpreadsheet](https://github.com/PHPOffice/PhpSpreadsheet):

1. `importacao/modelo.php` devolve o modelo `.xlsx` da escola: abas
   Instruções, Turmas (turma, período, início e fim da aula) e Alunos
   (nome completo, turma, data de nascimento, gênero e, opcionalmente, o
   responsável: nome, CPF, telefone, e-mail, parentesco e "avisar por"),
   com listas suspensas e as turmas que a escola já tem.
2. `importacao/previa.php` recebe o arquivo (`multipart/form-data`, campo
   `arquivo`) e devolve cada linha conferida - `nova`/`novo`, `existente`
   (a escola já tem: fica como está) ou `erro` (com o motivo) - sem gravar
   nada, e o `hash` do arquivo.
3. `importacao/confirmar.php` recebe o mesmo arquivo e o `hash` da prévia,
   refaz a conferência com o banco de agora e grava as linhas novas numa
   transação só, com a escola travada (`pg_advisory_xact_lock`): ou tudo
   entra, ou nada. Importar a mesma planilha de novo não duplica nada.

Os campos são os que o banco já tem (não há matrícula/RA): o aluno
repetido é reconhecido pelo nome + data de nascimento na escola, e o
responsável pelo CPF (o que já está na escola só é vinculado; irmãos com
o mesmo CPF dividem o mesmo responsável). Tudo fica na escola de quem
importa: CPF, telefone ou e-mail cadastrados em outra escola não contam,
e a escola ganha o próprio cadastro do responsável (migração 018).

## Importação de entradas e saídas registradas sem internet

Sem internet, a coordenação anota as entradas atrasadas e as saídas
antecipadas no Excel; quando a conexão volta, importa a planilha (no site
ou no programa do computador). É independente da importação de turmas e
alunos e usa o mesmo leitor seguro de arquivos (`helpers/planilha.php`).

1. `registro/modeloImportacao.php` devolve o modelo `.xlsx`: abas
   Instruções, Ocorrências (código do aluno, nome, turma, data, horário,
   tipo, motivo/justificativa, justificada?, observação e quem buscou) e
   Alunos (código, nome, turma e período de todos os alunos da escola). Na
   aba Ocorrências, digitar o código traz o nome e a turma (PROCV).
2. `registro/previaImportacao.php` confere cada linha com as regras do
   lançamento manual (`helpers/importacaoOcorrencias.php`): aluno da escola
   (pelo código ou, sem ele, pelo nome e a turma), dia de aula, dentro do
   horário da turma, entrada atrasada só depois da tolerância, nada no
   futuro. Devolve `nova`, `existente` (já registrada: fica como está) ou
   `erro` (com o motivo), sem gravar nada.
3. `registro/confirmarImportacao.php` recebe o mesmo arquivo e o `hash` da
   prévia e registra as linhas novas numa transação só, pela mesma função
   do lançamento manual (uma entrada atrasada e uma saída antecipada por
   aluno por dia). Importar de novo não duplica nada.

Não há matrícula no banco: o identificador é o código interno do aluno,
que o modelo traz. Os responsáveis não recebem um aviso por registro
importado (chegaria horas ou dias depois, vários de uma vez); o aviso de
limite continua, no máximo um por período, como no lançamento manual.

## Avisos e mensagens aos responsáveis

**Avisos automáticos.** Na configuração da escola (`escola/configuracao.php`
e `escola/salvarConfiguracao.php`), a coordenação liga ou desliga cada
tipo: entrada atrasada e saída
antecipada (um aviso a cada registro, desligados por padrão) e limite de
entradas atrasadas e de saídas antecipadas (no máximo um aviso por
período, ligados por padrão). As chaves antigas `aviso_cada_registro` e
`aviso_automatico` continuam valendo para quem ainda as manda (o app e
versões antigas): mudar uma delas muda os dois tipos dela.

**Mensagem da coordenação.** Para os responsáveis de um aluno, por
WhatsApp ou e-mail:

1. `notificacao/modelos.php`: os modelos de texto (livre, entrada atrasada,
   saída antecipada, atrasos e saídas frequentes, pedido de conversa) e
   as variáveis (`{aluno}`, `{responsavel}`, `{turma}`, `{escola}`, `{data}`).
2. `notificacao/contatos.php` (`id_aluno`): os responsáveis do aluno, com o
   telefone e o e-mail de cada um e os canais sugeridos (o preferido).
3. `notificacao/previa.php`: a mensagem exatamente como vai sair para cada
   responsável e canal, sem gravar nem enviar nada.
4. `notificacao/enviar.php` (`id_aluno`, `mensagem`, `destinos`, `chave`):
   grava e entrega pelo WhatsApp e pelo e-mail do BioFrequência. Devolve,
   para cada destino, `enviada`, `pendente` (canal ainda não configurado
   no servidor: a mensagem espera em Notificações) ou `erro`.
5. `notificacao/reenviar.php` (`id_notificacao`): "Enviar" um aviso
   pendente (no Básico, os avisos automáticos esperam esse clique) ou
   "Tentar de novo" um com erro. Grava quem enviou e quando
   (`envio_manual_por`, `envio_manual_em`, migração 026).

**Canais compartilhados.** Todas as escolas usam o mesmo número de WhatsApp
e o mesmo e-mail de avisos do BioFrequência; a equipe da escola não acessa
nenhum deles. O e-mail sai como "<Escola> via BioFrequência", com assunto
"Aviso da <Escola>: <Aluno>", HTML e texto, e responder-para no e-mail de
contato da escola. O WhatsApp orienta a família a falar direto com a escola
e a responder SAIR para não receber mais: `notificacao/whatsappWebhook.php`
(público, assinatura `X-Hub-Signature-256` conferida com
`WHATSAPP_APP_SECRET`) grava só o hash do número em
`tb_descadastro_whatsapp`, e o próximo envio para ele vira `erro` com o
motivo. Os canais próprios das escolas (migração 015) foram aposentados: os
dados antigos ficam no banco, sem uso.

O histórico (`notificacao/listarNotificacoes.php`) mostra os avisos
automáticos e as mensagens da coordenação, com quem enviou, quando e a
situação; filtra por `status` e por `origem` (`manual` ou `automatico`).

**Sem mensagem repetida.** Cada mensagem leva uma `chave` (um UUID criado
pela tela antes de enviar). A API grava a mensagem antes de entregar, com
índice único em chave + responsável + canal: o mesmo pedido repetido
(clique duplo, conexão que caiu no meio) não envia de novo e responde com
o que já tinha acontecido. "Tentar de novo" só pega mensagem que está com
erro, numa atualização só, então dois cliques não mandam duas vezes. O
e-mail vai com `Idempotency-Key` (uma por mensagem), para o provedor
descartar uma repetição da mesma entrega.

**Provedores oficiais** (variáveis abaixo): e-mail por HTTP no formato do
[Resend](https://resend.com/docs/api-reference/emails/send-email), e
WhatsApp pela [WhatsApp Cloud API da Meta](https://developers.facebook.com/docs/whatsapp/cloud-api)
(ou um provedor autorizado com o mesmo formato). A Meta só entrega
mensagens iniciadas pela escola com um **modelo aprovado**
(`WHATSAPP_TEMPLATE`), com uma variável `{{1}}` que recebe o texto. Os
testes usam provedores falsos (`tests/mock_provedores.php`): nenhuma
mensagem de verdade sai.

**Contratar e configurar.** O passo a passo (Resend, Meta, modelo aprovado,
custos e a lista de eventos que disparam mensagem) está em
`docs/ENVIO-AUTOMATICO.md`. Depois de configurar, a equipe do sistema confere
com `admin/testarEnvio.php` (`canal`, `destino`): uma mensagem de teste para o
próprio e-mail ou celular, pelo mesmo caminho dos avisos, que responde se o
provedor aceitou ou por que recusou.

## Contato comercial do site público

O formulário de contato da página pública do site (sem login) grava em
`tb_contato_comercial` (migração 017); as regras ficam em
`helpers/contatoComercial.php`.

- `publico/contato.php` (sem token) — `{ nome, email, telefone?, escola?,
  cargo?, mensagem, consentimento: true, site: "" }`. 201 `{ id_contato }`
  com "Recebemos sua mensagem. A equipe do BioFrequência vai responder pelo
  e-mail informado."; 422 com a mensagem do campo e `dados.campo` (nome 2 a
  120 caracteres, e-mail válido até 150, telefone opcional com 10 ou 11
  dígitos, escola até 150, cargo até 80, mensagem 10 a 2000,
  `consentimento` exatamente `true`); 429 "Recebemos muitas mensagens
  agora. Tente de novo mais tarde." com 5 mensagens da mesma rede na
  última hora ou 100 no total nas últimas 24 horas.
  - `site` é um campo escondido contra robôs: preenchido, a resposta é o
    mesmo 201 (com `id_contato: null`) e nada é gravado nem avisado.
  - A equipe (`ADMIN_EMAILS`) recebe um e-mail pelo remetente do sistema,
    com "responder para" o e-mail de quem escreveu. Sem provedor, ou se ele
    recusar, a mensagem continua gravada e a resposta continua 201.
- `admin/contatos.php` (equipe do sistema) — `{ pagina?, so_novos? }` →
  `{ contatos: [{ id_contato, nome, email, telefone, escola, cargo,
  mensagem, criado_em, lido_em, lido_por }], pagina_atual, total_paginas,
  total_registros, novos }`, mais novos primeiro, 20 por página; `lido_por`
  é o nome da conta que marcou e `novos` é o total ainda não lido.
- `admin/marcarContatoLido.php` (equipe do sistema) — `{ id_contato, lido:
  true | false }` → `{ id_contato, lido_em }`; 404 para contato que não
  existe. Os dois respondem 404 a quem não é da equipe, como o resto de
  `admin/`.

**LGPD.** Só entra mensagem com o consentimento marcado, e os dados servem
só para responder ao contato. O IP de quem escreveu nunca é gravado:
`ip_hash` é o HMAC-SHA256 do IP com uma chave derivada da `JWT_SECRET_KEY`
(fora do banco), usado só para o limite por rede. Pedido de exclusão do
titular: `DELETE FROM tb_contato_comercial WHERE lower(email) =
lower('<e-mail>')`. Nenhum preço ou plano comercial aparece na API.

**O IP atrás do proxy.** No Render a API fica atrás do balanceador, e o
`REMOTE_ADDR` é o dele: com `CONFIAR_PROXY=1` (já no `render.yaml`) vale o
último endereço do `X-Forwarded-For` (o que o balanceador acrescentou: o do Render acrescenta ao cabeçalho recebido, e o começo dele pode ser forjado). Sem a variável o cabeçalho é
ignorado, porque qualquer cliente o escreve — não ligue num servidor exposto
direto. Quem forjar o cabeçalho atrás do proxy para trocar de "rede" ainda
esbarra no limite do dia (100 no total). Os testes no Docker e no CI ligam
a variável para simular redes diferentes.

## Segurança

- Senhas com Argon2id (`helpers/senha.php`, parâmetros mínimos do
  OWASP); hashes antigos (bcrypt, ou texto puro de antes da primeira
  correção) viram Argon2id no próximo login certo.
- Senha forte obrigatória (cadastro, troca e senha nova): 8 a 128
  caracteres, com maiúscula, minúscula, número e caractere especial. A
  API responde 422 com a lista do que falta em `dados.requisitos_senha`.
- Limite de tentativas de login (`helpers/tentativas.php`, migração 010):
  5 erros com o mesmo e-mail ou 20 da mesma rede em 15 minutos fazem
  esperar (429 com `Retry-After`). E-mail e IP ficam só como hash, e a
  resposta leva o mesmo tempo com ou sem conta para o e-mail.
- "Esqueci minha senha" (`conta/esqueciSenha.php` →
  `conta/redefinirSenha.php`): link por e-mail que vale 1 hora e uma vez,
  com resposta igual para e-mail com ou sem conta; a senha nova derruba
  todos os aparelhos conectados.
- Autenticação via JWT (`Authorization: Bearer <token>`) obrigatória em
  todo endpoint que expõe dado de aluno/coordenação.
- App da família (`familia/`): token próprio (escopo `familia`, chave
  separada), recusado nos endpoints da equipe, e o da equipe recusado lá.
  Login por CPF + código de 6 números por e-mail (só o HMAC no banco),
  resposta igual com ou sem CPF cadastrado. Ver `docs/APP-FAMILIA.md`.
- Mensagens de erro para o cliente nunca incluem detalhes de exceção/SQL
  (`helpers/resposta.php`); o detalhe completo vai para o log do
  servidor.
- `device_secret` (biometria digital) fica em texto puro no banco de
  propósito - é um segredo simétrico necessário para verificar a
  assinatura HMAC dos check-ins, não uma senha de usuário. Considere
  criptografar essa coluna em repouso (pgcrypto) em produção.

## Variáveis de ambiente

| Variável | Obrigatória | Para quê |
|---|---|---|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | sim | Conexão com o PostgreSQL. No Docker, o entrypoint gera `config/config.php` a partir delas. |
| `JWT_SECRET_KEY` | sim | Assina os tokens de login. Use uma string aleatória com **pelo menos 32 caracteres** (ex.: `php -r "echo bin2hex(random_bytes(32));"`), diferente em cada ambiente: a biblioteca de JWT recusa chave menor e, no Docker, a API nem sobe. Trocar a chave encerra as sessões abertas. |
| `CORS_ORIGENS` | não | Origens liberadas, separadas por vírgula (ex.: `https://biofrequencia.vercel.app`). Barra final e maiúsculas não importam. Um `*` num trecho do host libera os previews da Vercel (`https://site-git-*-equipe.vercel.app`); `https://*.vercel.app` é recusado. Sem ela valem as origens locais de desenvolvimento. |
| `SITE_URL` | não | Endereço do site nos links dos e-mails (confirmar o e-mail, aprovar contas, entrar). Sem ela, vale a primeira origem fixa de `CORS_ORIGENS`. |
| `BIOMETRIA_CHAVE` | para a biometria | Chave que cifra os vetores faciais e as digitais no banco: 64 caracteres hexadecimais (ou o base64 do `generateValue` do Render). Sem ela, os endpoints de biometria respondem 503. **Não troque depois de cadastrar alunos**: a biometria gravada com a chave antiga deixa de abrir e precisa ser refeita. |
| `PORT` | não | Porta do Apache no container (padrão 8080). O Render define sozinho. |
| `ADMIN_EMAILS` | não | E-mails da equipe do sistema (tela `/admin` do site: escolas, contas, chamados de suporte), separados por vírgula. É ela quem aprova as contas novas de escolas que ainda não usam o sistema. Sem ela, ninguém vê a área de administração. |
| `WHATSAPP_API_URL`, `WHATSAPP_TOKEN` | não | O número de WhatsApp do BioFrequência, que manda os avisos de todas as escolas (formato da Meta Cloud API). Sem eles, os avisos por WhatsApp ficam pendentes em Notificações e a escola vê que o canal ainda não está disponível. |
| `WHATSAPP_TEMPLATE`, `WHATSAPP_TEMPLATE_IDIOMA` | não | Modelo aprovado pela Meta, com uma variável (`{{1}}`) que recebe a mensagem, e o idioma (padrão `pt_BR`). Fora da janela de 24 h a Meta só entrega modelos. |
| `WHATSAPP_WEBHOOK_VERIFY_TOKEN`, `WHATSAPP_APP_SECRET` | com o WhatsApp | Webhook da Meta em `notificacao/whatsappWebhook.php`: o token de verificação informado no painel da Meta e o segredo do app que assina cada aviso. Sem os dois, o webhook responde 503 e o SAIR não é registrado. |
| `EMAIL_AVISOS_API_URL`, `EMAIL_AVISOS_API_TOKEN`, `EMAIL_AVISOS_REMETENTE` | não | A conta de e-mail dos avisos às famílias, separada da de sistema. Cada uma vazia usa a `EMAIL_*` correspondente. |
| `EMAIL_API_URL`, `EMAIL_API_TOKEN`, `EMAIL_REMETENTE` | para o cadastro | E-mail por HTTP, no formato da API do Resend (`{from, to[], subject, text, html}` com token Bearer): o link de confirmação de quem se cadastra, os avisos de aprovação e (sem as `EMAIL_AVISOS_*`) os avisos por e-mail aos responsáveis. O Render não tem servidor de e-mail, então `mail()` não entrega nada lá. Sem provedor, a equipe do sistema confirma o e-mail das contas novas à mão em `/admin`. |
| `SMTP_REMETENTE` | não | Alternativa ao e-mail por HTTP: remetente para o `mail()` do PHP, num servidor com sendmail. |
| `CONFIAR_PROXY` | no Render | `1` quando a API fica atrás de um proxy (o balanceador do Render): o formulário de contato do site lê o IP do último endereço do `X-Forwarded-For` (o que o balanceador acrescentou), para o limite por rede. Sem ela vale o `REMOTE_ADDR`. Nunca ligue num servidor exposto direto: qualquer um forja o cabeçalho. |
| `COBRANCA_ATIVA` | não | `1` liga os planos por escola (Básico R$ 300/mês ou R$ 3.000/ano, até 5 contas; Pro R$ 450/mês ou R$ 4.500/ano, até 15 contas e o software desktop) e a cobrança pelo Asaas. **Desligada (padrão), tudo funciona como antes**: todas as escolas têm envio automático e nada é cobrado. **Ligada, a escola sem plano pago, cortesia ou teste fica bloqueada** (403 `assinatura_necessaria` em tudo, menos entrar, conta, plano e suporte): antes de ligar, dê cortesia ou crie a assinatura das escolas que já usam o sistema. Ver `docs/COBRANCA.md`. |
| `FAMILIA_ATIVA` | não | `1` liga o app **BioFrequência Família** (responsáveis, só leitura) para todas as escolas **enquanto a cobrança estiver desligada** (padrão: desligado). Com `COBRANCA_ATIVA=1` ela não vale: o app fica só para as escolas no Pro com o acesso liberado. Ver `docs/APP-FAMILIA.md`. |
| `DIAS_DE_TESTE` | não | Dias de teste da escola que ainda não pagou, contados da primeira conta aprovada dela (padrão 0: sem teste). No teste a escola usa tudo do Básico. Só vale com `COBRANCA_ATIVA`. |
| `ASAAS_API_URL` | com a cobrança | API do Asaas: `https://api-sandbox.asaas.com/v3` (testes) ou `https://api.asaas.com/v3` (produção). |
| `ASAAS_API_KEY` | com a cobrança | Chave de API da conta do Asaas que recebe (começa com `$aact_`). Vai no cabeçalho `access_token`. Se o `$` do começo se perder (alguns painéis e `.env` o tratam como variável), a API o devolve. |
| `ASAAS_WEBHOOK_TOKEN` | com a cobrança | Token (32+ caracteres aleatórios) que o Asaas manda no cabeçalho `asaas-access-token` dos avisos em `pagamento/webhook.php`. Sem ele, o webhook responde 503. |
| `ASAAS_CARTEIRA_SOCIO` | com a cobrança | `walletId` da conta Asaas do sócio, que recebe o split de cada mensalidade. |
| `ASAAS_PERCENTUAL_SOCIO` | não | Percentual do split para o sócio (padrão 50). |
| `IA_ATIVA` | não | `1` liga o Assistente BioFrequência (IA para relatórios, plano Pro): `ia/situacao.php` e `ia/perguntar.php`. Desligada (padrão), o assistente responde 503 `ia_indisponivel`. Ver `docs/IA.md`. |
| `CLOUDFLARE_ACCOUNT_ID`, `CLOUDFLARE_AI_TOKEN` | com a IA | Conta da Cloudflare e token **só com a permissão Workers AI** (provedor do assistente, com cota diária gratuita e sem treino com os dados). O token fica só no painel do Render. |
| `IA_MODELO` | não | Modelo do Workers AI (padrão `@cf/meta/llama-3.3-70b-instruct-fp8-fast`). |
| `IA_LIMITE_DIARIO` | não | Perguntas ao assistente por escola por dia (padrão 15). |
| `IA_LIMITE_DIARIO_TOTAL` | não | Perguntas ao assistente por dia somando todas as escolas (padrão 40), para não passar da cota gratuita do Workers AI. |
| `IA_API_URL` | **só nos testes** | Aponta o assistente para o Workers AI falso de `tests/mock_provedores.php`. |

A tela Escola › Envio de avisos (`escola/canais.php`) mostra, por canal, se
o envio do BioFrequência está disponível e se é automático (Pro) ou manual
(Básico), e o e-mail para respostas da escola. Ver `docs/ENVIO-AUTOMATICO.md`.

## Docker

Ambiente local completo (PostgreSQL 17 + migrações + a mesma imagem que
vai para o Render), com as variáveis em `.env` (copie de `.env.exemplo`;
o `.env` fica fora do Git e da imagem):

```bash
docker compose up -d --build     # API em http://localhost:8080 (banco na porta 5433)
docker compose logs -f api
docker compose down              # os dados ficam no volume "dados"
```

Testes de integração no Docker, iguais aos do CI (banco descartável e
provedores falsos de WhatsApp e e-mail - nenhuma mensagem real sai):

```bash
docker compose -f docker-compose.teste.yml up -d --build --wait api provedores-falsos
docker compose -f docker-compose.teste.yml run --rm testes
docker compose -f docker-compose.teste.yml down -v
```

O site aponta para essa API com `NEXT_PUBLIC_API_URL=http://localhost:8080/`
no `.env.local` dele.

Só a imagem, sem compose:

```bash
docker build -t biofrequencia-api .
docker run -p 8080:8080 --env-file .env -e DB_HOST=seu-host -e DB_PORT=5432 \
  -e DB_NAME=biofrequencia -e DB_USER=postgres biofrequencia-api
curl http://localhost:8080/health.php
```

O container recusa subir se faltar alguma variável obrigatória — é melhor
falhar na inicialização do que responder erro na primeira requisição.

### Variáveis no Render

No painel do serviço: Environment → "Add from .env". Use `.env.exemplo`
como modelo; o banco é o Supabase pelo **connection pooler** (o host
direto `db.<ref>.supabase.co` só tem IPv6, que o Render não acessa).

## Quando o navegador acusar erro de CORS

Confira primeiro se não é a URL da API que está errada. Um caminho
inexistente devolve 404, e um 404 sem cabeçalho de CORS aparece no
console como "blocked by CORS policy". Teste direto:

```bash
curl -i -X POST https://sua-api/health.php -H 'Origin: https://seu-site.com'
```

- Resposta com `Access-Control-Allow-Origin`: o CORS está certo.
- Resposta 404 com `{"sucesso":false,...}`: a URL base está errada.
- Sem `Access-Control-Allow-Origin`: a origem do site não está em `CORS_ORIGENS`.
- Site em HTTPS chamando API em HTTP: o navegador bloqueia por conteúdo
  misto e a mensagem no console parece CORS. Publique a API em HTTPS.
