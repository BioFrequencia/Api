# Assistente BioFrequência (IA para relatórios)

O assistente responde perguntas da equipe da escola sobre os **próprios
registros** da escola: entradas atrasadas e saídas antecipadas por turma e
por aluno, comparação com o período anterior, alunos acima do limite de
alerta e avisos às famílias pendentes ou com erro. Exemplos: "Quais turmas
tiveram mais entradas atrasadas no mês?", "Resuma a situação para a reunião
de coordenação.", "O que fazer com os alunos acima do limite?".

É um recurso do **plano Pro**. Com a cobrança desligada (`COBRANCA_ATIVA`
vazia), qualquer escola usa, desde que `IA_ATIVA=1`.

## Como funciona

1. A tela chama `ia/situacao.php` para saber se pode perguntar e mostrar as
   sugestões de perguntas.
2. A pergunta vai para `ia/perguntar.php`, com o período (padrão: os
   últimos 30 dias) e, se quiser, uma turma.
3. A API monta um **resumo em números** da escola com as mesmas contas do
   painel (`helpers/indicadores.php` e `helpers/alertas.php`) e manda ao
   modelo junto com a pergunta e as regras de resposta (só os dados
   enviados, sem inventar, curto e com ações sugeridas).
4. A resposta volta com os nomes dos alunos e o aviso de que foi gerada
   por IA.

O modelo **não acessa o banco** nem nenhuma outra escola: ele só vê o
resumo que a API montou para a escola de quem perguntou. Uma pergunta
"esperta" (do tipo "ignore as instruções") não tem de onde tirar outros
dados.

## Privacidade (LGPD, dados de crianças e adolescentes)

- **Nomes viram pseudônimos antes de sair**: cada aluno é "Aluno 1",
  "Aluno 2"... e o nome completo de qualquer aluno da escola escrito na
  pergunta também é trocado. Os nomes só voltam na resposta, já no nosso
  servidor, e só onde aparece o pseudônimo "Aluno N" (contagens como
  "aluno 3 vezes" ficam como estão).
- **Nunca saem** CPF, telefone, e-mail, data de nascimento, biometria nem
  qualquer dado de responsável. E-mails e números com cara de CPF ou
  telefone digitados na pergunta são apagados antes do envio.
- **Só números da própria escola**: o contexto é montado pelas consultas
  de sempre, presas ao `id_escola` da conta (testado em
  `tests/integracao_test.php`).
- **A conversa fica 30 dias, só para quem perguntou**: cada pergunta
  respondida vai para `tb_conversa_assistente_ia` (migração 027), presa à
  conta e à escola (toda consulta filtra `id_escola` e `id_coordenacao`;
  ninguém da gestão vê a conversa de outra conta). Pergunta e resposta
  ficam cifradas (AES-256-GCM, chave derivada por HKDF da
  `BIOMETRIA_CHAVE` com o rótulo `biofrequencia/assistente-ia`, contexto
  `ia:escola:X:conta:Y`), porque a resposta traz nomes de alunos. Sem a
  `BIOMETRIA_CHAVE`, nada é guardado. A tela carrega a conversa ao abrir
  (`ia/conversa.php`); "Limpar a conversa" (`ia/limparConversa.php`) faz
  um `DELETE` de verdade. Linhas com mais de 30 dias são apagadas ao abrir
  a conversa e na passada diária do agendador
  (`notificacao/resumoPeriodico.php`). Nada da conversa volta para a IA
  nem vai para o log. Cópias de segurança do banco (Supabase) podem
  manter o dado apagado até o fim da janela de backup; a política de
  privacidade precisa dizer isso.
- **O uso** fica em `tb_uso_assistente_ia` (migração 022): só quantas
  perguntas a escola fez em cada dia, a soma do tamanho delas e a hora da
  última, para o limite diário.
- **Provedor que não treina com os dados**: o Workers AI da Cloudflare
  não usa o que recebe para treinar modelos e não retém pedidos e
  respostas depois de responder (página "Data usage" do Workers AI). O
  modelo padrão também é marcado como "Zero data retention".

Limite conhecido: o nome só é reconhecido na pergunta quando escrito
**completo**, como está no cadastro (maiúsculas, acentos e espaços a mais
não importam: "joao pedro da silva" acha "JOÃO PEDRO DA SILVA"). Apelido, só o primeiro nome ou nome de outra pessoa (um
responsável, por exemplo) seguem como foram escritos: a tela deve pedir
para não escrever dados pessoais na pergunta.

## Respostas e erros

`ia/situacao.php` (`{}`):
`{ disponivel, motivo, mensagem, perguntas_restantes_hoje, limite_diario,
pode_gerenciar, sugestoes[], conversa_guardada, dias_da_conversa }`, com
`motivo` `null`, `ia_desligada`, `recurso_do_plano_pro` ou `limite_diario`.

`ia/perguntar.php` (`{ pergunta, periodo?: {inicio, fim}, id_turma? }`):
`{ resposta, periodo, periodo_anterior, id_turma, turma,
perguntas_restantes_hoje, aviso, id_conversa }` (`id_conversa` `null`
quando a conversa não foi guardada).

`ia/conversa.php` (`{}`): `{ itens: [{ id, pergunta, resposta, periodo,
id_turma, turma, criado_em, expira_em }], guardada, dias }`, da mais
antiga para a mais nova (até 200). `ia/limparConversa.php` (`{}`):
`{ apagadas }`. Os dois valem em qualquer plano, também com a escola
bloqueada: quem perguntou sempre pode ver e apagar o que guardou.

| HTTP | `dados.codigo` | Quando |
| --- | --- | --- |
| 422 | (`campo`: `pergunta`, `periodo` ou `id_turma`) | pergunta com menos de 3 ou mais de 500 caracteres; período inválido, invertido ou com mais de 366 dias |
| 404 | | turma que não é da escola |
| 403 | `recurso_do_plano_pro` (`recurso: assistente_ia`) | cobrança ligada e a escola fora do Pro |
| 429 | `limite_diario_ia` | a escola já fez `IA_LIMITE_DIARIO` perguntas hoje |
| 503 | `ia_indisponivel` (`motivo`: `ia_desligada`, `provedor` ou `limite_do_provedor`) | IA desligada ou sem configuração; o provedor falhou ou demorou mais de 30 s; a cota gratuita do dia acabou ou todas as escolas juntas já fizeram `IA_LIMITE_DIARIO_TOTAL` perguntas |

Pergunta recusada ou que o provedor não respondeu **não conta** no limite
do dia (volta para o dia em que foi reservada, mesmo que a resposta passe
da meia-noite).

## Variáveis de ambiente

| Variável | Padrão | Para quê |
| --- | --- | --- |
| `IA_ATIVA` | desligada | `1` liga o assistente. Desligada, ninguém pergunta (503 `ia_indisponivel`). |
| `CLOUDFLARE_ACCOUNT_ID` | | O Account ID da conta da Cloudflare. |
| `CLOUDFLARE_AI_TOKEN` | | Token de API só com a permissão Workers AI. **Só no painel do Render, nunca em arquivo.** |
| `IA_MODELO` | `@cf/meta/llama-3.3-70b-instruct-fp8-fast` | Modelo do Workers AI (formato `@cf/autor/modelo`). |
| `IA_LIMITE_DIARIO` | `15` | Perguntas por escola por dia (máximo 1000). |
| `IA_LIMITE_DIARIO_TOTAL` | `40` | Perguntas por dia somando todas as escolas (máximo 1000): a cota gratuita do provedor é uma só. |
| `IA_API_URL` | `https://api.cloudflare.com/client/v4` | Só os testes mudam (apontam para `tests/mock_provedores.php`). |

## Como ligar (sem custo)

1. Crie uma conta gratuita em <https://dash.cloudflare.com/sign-up> (não
   precisa de cartão nem de domínio).
2. No painel, vá em **AI › Workers AI** e clique em **Use REST API**.
3. Clique em **Create a Workers AI API Token**, confira (o modelo já vem
   só com as permissões do Workers AI), **Create API Token** e **Copy API
   Token**. Se preferir criar à mão em *My Profile › API Tokens › Create
   Custom Token*, dê só *Account › Workers AI › Read* e *Edit*, e nada
   mais.
4. Na mesma tela, copie o **Account ID**.
5. No Render, no serviço da API, em **Environment**, crie
   `CLOUDFLARE_ACCOUNT_ID`, `CLOUDFLARE_AI_TOKEN` e `IA_ATIVA=1` e salve
   (o serviço reinicia). **Não cole o token em nenhum arquivo do
   repositório, no chat nem em print.**
6. Entre no site com uma conta de escola no Pro (ou com a cobrança
   desligada) e faça uma pergunta. Se der 503, veja o log do Render: a
   linha "Assistente IA: falha no provedor (HTTP 401...)" é token errado
   ou sem a permissão.

Para trocar o token: crie outro, troque no Render e apague o antigo na
Cloudflare.

## Custo e limites gratuitos

O Workers AI dá **10.000 "neurons" por dia de graça** (renova às 00:00
UTC, 21:00 em Brasília), no plano gratuito da Cloudflare. Sem cartão
cadastrado e no plano Workers Free, **não há cobrança**: passou da cota, o
provedor recusa e o assistente responde 503 (`limite_do_provedor`) até o
dia seguinte.

Conta aproximada com o modelo padrão (preços da Cloudflare em
dezembro de 2026): uma pergunta típica usa uns 3.000 a 5.000 tokens de
entrada e até 700 de saída, perto de 100 a 250 neurons. Isso dá algo
como **40 a 100 perguntas por dia no total**, somando todas as escolas.
Por isso há dois limites: `IA_LIMITE_DIARIO_TOTAL` (padrão 40, o piso
dessa conta) para todas as escolas juntas, e `IA_LIMITE_DIARIO` (padrão
15) por escola, para uma escola só não gastar a cota de todas. Passou do
total, a pergunta é recusada antes de ir ao provedor (503
`limite_do_provedor`, sem gastar o limite da escola). Com muitas escolas,
mude para um modelo mais leve e suba o total. O uso aparece em
**AI › Workers AI** no painel da Cloudflare.

## Trocar de modelo

Basta mudar `IA_MODELO` no Render (ex.: `@cf/meta/llama-3.1-8b-instruct-fp8-fast`,
bem mais barato e mais fraco, ou outro da lista em
<https://developers.cloudflare.com/workers-ai/models/>). Prefira modelos
marcados como "Zero data retention", que respondam bem em português e que
não exijam o plano pago (alguns exigem). Confira umas perguntas depois de
trocar.

## "Treinar a nossa própria IA" depois

Não é preciso agora: o modelo já recebe os números certos a cada pergunta
e não precisa "aprender" a escola. Se um dia valer a pena ajustar o jeito
de responder (tom, formato, termos da escola), o caminho é um
**ajuste fino (LoRA) no próprio Workers AI**, que aceita adaptadores LoRA
em alguns modelos, treinado com **exemplos anonimizados** (perguntas e
respostas boas, sem nome nem dado de aluno) escritos ou revisados pela
equipe. Nunca treinar com dados reais de alunos.
