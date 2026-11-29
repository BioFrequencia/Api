-- Migração 017: contatos comerciais do site público.
--
-- A página pública do site (sem login) tem o formulário "Fale com a
-- equipe": escolas, secretarias e quem mais quiser conhecer o
-- BioFrequência deixam a mensagem aqui (publico/contato.php). A equipe do
-- sistema (ADMIN_EMAILS) lê em Administração > Contatos
-- (admin/contatos.php) e marca como lida (admin/marcarContatoLido.php).
-- Nenhuma escola enxerga esta tabela.
--
-- LGPD:
--   - só entra mensagem com o consentimento marcado no formulário (o
--     endpoint recusa sem ele); os dados servem só para responder ao
--     contato;
--   - o IP de quem enviou NUNCA é gravado: ip_hash é o HMAC-SHA256 do IP
--     com uma chave derivada da JWT_SECRET_KEY (que não está no banco).
--     Serve só para o limite de mensagens por rede; sem a chave, o hash
--     não volta a ser um IP;
--   - pedido de exclusão do titular: DELETE FROM tb_contato_comercial
--     WHERE lower(email) = lower('<e-mail da pessoa>');
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação. Só
-- acrescenta: nada existente muda. Para desfazer:
--   DROP TABLE IF EXISTS tb_contato_comercial;
--   DELETE FROM tb_migracao WHERE numero = 17;

CREATE TABLE IF NOT EXISTS tb_contato_comercial (
    id_contato  SERIAL PRIMARY KEY,
    nome        VARCHAR(120) NOT NULL,
    email       VARCHAR(150) NOT NULL,
    -- Só os dígitos, com DDD (10 ou 11).
    telefone    VARCHAR(20),
    escola      VARCHAR(150),
    cargo       VARCHAR(80),
    mensagem    VARCHAR(2000) NOT NULL,
    ip_hash     CHAR(64) NOT NULL,
    criado_em   TIMESTAMP NOT NULL DEFAULT NOW(),
    lido_em     TIMESTAMP,
    -- A conta da equipe que marcou como lida; sem ela, o contato continua.
    lido_por    INT REFERENCES tb_coordenacao(id_coordenacao) ON DELETE SET NULL
);

-- Limite por rede na última hora, limite do dia e a lista da equipe (mais novos primeiro).
CREATE INDEX IF NOT EXISTS ix_contato_comercial_ip ON tb_contato_comercial (ip_hash, criado_em);
CREATE INDEX IF NOT EXISTS ix_contato_comercial_criado ON tb_contato_comercial (criado_em);

-- Como as outras tabelas: RLS ligado e sem política (só a API acessa).
ALTER TABLE tb_contato_comercial ENABLE ROW LEVEL SECURITY;
