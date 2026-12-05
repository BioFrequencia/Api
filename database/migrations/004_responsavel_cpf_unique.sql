-- Recomendado, não obrigatório para a API funcionar: addResponsavel.php já
-- checa duplicidade de CPF na aplicação antes de inserir, mas isso sozinho
-- tem uma janela de corrida (duas requisições simultâneas podem passar na
-- checagem antes de qualquer uma inserir). Uma constraint UNIQUE fecha essa
-- janela de vez - mesmo padrão já usado para email_coordenacao.
--
-- O banco de produção JÁ tem uma constraint equivalente
-- (tb_responsavel_cpf_responsavel_key, ver 001_schema_base.sql); rodar
-- isto lá cria uma segunda, redundante mas inofensiva.
--
-- Se a tabela já tiver CPFs duplicados de cadastros anteriores, este
-- ALTER vai falhar - rode primeiro uma consulta para achar e consolidar
-- os duplicados manualmente:
--
--   SELECT cpf_responsavel, COUNT(*), array_agg(id_responsavel)
--   FROM tb_responsavel
--   WHERE cpf_responsavel IS NOT NULL
--   GROUP BY cpf_responsavel
--   HAVING COUNT(*) > 1;

-- Desde a migração 018 o CPF é único dentro de cada escola (o mesmo
-- responsável pode estar em duas escolas): depois dela, isto não faz nada.
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = current_schema() AND table_name = 'tb_responsavel' AND column_name = 'id_escola') THEN
        ALTER TABLE tb_responsavel ADD CONSTRAINT uq_cpf_responsavel UNIQUE (cpf_responsavel);
    END IF;
EXCEPTION WHEN duplicate_object OR duplicate_table THEN NULL; END $$;
