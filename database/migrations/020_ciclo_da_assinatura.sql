-- Migração 020: ciclo da assinatura (mensal ou anual).
--
-- A escola escolhe o ciclo ao assinar (MONTHLY ou YEARLY no Asaas). O
-- preço de cada plano em cada ciclo fica no código (helpers/plano.php).
-- Mudar de ciclo é cancelar e assinar de novo.
--
-- Só acrescenta: as assinaturas que já existem ficam mensais. Para desfazer:
--   ALTER TABLE tb_assinatura DROP COLUMN IF EXISTS ciclo;
--   DELETE FROM tb_migracao WHERE numero = 20;

ALTER TABLE tb_assinatura ADD COLUMN IF NOT EXISTS ciclo VARCHAR(10) NOT NULL DEFAULT 'mensal';

ALTER TABLE tb_assinatura DROP CONSTRAINT IF EXISTS ck_assinatura_ciclo;
ALTER TABLE tb_assinatura ADD CONSTRAINT ck_assinatura_ciclo CHECK (ciclo IN ('mensal', 'anual'));
