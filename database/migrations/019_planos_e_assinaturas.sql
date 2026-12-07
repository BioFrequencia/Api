-- Migração 019: planos das escolas (Básico e Pro) e pagamentos pelo Asaas.
--
-- O plano é da ESCOLA, nunca da conta de quem usa. O preço e o que cada
-- plano libera ficam no código (helpers/plano.php); aqui fica só em que
-- situação a escola está. Separado de tb_escola de propósito: tb_escola é
-- atualizada pela importação do catálogo da SEDUC.
--
-- Com COBRANCA_ATIVA desligada (padrão), nada disto muda o funcionamento:
-- todas as escolas continuam com o envio automático de hoje.
--
-- tb_evento_pagamento guarda cada aviso (webhook) do Asaas pelo id do
-- evento: o mesmo aviso entregue de novo não é aplicado duas vezes.
--
-- Plano e pagamento nunca apagam nem escondem dados da escola.
--
-- Aplicada pela API ao subir (database/migrar.php), numa transação. Só
-- acrescenta: nada existente muda. Para desfazer:
--   DROP TABLE IF EXISTS tb_evento_pagamento;
--   DROP TABLE IF EXISTS tb_assinatura;
--   DELETE FROM tb_migracao WHERE numero = 19;

CREATE TABLE IF NOT EXISTS tb_assinatura (
    id_escola            INT PRIMARY KEY REFERENCES tb_escola(id_escola) ON DELETE CASCADE,
    -- O plano em vigor. plano_pendente: a troca pedida, que passa a valer
    -- quando o pagamento com o valor novo for confirmado (ou, do Pro para o
    -- Básico, quando acabar o período já pago).
    plano                VARCHAR(10) NOT NULL DEFAULT 'basico',
    plano_pendente       VARCHAR(10),
    situacao             VARCHAR(25) NOT NULL DEFAULT 'sem_assinatura',
    asaas_cliente_id     VARCHAR(60),
    asaas_assinatura_id  VARCHAR(60),
    -- A cobrança em aberto mais antiga e a página do Asaas para pagá-la
    -- (Pix, boleto ou cartão, à escolha da escola).
    cobranca_atual_id    VARCHAR(60),
    link_pagamento       VARCHAR(500),
    vencimento           DATE,
    -- Até quando está pago (o vencimento da próxima mensalidade).
    pago_ate             DATE,
    em_atraso_desde      DATE,
    -- Quem paga: o CNPJ da APM da escola (ou um CPF), só dígitos.
    pagador_cpf_cnpj     VARCHAR(14),
    pagador_nome         VARCHAR(100),
    pagador_email        VARCHAR(150),
    -- Anotação da equipe do sistema (ex.: número do empenho).
    observacao           VARCHAR(300),
    -- Trava curta enquanto a escola assina/troca/cancela (clique duplo).
    processando_desde    TIMESTAMP,
    criado_em            TIMESTAMP NOT NULL DEFAULT NOW(),
    atualizado_em        TIMESTAMP NOT NULL DEFAULT NOW(),
    -- Conta que mudou por último (gestão da escola ou equipe do sistema);
    -- vazio quando foi um aviso do Asaas.
    atualizado_por       INT REFERENCES tb_coordenacao(id_coordenacao) ON DELETE SET NULL,
    CONSTRAINT ck_assinatura_plano CHECK (plano IN ('basico', 'pro')),
    CONSTRAINT ck_assinatura_plano_pendente CHECK (plano_pendente IS NULL OR plano_pendente IN ('basico', 'pro')),
    CONSTRAINT ck_assinatura_situacao CHECK (situacao IN
        ('sem_assinatura', 'aguardando_pagamento', 'ativa', 'em_atraso', 'cancelada', 'cortesia'))
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_assinatura_asaas ON tb_assinatura (asaas_assinatura_id) WHERE asaas_assinatura_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_assinatura_cliente ON tb_assinatura (asaas_cliente_id) WHERE asaas_cliente_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS tb_evento_pagamento (
    -- O id do evento no Asaas (evt_...): a mesma entrega repetida bate aqui.
    id_evento     VARCHAR(100) PRIMARY KEY,
    tipo          VARCHAR(60) NOT NULL,
    payload       JSONB NOT NULL,
    -- A escola do evento, quando foi possível saber.
    id_escola     INT REFERENCES tb_escola(id_escola) ON DELETE SET NULL,
    recebido_em   TIMESTAMP NOT NULL DEFAULT NOW(),
    processado_em TIMESTAMP,
    erro          VARCHAR(300)
);

CREATE INDEX IF NOT EXISTS ix_evento_pagamento_recebido ON tb_evento_pagamento (recebido_em);

-- Como as outras tabelas: RLS ligado e sem política (só a API acessa).
ALTER TABLE tb_assinatura ENABLE ROW LEVEL SECURITY;
ALTER TABLE tb_evento_pagamento ENABLE ROW LEVEL SECURITY;
