# LGPD no BioFrequência

Papéis: a **escola é a controladora** dos dados de alunos, responsáveis e
equipe; o **BioFrequência é operador** (trata os dados em nome da escola, pelo
Acordo de Tratamento de Dados). Para os dados da própria conta da escola
(cadastro, cobrança) o BioFrequência é controlador.

## Inventário de dados

| Titular | Dados | Onde | Finalidade |
| --- | --- | --- | --- |
| Aluno (em geral menor) | nome, nascimento, gênero (opcional), turma, matrícula | `tb_aluno`, `tb_sala` | identificação e chamada |
| Aluno | presenças, atrasos, saídas, justificativas | `tb_presenca`, `tb_atraso`, ... | frequência escolar |
| Aluno | biometria facial: só vetores (embeddings) cifrados, sem foto | `tb_biometria_facial` | presença pelo tablet |
| Aluno | consentimento da biometria (eventos concedido/revogado) | `tb_evento_consentimento_biometria` | prova do consentimento do responsável |
| Responsável | nome, CPF, telefone, e-mail, parentesco, preferências de contato | `tb_responsavel` e vínculos | avisos de frequência |
| Responsável | descadastro de e-mail | `tb_descadastro_email` | respeitar o opt-out antes de cada envio |
| Equipe (coordenação/gestão) | nome, e-mail, senha (hash), sessões, preferências | `tb_coordenacao`, sessões | acesso ao painel |
| Equipe | aceites dos documentos (somente inclusão) | `tb_aceite_documento` | prova do aceite (versão, data, IP) |
| Todos | registro de acesso a dados pessoais | `tb_log_acesso_dado` | auditoria (ficha, exportação, anonimização) |
| Titulares | pedidos dos titulares (prazo de 15 dias) | `tb_pedido_titular` | registro e resposta dos pedidos |
| Escola | conversa com o assistente de IA (30 dias), sem nomes de alunos | `tb_conversa_assistente_ia` | assistente |

Operadores (suboperadores): Render (API), Vercel (site), Supabase (banco, São
Paulo), Brevo (e-mail), Meta/WhatsApp, Cloudflare AI, Asaas (cobrança), GitHub
(código), Expo (app).

## O que a API faz

- **Aceites**: `conta/aceites.php` (versões vigentes, pendências, histórico) e
  `conta/aceitar.php`. O bloqueio por aceite pendente só vale com
  `TERMOS_ATIVOS=1` (desligado por padrão, enquanto os textos são rascunho).
- **Descadastro de e-mail**: link assinado em todo e-mail aos responsáveis
  (`publico/descadastrar.php`), cabeçalho `List-Unsubscribe`, rodapé com a
  escola como controladora, o motivo do envio, a política e como pedir a
  exclusão. Conferido antes de cada envio.
- **Biometria**: consentimento e revogação como eventos (somente inclusão);
  revogar apaga os vetores. O contrato do app do tablet não mudou.
  Histórico em `biometria/historicoConsentimento.php`.
- **Direitos do titular** (só a gestão): `lgpd/exportarAluno.php`,
  `lgpd/exportarResponsavel.php` (JSON ou CSV), `lgpd/anonimizarAluno.php`,
  `lgpd/anonimizarResponsavel.php` (só por pedido explícito; mantém os números
  agregados e apaga a biometria), `lgpd/pedidos.php`,
  `lgpd/registrarPedido.php`, `lgpd/responderPedido.php`, `lgpd/logAcesso.php`.
- **Retenção**: `lgpd/retencao.php` e `lgpd/salvarRetencao.php`
  (`tb_configuracao_escola.retencao_meses`). Nada é apagado automaticamente.

## Decisões jurídicas em aberto

1. Base legal de cada finalidade (execução de contrato, obrigação legal da
   escola, legítimo interesse, consentimento) - especialmente a frequência
   escolar e os avisos aos responsáveis.
2. Biometria de menores: consentimento específico do responsável (art. 11 e
   14) e a alternativa sem biometria.
3. Prazo de retenção padrão após cancelamento ou bloqueio da escola.
4. Transferência internacional (Vercel, Brevo, Meta, Cloudflare, GitHub, Expo):
   cláusulas e mecanismo do art. 33.
5. Encarregado (DPO): nome e canal; razão social, CNPJ e endereço.
6. Foro e política de reembolso.
7. Texto final dos Termos, da Política e do Acordo de Tratamento de Dados
   (hoje rascunhos) antes de ligar `TERMOS_ATIVOS`.
