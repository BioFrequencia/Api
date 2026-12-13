-- Migração 023: app BioFrequência Família (só leitura, para os
-- responsáveis). Ver docs/APP-FAMILIA.md.
--
-- O responsável entra com o CPF e um código de 6 números mandado ao
-- e-mail que a escola cadastrou (tb_responsavel.email_responsavel). Sem
-- senha. Nada aqui guarda o código nem o IP em texto:
--   - tb_codigo_familia: os códigos pedidos, pelo HMAC do CPF, um para
--     cada e-mail (HMAC do e-mail); do código, só o HMAC. Vale 10 minutos,
--     aceita 5 tentativas e é usado uma vez;
--   - tb_pedido_codigo_familia: cada pedido de código (exista o CPF ou não),
--     para a espera entre pedidos e os limites por CPF e por rede;
--   - tb_sessao_familia: cada login do app, preso ao CPF e ao e-mail que
--     recebeu o código. O token leva só o id da sessão; encerrada a
--     sessão, o token deixa de valer na hora.
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação. Só
-- acrescenta: nada existente muda. Para desfazer:
--   DROP TABLE IF EXISTS tb_sessao_familia;
--   DROP TABLE IF EXISTS tb_pedido_codigo_familia;
--   DROP TABLE IF EXISTS tb_codigo_familia;
--   DROP INDEX IF EXISTS ix_responsavel_cpf_digitos;
--   DELETE FROM tb_migracao WHERE numero = 23;

CREATE TABLE IF NOT EXISTS tb_codigo_familia (
    id_codigo    BIGSERIAL PRIMARY KEY,
    chave_cpf    CHAR(64) NOT NULL,
    -- O e-mail que recebeu este código: só ele entra com o código.
    chave_email  CHAR(64) NOT NULL,
    codigo_hash  CHAR(64) NOT NULL,
    tentativas   SMALLINT NOT NULL DEFAULT 0,
    criado_em    TIMESTAMP NOT NULL DEFAULT NOW(),
    expira_em    TIMESTAMP NOT NULL,
    usado_em     TIMESTAMP
);

CREATE INDEX IF NOT EXISTS ix_codigo_familia_cpf ON tb_codigo_familia (chave_cpf, criado_em);

CREATE TABLE IF NOT EXISTS tb_pedido_codigo_familia (
    id_pedido    BIGSERIAL PRIMARY KEY,
    chave_cpf    CHAR(64) NOT NULL,
    chave_rede   CHAR(64) NOT NULL,
    criado_em    TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS ix_pedido_familia_cpf ON tb_pedido_codigo_familia (chave_cpf, criado_em);
CREATE INDEX IF NOT EXISTS ix_pedido_familia_rede ON tb_pedido_codigo_familia (chave_rede, criado_em);

CREATE TABLE IF NOT EXISTS tb_sessao_familia (
    id_sessao        CHAR(32) PRIMARY KEY,
    -- O CPF (só dígitos) identifica a pessoa em todas as escolas: cada
    -- escola tem o próprio cadastro dela (migração 018).
    cpf_responsavel  VARCHAR(11) NOT NULL,
    -- HMAC do e-mail que recebeu o código: a sessão vale só para os
    -- cadastros com o CPF e esse e-mail (um e-mail errado numa escola não
    -- abre as outras), conferido a cada requisição.
    chave_email      CHAR(64) NOT NULL,
    dispositivo      VARCHAR(120),
    lembrar          BOOLEAN NOT NULL DEFAULT FALSE,
    criado_em        TIMESTAMP NOT NULL DEFAULT NOW(),
    ultimo_acesso    TIMESTAMP NOT NULL DEFAULT NOW(),
    expira_em        TIMESTAMP NOT NULL,
    encerrada_em     TIMESTAMP
);

CREATE INDEX IF NOT EXISTS ix_sessao_familia_cpf ON tb_sessao_familia (cpf_responsavel);

-- O app procura o responsável pelo CPF em todas as escolas. A API grava só
-- os dígitos, mas cadastros antigos podem ter a pontuação.
CREATE INDEX IF NOT EXISTS ix_responsavel_cpf_digitos
    ON tb_responsavel ((regexp_replace(COALESCE(cpf_responsavel, ''), '[^0-9]', '', 'g')));

-- Como as outras tabelas: RLS ligado e sem política (só a API acessa).
ALTER TABLE tb_codigo_familia ENABLE ROW LEVEL SECURITY;
ALTER TABLE tb_pedido_codigo_familia ENABLE ROW LEVEL SECURITY;
ALTER TABLE tb_sessao_familia ENABLE ROW LEVEL SECURITY;
