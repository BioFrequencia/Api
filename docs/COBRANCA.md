# Planos e cobrança (Asaas)

Cada **escola** tem um plano, e **os dois são pagos**:

| Plano | Mensal | Anual | O que tem |
| --- | --- | --- | --- |
| Básico | R$ 300,00 | R$ 3.000,00 | O sistema completo pelo site e pelo tablet. Os avisos às famílias ficam prontos em Notificações e saem pelo WhatsApp e pelo e-mail do BioFrequência quando a equipe clica em "Enviar" (fica registrado quem enviou e quando). **Até 5 contas ativas** na equipe (gestão + coordenação). |
| Pro | R$ 450,00 | R$ 4.500,00 | Tudo do Básico **e** o envio automático por e-mail e WhatsApp (cada registro, alertas, resumo semanal/mensal às famílias, mensagens da coordenação), o **software desktop para Windows**, o **Assistente com IA para relatórios** (`docs/IA.md`) e **até 15 contas ativas**. |

Preços, textos, recursos e limites ficam em `PLANOS` (`helpers/plano.php`);
`assinatura/situacao.php` devolve em `planos[]`: `preco_mensal`,
`preco_anual`, `preco_texto`, `preco_anual_texto`, `limite_contas`,
`textos`, `recursos` (`envio_automatico`, `software_desktop`, `assistente_ia`). Site e
desktop montam a tela a partir daí.

O Básico nunca manda aviso automático sozinho: a decisão fica na API (`entregarMensagem` em
`helpers/avisos.php`, que confere o plano no banco de novo, e
`rodarResumoPeriodico`), não na tela.

Tudo isso só vale com **`COBRANCA_ATIVA=1`**. Desligada (o padrão), o sistema
funciona exatamente como antes: todas as escolas usam tudo, enviam sozinhas
e nada é cobrado.

## Acesso: a escola sem plano pago fica bloqueada

Com a cobrança ligada, a escola só usa o sistema com o acesso **liberado**:

| Situação | Liberado até |
| --- | --- |
| `cortesia` | sempre (até a equipe mudar) |
| `ativa` | o fim do período pago (`pago_ate`) + 7 dias de carência (sem data: sempre) |
| `aguardando_pagamento` (primeira mensalidade) | o vencimento + 7 dias |
| `em_atraso` | o fim do período pago (ou o vencimento, se nunca pagou) + 7 dias |
| `cancelada` | o fim do período já pago, sem carência |
| sem assinatura | só no período de teste (`DIAS_DE_TESTE`) |

**Período de teste:** `DIAS_DE_TESTE` dias (padrão 0: sem teste), contados do
dia da primeira conta aprovada da escola (ou, sem nenhuma aprovada, da
primeira criada). No teste a escola usa tudo do Básico. Assinar durante o
teste não o encurta.

Fora disso a escola fica **bloqueada**: entrar continua funcionando, mas
todo endpoint com dados da escola (site, desktop, app do tablet e o celular
do aluno) responde **403** com:

```json
{ "sucesso": false,
  "mensagem": "O acesso da escola ao BioFrequência está bloqueado porque ... Nenhum dado foi apagado.",
  "dados": { "codigo": "assinatura_necessaria", "acesso": "bloqueado",
             "motivo_acesso": "sem_assinatura | teste_encerrado | pagamento_em_atraso | assinatura_cancelada",
             "pode_gerenciar": true } }
```

A mensagem da gestão (`pode_gerenciar: true`) manda escolher o plano e pagar
em Escola › Plano, no site; a do resto da equipe manda pedir à gestão.
Nenhum dado é apagado: pagando, tudo volta como estava.

O bloqueio fica num ponto só, `autenticar()` (`helpers/acesso.php`): todo
endpoint com login passa por ele, então um endpoint novo já nasce
bloqueado. Continuam abertos para a escola bloqueada só:

- `conta/perfil.php`, `atualizarPerfil.php`, `alterarSenha.php`, `sair.php`,
  `renovarSessao.php`, `sessoes.php`, `encerrarSessao.php`,
  `preferencias.php`, `salvarPreferencias.php`;
- `assinatura/situacao.php`, `assinar.php`, `trocarPlano.php`, `trocarCiclo.php`, `cancelar.php`;
- `suporte/abrirChamado.php`, `listarChamados.php`;
- `admin/*` (só a equipe do sistema).

Os endpoints sem login não passam pelo bloqueio: entrar
(`user/selectCoord.php`), cadastro, esqueci/redefinir a senha, confirmar o
e-mail, `pagamento/webhook.php`, o formulário do site, `health.php` e o
agendador do resumo (`notificacao/resumoPeriodico.php`, pela chave dele; a
escola bloqueada fica de fora do resumo). As contas da equipe do sistema
(`ADMIN_EMAILS`) nunca são bloqueadas.

`conta/perfil.php` (em `plano`) e `assinatura/situacao.php` dizem para onde
levar quem entrou: `acesso` (`liberado`/`bloqueado`), `motivo_acesso`,
`mensagem_acesso` (o aviso pronto, ou null), `acesso_ate` (o último dia
liberado se nada for pago; null sem data), `em_teste`, `teste_ate` (o
último dia do teste, também depois que acabou), `dias_restantes_teste`
(só no teste), `em_carencia`, `carencia_ate` e `link_pagamento`. Com a escola liberada, `motivo_acesso` é `em_dia`,
`cortesia`, `aguardando_pagamento`, `carencia`,
`cancelada_ate_fim_do_periodo`, `periodo_de_teste` ou `cobranca_desligada`.

## Como funciona

- A gestão da escola assina na tela do plano (`assinatura/assinar.php`),
  informando quem paga (o CNPJ da APM ou um CPF). A API cria no Asaas um
  cliente por escola e uma assinatura **mensal ou anual** (`ciclo`:
  `mensal` -> `MONTHLY`, `anual` -> `YEARLY`; migração 020) com forma de
  pagamento livre (a escola escolhe Pix, boleto ou cartão na página do
  Asaas) e o **split** de `ASAAS_PERCENTUAL_SOCIO` (padrão 50%) para a
  carteira do sócio. A primeira cobrança vence em 3 dias.
  Com `ASAAS_SEM_SPLIT=1` a assinatura sai sem split (a conta dona da chave
  recebe tudo) e `ASAAS_CARTEIRA_SOCIO` deixa de ser exigida. O split só vale
  para assinaturas criadas depois: ao religá-lo, as antigas continuam sem
  divisão até serem refeitas.
- O Asaas avisa cada pagamento em `pagamento/webhook.php`. O pagamento
  confirmado cobre o ciclo: até o mesmo dia do mês seguinte (mensal) ou do
  ano seguinte (anual).
- **Atraso:** tudo continua por 7 dias de carência; depois a escola fica
  bloqueada até pagar. Nenhum dado é apagado.
- **Troca de plano** (mantém o ciclo; o PUT nunca leva `split`): para o Pro,
  vale quando a cobrança com o valor novo for paga; para o Básico, o Pro
  continua até o fim do período já pago. Na **anual**, as duas direções
  ficam pendentes até a renovação (`plano_pendente`). `trocarPlano.php`
  recusa outro ciclo (409 `troca_de_ciclo`).
- **Troca entre mensal e anual** (`assinatura/trocarCiclo.php`, `{ ciclo }`):
  `PUT /subscriptions/{id}` com `cycle`, `value` (o plano no ciclo novo) e
  `updatePendingPayments`, sem `split`. Vale a partir da próxima cobrança,
  sem cobrança proporcional; o período já pago não muda. Recusada com a
  cobrança em atraso (409 `pagamento_em_atraso`).
- **Limite de contas:** aprovar ou reativar uma conta além do limite do
  plano efetivo dá 409 `limite_de_contas` (`dados.limite`, `dados.em_uso`).
  Nenhuma conta é desativada ao voltar para o Básico: só não entram novas.
  A equipe do sistema (`ADMIN_EMAILS`) não tem limite.
- **Software desktop:** o desktop manda `X-BioFrequencia-Cliente: desktop`.
  Fora do Pro, a API responde 403 `recurso_do_plano_pro` em tudo, menos
  `conta/perfil.php`, `conta/sair.php` e `assinatura/situacao.php` (o
  desktop mostra o aviso do plano). Contas de `ADMIN_EMAILS` passam.
- **Cancelamento:** a assinatura sai do Asaas; a escola usa o sistema até o
  fim do período já pago e depois fica bloqueada.
- **Cortesia:** a equipe do sistema dá o Pro sem cobrança (Administração ›
  Assinaturas, `admin/atualizarAssinatura.php`). Para registrar um pagamento
  feito fora do Asaas, use a situação "ativa" com o plano e a data paga.
- Estorno, contestação e problema no split geram um e-mail para a equipe
  (`ADMIN_EMAILS`).

## Passo a passo para ligar

1. **Contas no Asaas para os dois sócios.** Cada um abre a própria conta e
   conclui a verificação de identidade (envio de documentos e aprovação da
   conta). Sem conta aprovada, o Asaas não libera API nem saque.
2. **Carteira do sócio.** Na conta do sócio, copie o `walletId` (aparece em
   Integrações, ou pela API em `GET /v3/wallets`). Ele vai em
   `ASAAS_CARTEIRA_SOCIO`.
3. **Split na conta que recebe.** Confira com o suporte do Asaas se o split
   está habilitado na conta principal e **se a carteira do sócio precisa
   entrar numa lista de carteiras autorizadas**. Sem isso, a assinatura é
   recusada ou o split é bloqueado (a equipe recebe o alerta por e-mail).
4. **Comece pelo sandbox.** Crie as contas também em
   `https://sandbox.asaas.com` e use `ASAAS_API_URL=https://api-sandbox.asaas.com/v3`.
   Só passe para produção depois de assinar, pagar, atrasar e cancelar com
   uma escola de teste.
5. **Chave de API.** Na conta que recebe: Integrações › Chaves de API. Ela
   começa com `$aact_`. Guarde em `ASAAS_API_KEY` no Render (nunca no Git).
   Na mesma conta, cadastre o site (o domínio de `SITE_URL`) em Minha Conta ›
   Informações: é para lá que a página de pagamento volta depois de pago
   (`callback`). Sem o domínio cadastrado o Asaas recusa o `callback`, e a
   API cria a assinatura sem ele (a escola só não volta sozinha ao site).
6. **Webhook.** Gere um token aleatório de 32 caracteres ou mais e guarde em
   `ASAAS_WEBHOOK_TOKEN`. No Asaas, em Integrações › Webhooks, crie um com:
   - URL: `https://<endereço da API>/pagamento/webhook.php`;
   - token de autenticação: o mesmo valor;
   - envio sequencial, versão v3;
   - eventos de cobrança (`PAYMENT_CREATED`, `PAYMENT_UPDATED`,
     `PAYMENT_CONFIRMED`, `PAYMENT_RECEIVED`, `PAYMENT_OVERDUE`,
     `PAYMENT_DELETED`, `PAYMENT_REFUNDED`, `PAYMENT_PARTIALLY_REFUNDED`,
     `PAYMENT_CHARGEBACK_REQUESTED`, `PAYMENT_SPLIT_DIVERGENCE_BLOCK`) e de
     assinatura (`SUBSCRIPTION_DELETED`, `SUBSCRIPTION_INACTIVATED`,
     `SUBSCRIPTION_SPLIT_DISABLED`, `SUBSCRIPTION_SPLIT_DIVERGENCE_BLOCK`).
7. **Antes de ligar, cuide das escolas que já usam o sistema.** Em
   Administração › Assinaturas, dê cortesia a cada uma (ou registre a
   assinatura/pagamento delas). **Sem isso, elas ficam bloqueadas no
   momento em que a cobrança for ligada** (o período de teste conta da
   primeira conta aprovada, que nessas escolas já passou) - inclusive o
   tablet da entrada. A lista já mostra, mesmo com a cobrança desligada,
   como cada escola fica com ela ligada (`acesso`, `motivo_acesso`) e
   quantas ficariam bloqueadas (`bloqueadas_com_cobranca`): só ligue
   quando nenhuma que deve continuar usando estiver "bloqueado". Decida
   também o `DIAS_DE_TESTE` das escolas novas.
8. **Ligue** `COBRANCA_ATIVA=1` no Render. A lista da equipe
   (`admin/assinaturas.php`) diz se falta alguma variável
   (`configuracao_faltando`) e mostra os últimos avisos recebidos do Asaas.
9. Na produção, repita os passos 5 e 6 com a conta de produção e troque
   `ASAAS_API_URL` para `https://api.asaas.com/v3`.

Para desligar, basta voltar `COBRANCA_ATIVA` para vazio ou `0`: tudo volta a
ser como antes. As assinaturas continuam no Asaas; cancele-as lá se for o caso.

## A confirmar com o Asaas

Estes pontos seguem a documentação do Asaas, mas só foram testados contra o
Asaas falso dos testes (`tests/mock_provedores.php`):

- se a troca de plano (`PUT /subscriptions/{id}` com `value` e
  `updatePendingPayments`) mantém o split da assinatura sem reenviá-lo;
- se as cobranças geradas pela assinatura trazem o `externalReference`
  ("escola:<id>") — a API acha a escola pela assinatura, e só usa a
  referência quando o aviso não tem assinatura;
- como o Asaas arredonda os 50% em valores com centavos ímpares (hoje os dois
  preços são redondos).
