-- Migração 024: registros feitos sem internet pelo software desktop.
--
-- O desktop guarda no computador as entradas atrasadas, saídas antecipadas
-- e presenças lançadas sem internet e as envia quando a conexão volta, cada
-- uma com um identificador próprio (id_local, um UUID criado no desktop).
-- Esta tabela liga o id_local ao registro gravado: um reenvio do mesmo
-- id_local (a resposta se perdeu, o desktop tentou de novo) devolve o
-- registro que já existe, sem gravar outro nem avisar a família de novo
-- (helpers/registroOffline.php).
--
-- momento_original é o horário do registro (UTC, como as outras colunas);
-- recebido_em, quando a API o recebeu. pos_processado_em fica NULL até os
-- avisos (e, na presença, a entrada atrasada) saírem depois de gravar: o
-- reenvio de um registro cuja primeira requisição morreu no meio refaz essa
-- etapa, se ela começou (pos_iniciado_em) há mais de 2 minutos.
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação. Só
-- acrescenta: nada existente muda. Para desfazer:
--   DROP TABLE IF EXISTS tb_registro_offline;
--   DELETE FROM tb_migracao WHERE numero = 24;

CREATE TABLE IF NOT EXISTS tb_registro_offline (
    id_escola        INT NOT NULL REFERENCES tb_escola(id_escola) ON DELETE CASCADE,
    id_local         UUID NOT NULL,
    tipo             VARCHAR(10) NOT NULL,
    id_registro      INT NOT NULL,
    id_coordenacao   INT NOT NULL,
    momento_original TIMESTAMP NOT NULL,
    recebido_em      TIMESTAMP NOT NULL DEFAULT NOW(),
    pos_iniciado_em  TIMESTAMP NOT NULL DEFAULT NOW(),
    pos_processado_em TIMESTAMP,
    PRIMARY KEY (id_escola, id_local),
    CONSTRAINT ck_registro_offline_tipo CHECK (tipo IN ('atraso', 'saida', 'presenca'))
);

-- Como as outras tabelas: RLS ligado e sem política (só a API acessa).
ALTER TABLE tb_registro_offline ENABLE ROW LEVEL SECURITY;
