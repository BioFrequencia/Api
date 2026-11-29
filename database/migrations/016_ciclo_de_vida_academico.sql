-- Migração 016: ciclo de vida do aluno e da turma.
--
-- 1) Aluno que "deixou a escola" (abandono): nova situação 'abandonou',
--    ao lado de 'concluiu' e 'transferido' (migração 014). Como as outras,
--    sai das listas com o histórico guardado.
-- 2) Turma encerrada: tb_sala.situacao_sala 'ativa' | 'encerrada'. A turma
--    sem alunos ativos pode ser encerrada (some das listas do dia a dia,
--    o histórico fica) e reaberta. Nada é apagado sozinho.
-- 3) Matrículas (tb_matricula): em que turma o aluno esteve em cada ano
--    letivo, de quando a quando e como terminou (aprovado, reprovado,
--    concluiu, transferido, abandonou, remanejado). Uma matrícula aberta
--    por aluno. Os alunos que já existem ganham uma: a turma atual (quem
--    já saiu, fechada na data e com a situação da saída).
-- 4) A turma de cada registro (tb_atraso, tb_saida_antecipada,
--    tb_presenca .id_sala): o aluno muda de turma de um ano para o outro e
--    o registro antigo precisa continuar dizendo em que turma aconteceu.
--    Um gatilho preenche a coluna em todo INSERT que não a informe (a API,
--    as importações e versões antigas da API durante o deploy). Os
--    registros de antes desta migração ficam com a turma em que o aluno
--    estava quando ela rodou (não há como saber a de antes).
-- 5) tb_configuracao_escola.ano_letivo_encerrado: o último ano letivo que
--    a gestão encerrou - impede encerrar o mesmo ano duas vezes (o que
--    empurraria os alunos duas séries).
-- 6) Pedido do dono do sistema: nomes de ALUNOS em maiúsculas, com os
--    acentos (só alunos; responsáveis e equipe ficam como estão). O nome
--    original de cada aluno que muda fica em tb_backup_nome_aluno. Para
--    desfazer:
--      UPDATE tb_aluno a SET nome_aluno = b.nome_original
--      FROM tb_backup_nome_aluno b WHERE b.id_aluno = a.id_aluno;
--    A conversão no banco não depende do idioma (locale) dele: translate()
--    sobe as letras acentuadas e upper() as demais - o mesmo resultado de
--    nomeDeAlunoPadronizado() (mb_strtoupper) na API.
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação.

-- ------------------------------------------------------------------ (1)
ALTER TABLE tb_aluno DROP CONSTRAINT IF EXISTS ck_aluno_situacao;
ALTER TABLE tb_aluno ADD CONSTRAINT ck_aluno_situacao
    CHECK (situacao_aluno IN ('ativo', 'concluiu', 'transferido', 'abandonou'));

-- ------------------------------------------------------------------ (2)
ALTER TABLE tb_sala ADD COLUMN IF NOT EXISTS situacao_sala VARCHAR(10) NOT NULL DEFAULT 'ativa';
ALTER TABLE tb_sala ADD COLUMN IF NOT EXISTS encerrada_em TIMESTAMP;
ALTER TABLE tb_sala ADD COLUMN IF NOT EXISTS encerrada_por INT REFERENCES tb_coordenacao(id_coordenacao);
ALTER TABLE tb_sala DROP CONSTRAINT IF EXISTS ck_sala_situacao;
ALTER TABLE tb_sala ADD CONSTRAINT ck_sala_situacao CHECK (situacao_sala IN ('ativa', 'encerrada'));

-- ------------------------------------------------------------------ (3)
CREATE TABLE IF NOT EXISTS tb_matricula (
    id_matricula   SERIAL PRIMARY KEY,
    id_aluno       INT NOT NULL REFERENCES tb_aluno(id_aluno),
    id_sala        INT NOT NULL REFERENCES tb_sala(id_sala),
    ano_letivo     SMALLINT NOT NULL,
    inicio         DATE NOT NULL,
    fim            DATE,
    resultado      VARCHAR(12),
    registrado_por INT REFERENCES tb_coordenacao(id_coordenacao),
    criado_em      TIMESTAMP NOT NULL DEFAULT NOW(),
    CONSTRAINT ck_matricula_resultado CHECK (
        resultado IS NULL OR resultado IN ('aprovado', 'reprovado', 'concluiu', 'transferido', 'abandonou', 'remanejado')
    ),
    CONSTRAINT ck_matricula_periodo CHECK (fim IS NULL OR fim >= inicio)
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_matricula_aberta ON tb_matricula (id_aluno) WHERE fim IS NULL;
CREATE INDEX IF NOT EXISTS ix_matricula_aluno ON tb_matricula (id_aluno, inicio);
CREATE INDEX IF NOT EXISTS ix_matricula_sala ON tb_matricula (id_sala);
ALTER TABLE tb_matricula ENABLE ROW LEVEL SECURITY;

-- Datas no calendário da escola: os TIMESTAMP da API estão em UTC. O
-- aluno ativo fica no ano letivo em que está: o do calendário, ou o
-- anterior se a migração rodar em janeiro ou fevereiro (o ano ainda não
-- foi encerrado; ver anoParaEncerrar em helpers/anoLetivo.php).
INSERT INTO tb_matricula (id_aluno, id_sala, ano_letivo, inicio, fim, resultado)
SELECT a.id_aluno,
       a.id_sala,
       CASE WHEN a.situacao_aluno = 'ativo'
            THEN EXTRACT(YEAR FROM NOW() AT TIME ZONE 'America/Sao_Paulo')
                 - CASE WHEN EXTRACT(MONTH FROM NOW() AT TIME ZONE 'America/Sao_Paulo') <= 2 THEN 1 ELSE 0 END
            ELSE EXTRACT(YEAR FROM COALESCE(a.saiu_em, NOW() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC' AT TIME ZONE 'America/Sao_Paulo')
       END::smallint,
       LEAST(
           (COALESCE(a.criado_em, NOW() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC' AT TIME ZONE 'America/Sao_Paulo')::date,
           (COALESCE(a.saiu_em, NOW() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC' AT TIME ZONE 'America/Sao_Paulo')::date
       ),
       CASE WHEN a.situacao_aluno = 'ativo' THEN NULL
            ELSE (COALESCE(a.saiu_em, NOW() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC' AT TIME ZONE 'America/Sao_Paulo')::date
       END,
       CASE WHEN a.situacao_aluno = 'ativo' THEN NULL ELSE a.situacao_aluno END
FROM tb_aluno a
WHERE NOT EXISTS (SELECT 1 FROM tb_matricula m WHERE m.id_aluno = a.id_aluno);

-- ------------------------------------------------------------------ (4)
ALTER TABLE tb_atraso ADD COLUMN IF NOT EXISTS id_sala INT REFERENCES tb_sala(id_sala);
ALTER TABLE tb_saida_antecipada ADD COLUMN IF NOT EXISTS id_sala INT REFERENCES tb_sala(id_sala);
ALTER TABLE tb_presenca ADD COLUMN IF NOT EXISTS id_sala INT REFERENCES tb_sala(id_sala);

UPDATE tb_atraso t SET id_sala = a.id_sala FROM tb_aluno a WHERE a.id_aluno = t.id_aluno AND t.id_sala IS NULL;
UPDATE tb_saida_antecipada r SET id_sala = a.id_sala FROM tb_aluno a WHERE a.id_aluno = r.id_aluno AND r.id_sala IS NULL;
UPDATE tb_presenca p SET id_sala = a.id_sala FROM tb_aluno a WHERE a.id_aluno = p.id_aluno AND p.id_sala IS NULL;

CREATE INDEX IF NOT EXISTS ix_atraso_sala ON tb_atraso (id_sala);
CREATE INDEX IF NOT EXISTS ix_saida_sala ON tb_saida_antecipada (id_sala);
CREATE INDEX IF NOT EXISTS ix_presenca_sala ON tb_presenca (id_sala);

CREATE OR REPLACE FUNCTION fn_turma_do_registro() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.id_sala IS NULL THEN
        SELECT a.id_sala INTO NEW.id_sala FROM tb_aluno a WHERE a.id_aluno = NEW.id_aluno;
    END IF;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS tg_atraso_turma ON tb_atraso;
CREATE TRIGGER tg_atraso_turma BEFORE INSERT ON tb_atraso
    FOR EACH ROW EXECUTE FUNCTION fn_turma_do_registro();
DROP TRIGGER IF EXISTS tg_saida_turma ON tb_saida_antecipada;
CREATE TRIGGER tg_saida_turma BEFORE INSERT ON tb_saida_antecipada
    FOR EACH ROW EXECUTE FUNCTION fn_turma_do_registro();
DROP TRIGGER IF EXISTS tg_presenca_turma ON tb_presenca;
CREATE TRIGGER tg_presenca_turma BEFORE INSERT ON tb_presenca
    FOR EACH ROW EXECUTE FUNCTION fn_turma_do_registro();

-- ------------------------------------------------------------------ (5)
ALTER TABLE tb_configuracao_escola ADD COLUMN IF NOT EXISTS ano_letivo_encerrado SMALLINT;

-- ------------------------------------------------------------------ (6)
CREATE TABLE IF NOT EXISTS tb_backup_nome_aluno (
    id_aluno      INT PRIMARY KEY REFERENCES tb_aluno(id_aluno) ON DELETE CASCADE,
    nome_original VARCHAR(150) NOT NULL,
    copiado_em    TIMESTAMP NOT NULL DEFAULT NOW()
);
ALTER TABLE tb_backup_nome_aluno ENABLE ROW LEVEL SECURITY;

INSERT INTO tb_backup_nome_aluno (id_aluno, nome_original)
SELECT a.id_aluno, a.nome_aluno
FROM tb_aluno a
WHERE a.nome_aluno IS DISTINCT FROM upper(translate(btrim(regexp_replace(a.nome_aluno, '\s+', ' ', 'g')),
          'áàâãäåéèêëíìîïóòôõöúùûüçñýÿ', 'ÁÀÂÃÄÅÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇÑÝŸ'))
ON CONFLICT (id_aluno) DO NOTHING;

UPDATE tb_aluno a
SET nome_aluno = upper(translate(btrim(regexp_replace(a.nome_aluno, '\s+', ' ', 'g')),
        'áàâãäåéèêëíìîïóòôõöúùûüçñýÿ', 'ÁÀÂÃÄÅÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇÑÝŸ'))
WHERE a.nome_aluno IS DISTINCT FROM upper(translate(btrim(regexp_replace(a.nome_aluno, '\s+', ' ', 'g')),
        'áàâãäåéèêëíìîïóòôõöúùûüçñýÿ', 'ÁÀÂÃÄÅÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇÑÝŸ'));
