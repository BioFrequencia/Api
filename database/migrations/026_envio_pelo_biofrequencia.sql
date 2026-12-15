-- Migração 026: avisos às famílias pelo número e pelo e-mail do BioFrequência.
--
-- Todos os avisos aos responsáveis saem pelo número de WhatsApp e pelo
-- e-mail do BioFrequência (configurados só no servidor). No plano Básico,
-- os avisos esperam em Notificações até alguém da escola clicar "Enviar";
-- fica registrado quem enviou e quando. Os canais próprios das escolas
-- (tb_canal_envio, migração 015) deixam de ser usados, mas continuam
-- guardados: nada é apagado.
--
--  - tb_notificacao.envio_manual_por / envio_manual_em: quem da escola
--    clicou "Enviar" e quando o envio saiu;
--  - tb_notificacao.enviando_desde: trava curta enquanto o envio sai (dois
--    cliques ou duas pessoas não mandam duas vezes);
--  - tb_descadastro_whatsapp: telefones (só o SHA-256 dos dígitos) que
--    responderam SAIR ao número do BioFrequência - não recebem mais nada
--    por ele.
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação. Só
-- acrescenta: nada existente muda. Para desfazer:
--   ALTER TABLE tb_notificacao DROP COLUMN IF EXISTS envio_manual_por,
--     DROP COLUMN IF EXISTS envio_manual_em, DROP COLUMN IF EXISTS enviando_desde;
--   DROP TABLE IF EXISTS tb_descadastro_whatsapp;
--   DELETE FROM tb_migracao WHERE numero = 26;

ALTER TABLE tb_notificacao ADD COLUMN IF NOT EXISTS envio_manual_por INT REFERENCES tb_coordenacao(id_coordenacao) ON DELETE SET NULL;
ALTER TABLE tb_notificacao ADD COLUMN IF NOT EXISTS envio_manual_em TIMESTAMP;
ALTER TABLE tb_notificacao ADD COLUMN IF NOT EXISTS enviando_desde TIMESTAMP;

CREATE TABLE IF NOT EXISTS tb_descadastro_whatsapp (
    telefone_hash CHAR(64) PRIMARY KEY,
    saiu_em       TIMESTAMP NOT NULL DEFAULT NOW()
);

-- Como as outras tabelas: RLS ligado e sem política (só a API acessa).
ALTER TABLE tb_descadastro_whatsapp ENABLE ROW LEVEL SECURITY;
