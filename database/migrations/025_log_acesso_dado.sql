-- Migração 025: registro de acesso a dados pessoais.
--
-- Cada vez que alguém da escola vê um dado pessoal que as telas mostram
-- mascarado (o CPF inteiro do responsável, por exemplo), fica registrado
-- quem viu, de qual escola, qual dado, de qual cadastro e quando. É
-- genérica (tipo_dado + tabela + id_registro) para outros dados sensíveis
-- usarem a mesma tabela. Só aceita inclusões: UPDATE e DELETE são recusados.
--
-- Sem chaves estrangeiras de propósito: o registro precisa sobreviver ao
-- cadastro consultado e não pode impedir nem ser apagado junto com nada.
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação. Só
-- acrescenta: nada existente muda. Para desfazer:
--   DROP TABLE IF EXISTS tb_log_acesso_dado;
--   DROP FUNCTION IF EXISTS fn_log_acesso_somente_inclusao();
--   DELETE FROM tb_migracao WHERE numero = 25;

CREATE TABLE IF NOT EXISTS tb_log_acesso_dado (
    id_log         BIGSERIAL PRIMARY KEY,
    id_escola      INT NOT NULL,
    id_coordenacao INT NOT NULL,
    tipo_dado      VARCHAR(40) NOT NULL,
    tabela         VARCHAR(60) NOT NULL,
    id_registro    INT NOT NULL,
    finalidade     VARCHAR(200),
    criado_em      TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS ix_log_acesso_escola_data ON tb_log_acesso_dado (id_escola, criado_em DESC);
CREATE INDEX IF NOT EXISTS ix_log_acesso_registro ON tb_log_acesso_dado (tabela, id_registro);

CREATE OR REPLACE FUNCTION fn_log_acesso_somente_inclusao() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'tb_log_acesso_dado só aceita inclusões';
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS tg_log_acesso_somente_inclusao ON tb_log_acesso_dado;
CREATE TRIGGER tg_log_acesso_somente_inclusao
    BEFORE UPDATE OR DELETE ON tb_log_acesso_dado
    FOR EACH ROW EXECUTE FUNCTION fn_log_acesso_somente_inclusao();

-- Como as outras tabelas: RLS ligado e sem política (só a API acessa).
ALTER TABLE tb_log_acesso_dado ENABLE ROW LEVEL SECURITY;
