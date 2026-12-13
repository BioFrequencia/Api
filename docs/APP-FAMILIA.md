# App BioFrequência Família

App dos **responsáveis**, **só para leitura**: as entradas, as entradas
atrasadas, as saídas antecipadas e os avisos dos próprios filhos. Não há
nenhum endpoint que grave dado escolar.

## Quem pode usar

A escola precisa estar **liberada** para o app, conferido **a cada
requisição** (nunca guardado na sessão):

| `COBRANCA_ATIVA` | Escola liberada quando |
| --- | --- |
| `1` | plano efetivo **Pro** e acesso **liberado** (`helpers/plano.php`) |
| desligada | `FAMILIA_ATIVA=1` (padrão: desligado, ninguém usa o app) |

Com a cobrança ligada, `FAMILIA_ATIVA` não vale. O bloqueio da escola sem
plano (`helpers/acesso.php`) não passa pelos endpoints da família: a regra
deles é a escola liberada.

## Quem é o responsável (LGPD)

O responsável é o **CPF e o e-mail que recebeu o código**. Cada escola tem
o próprio cadastro dele (`tb_responsavel.id_escola`, migração 018) e grava
ali o CPF e o e-mail sem nenhuma conferência. Por isso o login fica preso
ao e-mail: a sessão junta só os cadastros com o mesmo CPF **e o mesmo
e-mail** do código usado, e só:

- os das escolas liberadas;
- com algum aluno **ativo** vinculado a esse cadastro **na mesma escola**.

Assim, um e-mail errado (ou de outra pessoa) que uma escola cadastrou com
o CPF de alguém abre, no máximo, o que essa escola já mostra a esse
e-mail: nunca os filhos cadastrados em outras escolas.

O responsável vê só esses alunos. A mesma pessoa numa escola Pro e numa do
Básico vê só a da Pro. Vínculo removido, aluno transferido ou escola que
deixa de ser Pro somem na próxima requisição, com o mesmo token. Se
nenhum cadastro (em nenhuma escola) tem mais o CPF e o e-mail da sessão -
a escola corrigiu o e-mail, trocou o CPF ou apagou o cadastro -, a sessão
é encerrada na próxima requisição (401).

## Login (sem senha)

1. `familia/solicitarCodigo.php` `{ cpf }` → sempre 200 com
   `"Se o CPF estiver cadastrado, enviamos um código para o e-mail informado à escola."`
   e `dados: null`, exista o CPF ou não. A resposta sai antes de qualquer
   consulta que dependa do cadastro e antes do envio do e-mail (o tempo
   também não revela nada). O código só sai se algum cadastro válido
   (acima, sem o filtro do e-mail) tiver e-mail; cada e-mail diferente
   recebe um código **próprio**.
2. `familia/entrar.php` `{ cpf, codigo, lembrar? }` → `{ token, expira_em,
   nome, escolas[] }`. A sessão fica presa ao e-mail do código digitado.
   Recusa única (401): `"Código inválido ou vencido. Confira o código ou
   peça um novo."`.

Regras do código: 6 números, vale **10 minutos**, **5 tentativas** (somadas
entre os códigos do mesmo pedido), usado uma vez; pedir outro vence os
anteriores. O banco guarda só o HMAC do código, do CPF e do e-mail (chave
derivada da `JWT_SECRET_KEY`). Limites do pedido (contam todo pedido, com
ou sem cadastro): 1 por minuto e 5 por hora por CPF, 20 por hora por rede
→ 429 com `espera_segundos` e `Retry-After`; pedidos simultâneos travam a
rede e o CPF, então não furam os limites. Erros seguidos no `entrar` usam
o limitador de login (`helpers/tentativas.php`: 5 por CPF e 20 por rede em
15 minutos), com chaves só da família: os erros dos pais na rede da escola
não bloqueiam o login da equipe.

Limite conhecido: quem sabe o CPF de um responsável consegue gastar os
pedidos de código dele (5 por hora) e as tentativas (5 erros em 15
minutos) e atrasar o login dele. É o preço dos limites contra força bruta
num login só com o CPF; nada é revelado nem liberado com isso.

O e-mail sai pelo mesmo provedor dos outros e-mails do sistema
(`enviarEmail`, `helpers/provedores.php`); sem provedor configurado, o
pedido responde 503.

## Token e sessão

- JWT HS256 com `escopo: "familia"` e `aud: "biofrequencia-familia"`,
  assinado com uma chave derivada da `JWT_SECRET_KEY` só para ele
  (`Authentication/familia.php`). O `autenticar()` da equipe recusa token
  com escopo, e `autenticarFamilia()` recusa o da equipe.
- O token leva só o id da sessão (`tb_sessao_familia`); o CPF e o HMAC do
  e-mail do login ficam no banco. Sessão de 1 dia, ou 30 dias com
  `lembrar: true`.
- A cada requisição, `autenticarFamilia()` confere se algum cadastro ainda
  tem o CPF e o e-mail da sessão; se não, encerra a sessão (401).
- `familia/sair.php` encerra a sessão; qualquer sessão encerrada no banco
  deixa de valer na hora (401 `"Sessão encerrada. Entre de novo."`).

## Endpoints

Todos `POST` JSON, resposta `{ sucesso, mensagem, dados }`. Os de dados
pedem `Authorization: Bearer <token da família>` e respondem 403
`dados.codigo = "familia_indisponivel"` quando nenhuma escola dos filhos
está liberada.

| Endpoint | Corpo | `dados` |
| --- | --- | --- |
| `familia/solicitarCodigo.php` | `{ cpf }` | `null` |
| `familia/entrar.php` | `{ cpf, codigo, lembrar? }` | `{ token, expira_em, nome, escolas[] }` |
| `familia/sair.php` | `{}` | `null` |
| `familia/perfil.php` | `{}` | `{ nome, escolas: [{ id_escola, nome_escola, municipio }] }` |
| `familia/filhos.php` | `{}` | `{ filhos: [{ id_aluno, nome_aluno, turma, periodo, escola, id_escola, parentesco }] }` |
| `familia/registros.php` | `{ id_aluno, periodo?: { inicio?, fim? }, tipo?, pagina?, por_pagina? }` | `{ aluno, periodo, resumo, registros[], pagina_atual, total_paginas, total_registros }` |
| `familia/avisos.php` | `{ id_aluno?, pagina?, por_pagina? }` | `{ avisos[], pagina_atual, total_paginas, total_registros }` |

`registros`: `periodo` em AAAA-MM-DD no calendário da escola (padrão: os
últimos 30 dias; no máximo 366). `tipo`: `presenca`, `entrada_atrasada` ou
`saida_antecipada`. Cada registro: `{ tipo, id, data, hora, momento (ISO
8601 UTC), motivo, justificado, retirado_por, metodo }`. Os cancelados pela
escola não aparecem. As faltas não são registradas pelo BioFrequência.
Aluno que não é filho dos cadastros da sessão numa escola liberada (ou
inexistente): 404.

`avisos`: só os enviados de fato (`Enviado`) a um cadastro da sessão sobre um
filho ainda vinculado; a mesma mensagem por e-mail e WhatsApp aparece uma
vez, com `canais`. Cada aviso: `{ id_aviso, id_aluno, nome_aluno, escola,
assunto, mensagem, tipo_aviso, data, hora, momento, canais[] }`.

Fica de fora o que é interno da escola: quem registrou, observações,
contatos, erros de envio e qualquer dado de biometria (sem foto).

Paginação: `pagina` (padrão 1) e `por_pagina` (padrão 20, no máximo 100).

## Banco (migração 023)

- `tb_codigo_familia`: códigos pedidos, um por e-mail (HMAC do CPF, do
  e-mail e do código), tentativas, validade e uso.
- `tb_pedido_codigo_familia`: cada pedido (HMAC do CPF e da rede), para a
  espera e os limites; apagado depois de 1 dia.
- `tb_sessao_familia`: as sessões do app (CPF só dígitos, HMAC do e-mail
  do login, validade, encerramento).
- Índice `ix_responsavel_cpf_digitos` em `tb_responsavel` (busca pelo CPF
  em todas as escolas).

## Testes

- `tests/helpers_test.php`: regras puras (liberação, CPF, código, espera,
  período, paginação, e-mail) e a lista dos endpoints sem `autenticar()`.
- `tests/integracao_test.php`, seção "App BioFrequência Família": resposta
  igual para qualquer CPF, validade/tentativas/espera do código, só os
  próprios filhos, CPF em escola Pro e Básico, o mesmo CPF com e-mails
  diferentes em duas escolas Pro (cada código abre só a própria escola),
  e-mail ou CPF corrigido pela escola encerrando a sessão, erros da
  família fora do limite de rede da equipe, tokens da equipe e da família
  trocados, cobrança desligada e sessão encerrada. A API com a
  cobrança dos testes sobe com `FAMILIA_ATIVA=1` (que lá não vale); a sem
  cobrança, sem ela.
