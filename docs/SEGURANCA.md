# Segurança e checklist jurídico

Revisão feita em 14/12/2026 sobre a API (este repositório) e o site (BioFrequenciaSite).
Status: **ok** (já atendido), **corrigido agora** (ajustado na branch `feat/security-hardening`),
**pendente - decisão do dono** (depende de contratação, configuração de painel ou decisão de negócio).

## 1. Segurança

| # | Item | Status | Evidência |
|---|------|--------|-----------|
| 1 | HTTPS | ok | Render e Vercel só servem HTTPS; `next.config.ts` avisa no build se `NEXT_PUBLIC_API_URL` for `http://`. HSTS adicionado no site (corrigido agora). |
| 2 | Senhas com hash | ok | `helpers/senha.php` usa `password_hash`/`password_verify`; nunca há senha em texto no banco. |
| 3 | MFA | pendente - decisão do dono | Não existe 2FA para a equipe. Proposta: TOTP opcional (RFC 6238) com segredo cifrado por `helpers/criptografia.php` e códigos de recuperação com hash. |
| 4 | Rate limit | ok | `helpers/tentativas.php` (login por e-mail e por rede, janela de 15 min); código do app da família e IA com limite próprio. |
| 5 | Validação de inputs | ok | `helpers/validacao.php` e `helpers/validacaoResponsavel.php` em todos os endpoints de escrita. |
| 6 | Sanitização | ok | API devolve só JSON (`helpers/resposta.php`); o site renderiza com React (escapa por padrão) e não usa `dangerouslySetInnerHTML` com dado do usuário. |
| 7 | SQL injection | ok | Todo acesso ao banco via PDO com parâmetros (`database/conexao.php`). |
| 8 | Migrations | ok | `database/migrations/` (001 a 028) aplicadas por `database/migrar.php`, versionadas em `helpers/migracoes.php`. |
| 9 | Rollback | ok | Código: "Rollback" do deploy anterior no Render (API) e "Promote" de deploy antigo na Vercel (site). Banco: migrations são aditivas; rollback de dados pelo backup do Supabase (item 15). |
| 10 | Controle de acesso | ok | `helpers/acesso.php` + `helpers/sessao.php`: toda rota confere sessão e escola do usuário; perfis em `helpers/perfil.php` / `helpers/equipe.php`. |
| 11 | Expiração de sessão | ok | `tb_sessao.expira_em` conferido a cada requisição (`helpers/sessao.php`); troca de senha encerra as outras sessões (`conta/alterarSenha.php`). |
| 12 | Secrets | ok | Só em variáveis de ambiente do Render/Vercel (`render.yaml` sem valores); nada versionado. Rotacionar se alguém da equipe sair. |
| 13 | CORS | ok | `helpers/cors.php`: lista `CORS_ORIGENS`, sem curinga em produção, com `Vary: Origin`. |
| 14 | Logs | corrigido agora | `error_log` só grava IDs e motivos técnicos, sem nome, e-mail, CPF ou telefone; `helpers/logAcessoDado.php` registra quem acessou dado pessoal. |
| 15 | Backups (Supabase) | pendente - decisão do dono | Plano Free do Supabase não tem backup diário restaurável pelo painel. Recomendado: plano Pro (backup diário, 7 dias) ou `pg_dump` semanal automatizado guardado fora do Supabase. |
| 16 | Criptografia | ok | Biometria (digital e facial) cifrada com AES-256-GCM em `helpers/criptografia.php`; banco com TLS (`DB_SSLMODE`, corrigido agora) e disco cifrado no Supabase. |
| 17 | Dependências | ok / rotina | `composer.lock` e `package-lock.json` versionados; rodar `npm audit` e `composer audit` mensalmente e ativar Dependabot no GitHub (decisão do dono). |
| 18 | Menor privilégio | pendente - decisão do dono | A API usa o usuário `postgres` do Supabase. Recomendado: criar um papel só com `SELECT/INSERT/UPDATE/DELETE` nas tabelas `tb_*` para a API e deixar o `postgres` só para migrations. |
| 19 | Monitoramento | pendente - decisão do dono | Existe `health.php`; falta um monitor externo (ex.: UptimeRobot gratuito a cada 5 min) avisando no e-mail do dono. |
| 20 | Plano de recuperação | ok | Passos abaixo. |

### Plano de recuperação (item 20)

1. **Site fora do ar**: Vercel > projeto > Deployments > último deploy que funcionava > "Promote to Production".
2. **API fora do ar**: Render > serviço da API > Events > deploy anterior > "Rollback". Conferir `GET /health.php`.
3. **Banco inacessível**: status em status.supabase.com; se o projeto estiver pausado, "Restore" no painel. Confirmar `DB_HOST`/`DB_PORT`/`DB_SSLMODE` no Render.
4. **Dados apagados ou corrompidos**: Supabase > Database > Backups > restaurar o ponto mais recente antes do incidente (ou `psql < backup.sql` do `pg_dump` externo). Depois rodar `php database/migrar.php`.
5. **Vazamento de segredo**: trocar a chave no provedor (Asaas, Resend, WhatsApp, IA), atualizar no Render/Vercel e redeployar. Se for `CHAVE_CRIPTOGRAFIA`, NÃO trocar sem recifrar a biometria (os dados antigos deixam de abrir).
6. **Invasão de conta**: encerrar sessões (`UPDATE tb_sessao SET encerrada_em = NOW() WHERE id_coordenacao = ?`), forçar troca de senha.
7. **Incidente com dado pessoal**: avaliar em até 2 dias úteis; comunicar a ANPD e as escolas afetadas (LGPD art. 48) - ver `docs/LGPD.md`.

## 2. Jurídico e conformidade

| Item | Status | Evidência |
|------|--------|-----------|
| Política de privacidade | ok | Site `app/politica-de-privacidade`; versão aceita gravada (`helpers/documentosLegais.php`, migração 028). |
| Termos de uso | ok | Site `app/termos-de-uso`; aceite no cadastro. |
| Política de cookies | ok (não se aplica) | O site não usa cookies de rastreamento; guarda só login e tema no `localStorage` (`lib/api.ts`, `lib/tema.ts`), estritamente necessários. Mencionar isso na política de privacidade. |
| Aviso de cookies | ok (não se aplica) | Sem cookies não essenciais, não há banner obrigatório. Se entrar analytics, criar o aviso antes. |
| Reembolso | pendente - decisão do dono | Assinatura via Asaas; definir por escrito nos termos: cancelamento a qualquer momento, sem reembolso proporcional ou com, e o direito de arrependimento de 7 dias (CDC art. 49) para contratação online. |
| Consentimento nos formulários | ok | Cadastro exige aceite dos termos; biometria exige consentimento do responsável (`helpers/consentimentoBiometria.php`). |
| Minimização de dados | ok | Só os dados necessários para frequência e aviso; direitos do titular em `lgpd/` e `docs/LGPD.md`. |
| Analytics | ok | Nenhum analytics de terceiros no site. |
| Embeds de terceiros (VLibras) | ok | Script oficial do governo (`vlibras.gov.br`), sem coleta de dados pessoais; citar na política de privacidade. |
| Acessibilidade | ok | VLibras, rótulos `<label htmlFor>` nos formulários, tema claro/escuro. |
| Texto alternativo (alt) | ok | Imagens do site com `alt`; revisar a cada imagem nova. |
| Contraste | ok | Paleta do tema com contraste AA; revisar com o Lighthouse a cada mudança de cor. |
| Navegação por teclado | ok | Componentes nativos (`button`, `a`, `input`), foco visível. |
| Botões claros | ok | Textos de ação explícitos ("Assinar", "Cancelar assinatura"). |
| Sem avaliação falsa | ok | O site não publica depoimentos nem notas; só usar depoimentos reais com autorização por escrito. |
| Dados da empresa | pendente - decisão do dono | Colocar no rodapé e nos termos: razão social, CNPJ, endereço e e-mail de contato (Decreto 7.962/2013, comércio eletrônico). |
| Direito das imagens | pendente - decisão do dono | Confirmar licença das imagens/ícones usados; nunca usar foto de aluno real sem autorização dos responsáveis. |
| LGPD | ok | Bases legais, encarregado e direitos em `docs/LGPD.md`; acordo de tratamento com a escola em `app/acordo-tratamento-dados`. |
| ECA | ok | Dado de criança tratado no melhor interesse (LGPD art. 14), biometria só com consentimento de um responsável. |
| CDC | pendente - decisão do dono | Ver "Reembolso" e "Dados da empresa". |
| Outros riscos | pendente - decisão do dono | Contratar seguro de responsabilidade civil/cyber quando houver várias escolas; revisar contratos com advogado antes de vender para rede pública (licitação). |
