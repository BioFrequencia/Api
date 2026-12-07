# Planos e cobrança (Asaas)

Cada **escola** tem um plano:

| Plano | Mensalidade | Avisos às famílias |
| --- | --- | --- |
| Básico | R$ 300,00 | Manuais: link `wa.me` para o WhatsApp e link `mailto:` para o e-mail. |
| Pro | R$ 500,00 | Automáticos por e-mail e WhatsApp: aviso a cada registro, aviso por limite, resumo semanal/mensal, mensagens da coordenação e "Tentar de novo". |

Tudo isso só vale com **`COBRANCA_ATIVA=1`**. Desligada (o padrão), o sistema
funciona exatamente como antes: todas as escolas enviam sozinhas e nada é
cobrado.

## Como funciona

- A gestão da escola assina na tela do plano (`assinatura/assinar.php`),
  informando quem paga (o CNPJ da APM ou um CPF). A API cria no Asaas um
  cliente por escola e uma **assinatura mensal** com forma de pagamento livre
  (a escola escolhe Pix, boleto ou cartão na página do Asaas) e o **split**
  de `ASAAS_PERCENTUAL_SOCIO` (padrão 50%) para a carteira do sócio. A
  primeira mensalidade vence em 3 dias.
- O Asaas avisa cada pagamento em `pagamento/webhook.php`. O Pro passa a
  valer quando a mensalidade é paga e vale até o mesmo dia do mês seguinte.
- **Atraso:** o Pro continua por 7 dias de carência; depois a escola volta
  ao envio manual até pagar. Nenhum dado é apagado.
- **Troca de plano:** para o Pro, vale quando a mensalidade com o valor novo
  for paga; para o Básico, o Pro continua até o fim do período já pago.
- **Cancelamento:** a assinatura sai do Asaas; a escola continua usando o
  sistema no envio manual.
- **Cortesia:** a equipe do sistema dá o Pro sem cobrança (Administração ›
  Assinaturas, `admin/atualizarAssinatura.php`). Também serve para registrar
  um pagamento feito fora do Asaas (situação "ativa" com a data paga).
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
7. **Cortesia para as escolas que já usam o sistema**, antes de ligar: sem
   ela, essas escolas perdem o envio automático no momento em que a cobrança
   for ligada.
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
