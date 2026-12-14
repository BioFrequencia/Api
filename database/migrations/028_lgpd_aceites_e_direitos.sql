-- Migração 028: LGPD - aceites dos documentos, descadastro do e-mail,
-- histórico do consentimento da biometria e pedidos dos titulares.
--
--  - tb_aceite_documento: quem da escola aceitou qual documento (termos de
--    uso, política de privacidade, acordo de tratamento de dados), em qual
--    versão, o SHA-256 do texto mostrado, quando (UTC), IP e navegador.
--    Só aceita inclusões: uma versão nova pede um aceite novo.
--  - tb_descadastro_email: e-mails (só o SHA-256 do endereço) que pediram
--    para não receber mais os avisos de uma escola pelo e-mail do
--    BioFrequência. Nada sai para eles depois disso.
--  - tb_evento_consentimento_biometria: cada consentimento concedido ou
--    revogado para a biometria de um aluno, com quem autorizou (e o
--    cadastro do responsável, quando há), como, a versão do termo e quem
--    registrou. Só aceita inclusões; tb_consentimento_biometria continua
--    sendo o estado atual (o app do tablet não muda).
--  - tb_pedido_titular: pedidos de acesso, correção, anonimização etc.
--    feitos por alunos e responsáveis, com o prazo de 15 dias.
--  - tb_configuracao_escola.retencao_meses: por quanto tempo os dados
--    ficam guardados depois do cancelamento (nada é apagado sozinho).
--  - tb_aluno.anonimizado_em / tb_responsavel.anonimizado_em, e o gênero
--    do aluno passa a ser opcional (minimização: não é usado para nada).
--  - search_path fixo nas funções dos gatilhos (aviso do Supabase).
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação. Só
-- acrescenta: nada existente é apagado. Para desfazer:
--   DROP TABLE IF EXISTS tb_aceite_documento, tb_descadastro_email,
--     tb_evento_consentimento_biometria, tb_pedido_titular;
--   DROP FUNCTION IF EXISTS fn_lgpd_somente_inclusao();
--   ALTER TABLE tb_configuracao_escola DROP COLUMN IF EXISTS retencao_meses;
--   ALTER TABLE tb_aluno DROP COLUMN IF EXISTS anonimizado_em;
--   ALTER TABLE tb_responsavel DROP COLUMN IF EXISTS anonimizado_em;
--   DELETE FROM tb_migracao WHERE numero = 28;
-- (o gênero opcional e o search_path não precisam ser desfeitos.)

CREATE TABLE IF NOT EXISTS tb_aceite_documento (
    id_aceite      BIGSERIAL PRIMARY KEY,
    id_coordenacao INT NOT NULL,
    id_escola      INT NOT NULL,
    documento      VARCHAR(40) NOT NULL,
    versao         VARCHAR(40) NOT NULL,
    hash_sha256    CHAR(64) NOT NULL,
    aceito_em      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    ip             VARCHAR(45),
    user_agent     VARCHAR(300)
);
CREATE INDEX IF NOT EXISTS ix_aceite_conta ON tb_aceite_documento (id_coordenacao, documento, aceito_em DESC);

CREATE TABLE IF NOT EXISTS tb_descadastro_email (
    id_escola  INT NOT NULL,
    email_hash CHAR(64) NOT NULL,
    origem     VARCHAR(20) NOT NULL,
    saiu_em    TIMESTAMP NOT NULL DEFAULT NOW(),
    PRIMARY KEY (id_escola, email_hash)
);

CREATE TABLE IF NOT EXISTS tb_evento_consentimento_biometria (
    id_evento        BIGSERIAL PRIMARY KEY,
    id_aluno         INT NOT NULL,
    id_escola        INT NOT NULL,
    acao             VARCHAR(10) NOT NULL CHECK (acao IN ('concedido', 'revogado')),
    nome_responsavel VARCHAR(150),
    id_responsavel   INT,
    metodo           VARCHAR(20),
    versao_termo     VARCHAR(40),
    evidencia        VARCHAR(300),
    origem           VARCHAR(20) NOT NULL DEFAULT 'escola',
    id_coordenacao   INT,
    criado_em        TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS ix_evento_consentimento_aluno ON tb_evento_consentimento_biometria (id_aluno, criado_em);

-- Os consentimentos de antes desta migração viram o primeiro evento.
INSERT INTO tb_evento_consentimento_biometria (id_aluno, id_escola, acao, nome_responsavel, metodo, origem, id_coordenacao, criado_em)
SELECT cb.id_aluno, s.id_escola, 'concedido', cb.nome_responsavel, NULL, 'anterior', cb.id_coordenacao, cb.registrado_em
FROM tb_consentimento_biometria cb
JOIN tb_aluno a ON a.id_aluno = cb.id_aluno
JOIN tb_sala s ON s.id_sala = a.id_sala
WHERE NOT EXISTS (SELECT 1 FROM tb_evento_consentimento_biometria e WHERE e.id_aluno = cb.id_aluno);

CREATE TABLE IF NOT EXISTS tb_pedido_titular (
    id_pedido        SERIAL PRIMARY KEY,
    id_escola        INT NOT NULL REFERENCES tb_escola(id_escola),
    tipo             VARCHAR(20) NOT NULL,
    titular          VARCHAR(12) NOT NULL CHECK (titular IN ('aluno', 'responsavel')),
    id_aluno         INT REFERENCES tb_aluno(id_aluno),
    id_responsavel   INT REFERENCES tb_responsavel(id_responsavel),
    solicitante      VARCHAR(150) NOT NULL,
    descricao        VARCHAR(1000),
    situacao         VARCHAR(12) NOT NULL DEFAULT 'aberto' CHECK (situacao IN ('aberto', 'concluido', 'recusado')),
    resposta         VARCHAR(1000),
    recebido_em      DATE NOT NULL,
    prazo_em         DATE NOT NULL,
    registrado_por   INT REFERENCES tb_coordenacao(id_coordenacao),
    concluido_por    INT REFERENCES tb_coordenacao(id_coordenacao),
    concluido_em     TIMESTAMP,
    criado_em        TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS ix_pedido_titular_escola ON tb_pedido_titular (id_escola, situacao, prazo_em);

ALTER TABLE tb_configuracao_escola ADD COLUMN IF NOT EXISTS retencao_meses SMALLINT NOT NULL DEFAULT 12;
DO $$ BEGIN
    ALTER TABLE tb_configuracao_escola ADD CONSTRAINT ck_config_retencao CHECK (retencao_meses BETWEEN 1 AND 120);
EXCEPTION WHEN duplicate_object THEN NULL;
END $$;

ALTER TABLE tb_aluno ADD COLUMN IF NOT EXISTS anonimizado_em TIMESTAMP;
ALTER TABLE tb_responsavel ADD COLUMN IF NOT EXISTS anonimizado_em TIMESTAMP;
ALTER TABLE tb_aluno ALTER COLUMN genero_aluno DROP NOT NULL;

CREATE OR REPLACE FUNCTION fn_lgpd_somente_inclusao() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS $$
BEGIN
    RAISE EXCEPTION '% só aceita inclusões', TG_TABLE_NAME;
END;
$$;

DROP TRIGGER IF EXISTS tg_aceite_somente_inclusao ON tb_aceite_documento;
CREATE TRIGGER tg_aceite_somente_inclusao BEFORE UPDATE OR DELETE ON tb_aceite_documento
    FOR EACH ROW EXECUTE FUNCTION fn_lgpd_somente_inclusao();
DROP TRIGGER IF EXISTS tg_evento_consentimento_somente_inclusao ON tb_evento_consentimento_biometria;
CREATE TRIGGER tg_evento_consentimento_somente_inclusao BEFORE UPDATE OR DELETE ON tb_evento_consentimento_biometria
    FOR EACH ROW EXECUTE FUNCTION fn_lgpd_somente_inclusao();

-- search_path fixo (aviso "function_search_path_mutable" do Supabase): as
-- funções só enxergam o schema das tabelas da API, não o de quem chama.
DO $$
DECLARE
    funcao TEXT;
BEGIN
    FOREACH funcao IN ARRAY ARRAY['fn_auditoria_somente_inclusao()', 'fn_turma_do_registro()',
                                  'fn_escola_do_responsavel()', 'fn_log_acesso_somente_inclusao()'] LOOP
        IF to_regprocedure(funcao) IS NOT NULL THEN
            EXECUTE format('ALTER FUNCTION %s SET search_path = %I, pg_temp', funcao, current_schema());
        END IF;
    END LOOP;
END $$;

-- Como as outras tabelas: RLS ligado e sem política (só a API acessa).
ALTER TABLE tb_aceite_documento ENABLE ROW LEVEL SECURITY;
ALTER TABLE tb_descadastro_email ENABLE ROW LEVEL SECURITY;
ALTER TABLE tb_evento_consentimento_biometria ENABLE ROW LEVEL SECURITY;
ALTER TABLE tb_pedido_titular ENABLE ROW LEVEL SECURITY;
