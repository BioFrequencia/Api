-- Migração 027: a conversa com o Assistente BioFrequência, por 30 dias.
--
-- Cada pergunta respondida fica guardada para quem perguntou, só na escola
-- em que perguntou (as consultas da API filtram sempre por id_escola e
-- id_coordenacao). A pergunta e a resposta ficam cifradas (AES-256-GCM,
-- chave derivada de BIOMETRIA_CHAVE, que não fica no banco): a resposta
-- traz nomes de alunos. Depois de 30 dias (expira_em) a linha é apagada
-- de verdade; "Limpar a conversa" apaga na hora. Nada daqui vai à IA.
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação. Só
-- acrescenta: nada existente muda. Para desfazer:
--   DROP TABLE IF EXISTS tb_conversa_assistente_ia;
--   DELETE FROM tb_migracao WHERE numero = 27;

CREATE TABLE IF NOT EXISTS tb_conversa_assistente_ia (
    id_conversa      BIGSERIAL PRIMARY KEY,
    id_escola        INT NOT NULL REFERENCES tb_escola(id_escola) ON DELETE CASCADE,
    id_coordenacao   INT NOT NULL REFERENCES tb_coordenacao(id_coordenacao) ON DELETE CASCADE,
    pergunta_cifrada TEXT NOT NULL,
    resposta_cifrada TEXT NOT NULL,
    periodo_inicio   DATE NOT NULL,
    periodo_fim      DATE NOT NULL,
    id_turma         INT,
    criado_em        TIMESTAMP NOT NULL DEFAULT NOW(),
    expira_em        TIMESTAMP NOT NULL DEFAULT NOW() + INTERVAL '30 days'
);

CREATE INDEX IF NOT EXISTS ix_conversa_ia_conta ON tb_conversa_assistente_ia (id_escola, id_coordenacao, criado_em DESC);
CREATE INDEX IF NOT EXISTS ix_conversa_ia_expira ON tb_conversa_assistente_ia (expira_em);

-- Como as outras tabelas: RLS ligado e sem política (só a API acessa).
ALTER TABLE tb_conversa_assistente_ia ENABLE ROW LEVEL SECURITY;
