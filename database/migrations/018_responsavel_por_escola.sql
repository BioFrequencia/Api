-- Migração 018: cada escola com o próprio cadastro de responsável.
--
-- Antes o CPF, o telefone e o e-mail do responsável eram únicos no banco
-- inteiro: o pai com um filho na escola A e outro na escola B não podia
-- ser cadastrado na B, nem com o mesmo telefone ou e-mail. Agora cada
-- escola tem a própria linha em tb_responsavel (tb_responsavel.id_escola),
-- e a unicidade vale dentro da escola. Uma escola nunca vê, recebe nem
-- altera o cadastro feito por outra (LGPD).
--
-- 1) tb_responsavel ganha id_escola: a escola dos alunos vinculados
--    (tb_aluno_responsavel), de preferência a do aluno de id_aluno; sem
--    vínculo, a do aluno de id_aluno; sem os dois, a dos alunos das
--    mensagens enviadas a ele.
-- 2) Responsável vinculado a alunos de mais de uma escola, ou com
--    mensagens a alunos de outra escola (o cadastro sem vínculo era
--    reaproveitado por qualquer escola): a linha original fica com a escola
--    do passo 1 e cada outra escola ganha uma cópia, para onde vão os
--    vínculos e as mensagens dos alunos dela. Assim o histórico de uma
--    escola nunca mostra o cadastro que passou a ser de outra.
-- 3) A linha que não tem como saber a escola (sem vínculo, sem aluno e
--    sem mensagem) não é vista por escola nenhuma: é apagada (nada a
--    referencia). A que ficou sem vínculo perde o telefone e o e-mail,
--    como no removerVinculo.php: não aparece em tela nenhuma e não pode
--    impedir o cadastro de outra pessoa com o mesmo contato na escola.
-- 4) Saem as restrições únicas do banco inteiro (os nomes de produção e o
--    uq_cpf_responsavel da migração 004) e entram as por escola. O e-mail
--    é comparado em minúsculas, como a API grava.
-- 5) Um gatilho preenche id_escola pelo aluno de id_aluno em todo INSERT
--    que não a informe: a versão anterior da API, durante o deploy.
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação.
-- Rodar de novo não muda nada.

ALTER TABLE tb_responsavel ADD COLUMN IF NOT EXISTS id_escola INT REFERENCES tb_escola(id_escola);

-- ------------------------------------------------------------------ (4a)
-- Antes da cópia do passo 2, que repete CPF, telefone e e-mail.
ALTER TABLE tb_responsavel DROP CONSTRAINT IF EXISTS tb_responsavel_cpf_responsavel_key;
ALTER TABLE tb_responsavel DROP CONSTRAINT IF EXISTS tb_responsavel_telefone_responsavel_key;
ALTER TABLE tb_responsavel DROP CONSTRAINT IF EXISTS tb_responsavel_email_responsavel_key;
ALTER TABLE tb_responsavel DROP CONSTRAINT IF EXISTS uq_cpf_responsavel;
-- Os mesmos nomes criados como índice, e não como restrição.
DROP INDEX IF EXISTS tb_responsavel_cpf_responsavel_key;
DROP INDEX IF EXISTS tb_responsavel_telefone_responsavel_key;
DROP INDEX IF EXISTS tb_responsavel_email_responsavel_key;
DROP INDEX IF EXISTS uq_cpf_responsavel;

-- ------------------------------------------------------------------ (1)
UPDATE tb_responsavel r SET id_escola = COALESCE(
    (SELECT s.id_escola
       FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala
      WHERE a.id_aluno = r.id_aluno
        AND EXISTS (SELECT 1 FROM tb_aluno_responsavel ar
                      JOIN tb_aluno a2 ON a2.id_aluno = ar.id_aluno
                      JOIN tb_sala s2 ON s2.id_sala = a2.id_sala
                     WHERE ar.id_responsavel = r.id_responsavel AND s2.id_escola = s.id_escola)),
    (SELECT MIN(s.id_escola)
       FROM tb_aluno_responsavel ar
       JOIN tb_aluno a ON a.id_aluno = ar.id_aluno
       JOIN tb_sala s ON s.id_sala = a.id_sala
      WHERE ar.id_responsavel = r.id_responsavel),
    (SELECT s.id_escola FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala WHERE a.id_aluno = r.id_aluno),
    (SELECT MIN(s.id_escola)
       FROM tb_notificacao n
       JOIN tb_aluno a ON a.id_aluno = n.id_aluno
       JOIN tb_sala s ON s.id_sala = a.id_sala
      WHERE n.id_responsavel = r.id_responsavel)
)
WHERE r.id_escola IS NULL;

-- ------------------------------------------------------------------ (2)
DO $$
DECLARE
    par RECORD;
    copia INT;
BEGIN
    FOR par IN
        SELECT DISTINCT l.id_responsavel, s.id_escola
          FROM (SELECT ar.id_responsavel, ar.id_aluno FROM tb_aluno_responsavel ar
                UNION
                SELECT n.id_responsavel, n.id_aluno FROM tb_notificacao n) l
          JOIN tb_aluno a ON a.id_aluno = l.id_aluno
          JOIN tb_sala s ON s.id_sala = a.id_sala
          JOIN tb_responsavel r ON r.id_responsavel = l.id_responsavel
         WHERE s.id_escola <> r.id_escola
         ORDER BY l.id_responsavel, s.id_escola
    LOOP
        INSERT INTO tb_responsavel (id_aluno, nome_responsavel, cpf_responsavel, telefone_responsavel, email_responsavel,
                                    genero_responsavel, canal_preferido, id_escola)
        SELECT COALESCE(
                 (SELECT MIN(ar.id_aluno)
                    FROM tb_aluno_responsavel ar
                    JOIN tb_aluno a ON a.id_aluno = ar.id_aluno
                    JOIN tb_sala s ON s.id_sala = a.id_sala
                   WHERE ar.id_responsavel = par.id_responsavel AND s.id_escola = par.id_escola),
                 (SELECT MIN(n.id_aluno)
                    FROM tb_notificacao n
                    JOIN tb_aluno a ON a.id_aluno = n.id_aluno
                    JOIN tb_sala s ON s.id_sala = a.id_sala
                   WHERE n.id_responsavel = par.id_responsavel AND s.id_escola = par.id_escola)),
               r.nome_responsavel, r.cpf_responsavel, r.telefone_responsavel, r.email_responsavel,
               r.genero_responsavel, r.canal_preferido, par.id_escola
          FROM tb_responsavel r
         WHERE r.id_responsavel = par.id_responsavel
        RETURNING id_responsavel INTO copia;

        UPDATE tb_aluno_responsavel ar SET id_responsavel = copia
          FROM tb_aluno a, tb_sala s
         WHERE ar.id_responsavel = par.id_responsavel
           AND a.id_aluno = ar.id_aluno AND s.id_sala = a.id_sala AND s.id_escola = par.id_escola;

        UPDATE tb_notificacao n SET id_responsavel = copia
          FROM tb_aluno a, tb_sala s
         WHERE n.id_responsavel = par.id_responsavel
           AND a.id_aluno = n.id_aluno AND s.id_sala = a.id_sala AND s.id_escola = par.id_escola;
    END LOOP;
END $$;

-- ------------------------------------------------------------------ (3)
DELETE FROM tb_responsavel WHERE id_escola IS NULL;

-- A API sempre exige o telefone de quem está vinculado; o banco não exige,
-- para o cadastro sem vínculo poder ficar sem telefone e sem e-mail.
ALTER TABLE tb_responsavel ALTER COLUMN telefone_responsavel DROP NOT NULL;
ALTER TABLE tb_responsavel ALTER COLUMN email_responsavel DROP NOT NULL;
UPDATE tb_responsavel r SET telefone_responsavel = NULL, email_responsavel = NULL
 WHERE NOT EXISTS (SELECT 1 FROM tb_aluno_responsavel ar WHERE ar.id_responsavel = r.id_responsavel)
   AND (r.telefone_responsavel IS NOT NULL OR r.email_responsavel IS NOT NULL);

ALTER TABLE tb_responsavel ALTER COLUMN id_escola SET NOT NULL;

-- ------------------------------------------------------------------ (4b)
CREATE UNIQUE INDEX IF NOT EXISTS uq_responsavel_escola_cpf ON tb_responsavel (id_escola, cpf_responsavel);
CREATE UNIQUE INDEX IF NOT EXISTS uq_responsavel_escola_telefone ON tb_responsavel (id_escola, telefone_responsavel);
CREATE UNIQUE INDEX IF NOT EXISTS uq_responsavel_escola_email ON tb_responsavel (id_escola, lower(email_responsavel));

-- ------------------------------------------------------------------ (5)
CREATE OR REPLACE FUNCTION fn_escola_do_responsavel() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.id_escola IS NULL THEN
        SELECT s.id_escola INTO NEW.id_escola
          FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala
         WHERE a.id_aluno = NEW.id_aluno;
    END IF;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS tg_responsavel_escola ON tb_responsavel;
CREATE TRIGGER tg_responsavel_escola BEFORE INSERT ON tb_responsavel
    FOR EACH ROW EXECUTE FUNCTION fn_escola_do_responsavel();
