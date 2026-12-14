-- Migração 022: uso do Assistente BioFrequência (IA para relatórios, plano Pro).
--
-- Uma linha por escola e por dia (no fuso da escola): quantas perguntas
-- foram feitas, para o limite diário (IA_LIMITE_DIARIO). Guarda SÓ
-- contagens e horários - nunca a pergunta nem a resposta, nem nada dos
-- alunos (docs/IA.md). A conversa, cifrada e por 30 dias, fica em outra
-- tabela (migração 027).
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação. Só
-- acrescenta: nada existente muda. Para desfazer:
--   DROP TABLE IF EXISTS tb_uso_assistente_ia;
--   DELETE FROM tb_migracao WHERE numero = 22;

CREATE TABLE IF NOT EXISTS tb_uso_assistente_ia (
    id_escola            INT NOT NULL REFERENCES tb_escola(id_escola) ON DELETE CASCADE,
    dia                  DATE NOT NULL,
    perguntas            INT NOT NULL DEFAULT 0,
    -- Soma do tamanho das perguntas (em caracteres), para acompanhar o uso.
    caracteres_perguntas INT NOT NULL DEFAULT 0,
    ultima_pergunta_em   TIMESTAMP NOT NULL DEFAULT NOW(),
    PRIMARY KEY (id_escola, dia),
    CONSTRAINT ck_uso_assistente_ia_perguntas CHECK (perguntas >= 0),
    CONSTRAINT ck_uso_assistente_ia_caracteres CHECK (caracteres_perguntas >= 0)
);

-- Como as outras tabelas: RLS ligado e sem política (só a API acessa).
ALTER TABLE tb_uso_assistente_ia ENABLE ROW LEVEL SECURITY;
