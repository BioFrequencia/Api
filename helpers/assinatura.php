<?php
require_once __DIR__ . '/plano.php';
require_once __DIR__ . '/asaas.php';
require_once __DIR__ . '/provedores.php';
require_once __DIR__ . '/escola.php';
require_once __DIR__ . '/validacao.php';
require_once __DIR__ . '/validacaoResponsavel.php';

/**
 * Assinatura da escola (migração 019): o que a gestão pede (assinar, trocar
 * de plano, cancelar - assinatura/*.php), o que o Asaas avisa
 * (pagamento/webhook.php) e o que a equipe do sistema ajusta à mão
 * (admin/atualizarAssinatura.php). O que cada situação libera fica em
 * helpers/plano.php.
 *
 * Avisos do Asaas: cada evento entra em tb_evento_pagamento pelo id ANTES
 * de ser aplicado, na mesma transação que muda a assinatura. A entrega
 * repetida (o Asaas entrega "pelo menos uma vez") acha o evento já
 * processado e não muda nada.
 */

/** O que fazer com cada evento do Asaas. Os de divergência de split têm vários nomes: valem pelo fim. */
const ACOES_DO_EVENTO_ASAAS = [
    'PAYMENT_CREATED' => 'cobranca_aberta',
    'PAYMENT_UPDATED' => 'cobranca_aberta',
    'PAYMENT_CONFIRMED' => 'pago',
    'PAYMENT_RECEIVED' => 'pago',
    'PAYMENT_OVERDUE' => 'atrasado',
    'PAYMENT_DELETED' => 'cobranca_removida',
    'PAYMENT_REFUNDED' => 'estornado',
    'PAYMENT_CHARGEBACK_REQUESTED' => 'estornado',
    'PAYMENT_PARTIALLY_REFUNDED' => 'estorno_parcial',
    'SUBSCRIPTION_DELETED' => 'assinatura_encerrada',
    'SUBSCRIPTION_INACTIVATED' => 'assinatura_encerrada',
    'SUBSCRIPTION_SPLIT_DISABLED' => 'alerta_split',
];

/** Eventos que a equipe do sistema recebe por e-mail (dinheiro voltando ou split com problema). */
const ACOES_QUE_ALERTAM = ['estornado', 'estorno_parcial', 'alerta_split'];

const TEXTO_SOMENTE_GESTAO = 'Só a gestão da escola pode cuidar do plano e do pagamento. Peça a quem é gestor(a) da escola no sistema.';

/** A ação de um tipo de evento ('ignorar' para os que não mudam nada). Função pura. */
function acaoDoEventoAsaas(string $tipo): string {
    if (str_ends_with($tipo, '_SPLIT_DIVERGENCE_BLOCK')) {
        return 'alerta_split';
    }
    return ACOES_DO_EVENTO_ASAAS[$tipo] ?? 'ignorar';
}

/** A cobrança de um evento, só com o que importa (vazia em evento de assinatura). Função pura. */
function cobrancaDoEvento(array $evento): array {
    $pagamento = is_array($evento['payment'] ?? null) ? $evento['payment'] : [];
    $data = $pagamento['dueDate'] ?? null;
    return array_filter([
        'id' => is_string($pagamento['id'] ?? null) ? $pagamento['id'] : null,
        'assinatura' => is_string($pagamento['subscription'] ?? null) ? $pagamento['subscription'] : null,
        'dueDate' => is_string($data) && dataIsoValida($data) ? $data : null,
        'invoiceUrl' => is_string($pagamento['invoiceUrl'] ?? null) ? mb_substr($pagamento['invoiceUrl'], 0, 500) : null,
        'value' => is_numeric($pagamento['value'] ?? null) ? (float) $pagamento['value'] : null,
        'status' => is_string($pagamento['status'] ?? null) ? $pagamento['status'] : null,
    ], fn($valor) => $valor !== null);
}

/** O id da assinatura do Asaas a que o evento se refere (ou null). Função pura. */
function assinaturaAsaasDoEvento(array $evento): ?string {
    $id = $evento['payment']['subscription'] ?? $evento['subscription']['id'] ?? null;
    return is_string($id) && $id !== '' ? $id : null;
}

/**
 * A assinatura depois do evento (função pura): recebe e devolve os campos
 * de tb_assinatura (datas 'Y-m-d'). A cortesia é decisão da equipe do
 * sistema: nenhum aviso do Asaas a tira.
 */
function assinaturaDepoisDoEvento(array $a, string $acao, array $cobranca): array {
    $cortesia = $a['situacao'] === 'cortesia';
    $id = $cobranca['id'] ?? null;
    $vencimento = $cobranca['dueDate'] ?? null;
    $daCobrancaAtual = $id !== null && $id === ($a['cobranca_atual_id'] ?? null);
    $limparCobranca = function (array $a): array {
        $a['cobranca_atual_id'] = null;
        $a['link_pagamento'] = null;
        $a['vencimento'] = null;
        return $a;
    };

    switch ($acao) {
        case 'cobranca_aberta':
            $paga = in_array($cobranca['status'] ?? '', ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH', 'REFUNDED'], true);
            // A tela mostra a cobrança em aberto mais antiga: a vencida não dá lugar à do mês seguinte.
            if ($id !== null && $vencimento !== null && !$paga && ($daCobrancaAtual || ($a['cobranca_atual_id'] ?? null) === null
                    || ($a['vencimento'] ?? null) === null || $vencimento < $a['vencimento'])) {
                $a['cobranca_atual_id'] = $id;
                $a['link_pagamento'] = $cobranca['invoiceUrl'] ?? ($daCobrancaAtual ? $a['link_pagamento'] : null);
                $a['vencimento'] = $vencimento;
            }
            return $a;

        case 'pago':
            if ($vencimento !== null) {
                $cobre = periodoSeguinte($vencimento, $a['ciclo'] ?? 'mensal');
                $a['pago_ate'] = ($a['pago_ate'] ?? null) !== null && $a['pago_ate'] > $cobre ? $a['pago_ate'] : $cobre;
            }
            // Cancelada continua cancelada: a assinatura já saiu do Asaas, e o aviso que chega
            // depois (o PAYMENT_RECEIVED do cartão vem ~30 dias após o CONFIRMED) só estende o período pago.
            if (!$cortesia && $a['situacao'] !== 'cancelada') {
                $a['situacao'] = 'ativa';
            }
            $a['em_atraso_desde'] = null;
            if (($a['plano_pendente'] ?? null) !== null && isset($cobranca['value']) && planoPeloValor($cobranca['value'], $a['ciclo'] ?? 'mensal') === $a['plano_pendente']) {
                $a['plano'] = $a['plano_pendente'];
                $a['plano_pendente'] = null;
            }
            return $daCobrancaAtual ? $limparCobranca($a) : $a;

        case 'atrasado':
            if ($id !== null && $vencimento !== null) {
                $a['cobranca_atual_id'] = $id;
                $a['link_pagamento'] = $cobranca['invoiceUrl'] ?? ($daCobrancaAtual ? $a['link_pagamento'] : null);
                $a['vencimento'] = $vencimento;
                // Uma mensalidade vencida mostra até quando estava pago.
                if (($a['pago_ate'] ?? null) !== null && $vencimento < $a['pago_ate']) {
                    $a['pago_ate'] = $vencimento;
                }
                $a['em_atraso_desde'] = $a['em_atraso_desde'] ?? $vencimento;
            }
            if (in_array($a['situacao'], ['ativa', 'aguardando_pagamento', 'em_atraso'], true)) {
                $a['situacao'] = 'em_atraso';
            }
            return $a;

        case 'estornado':
            // O mês da cobrança estornada deixa de estar pago.
            if ($vencimento !== null && ($a['pago_ate'] ?? null) !== null && $vencimento < $a['pago_ate']) {
                $a['pago_ate'] = $vencimento;
            }
            if (!$cortesia && in_array($a['situacao'], ['ativa', 'em_atraso'], true)) {
                $a['situacao'] = 'em_atraso';
                $a['em_atraso_desde'] = $a['em_atraso_desde'] ?? $vencimento;
            }
            return $a;

        case 'cobranca_removida':
            return $daCobrancaAtual ? $limparCobranca($a) : $a;

        case 'assinatura_encerrada':
            if (!$cortesia) {
                $a['situacao'] = 'cancelada';
            }
            $a['plano_pendente'] = null;
            return $limparCobranca($a);
    }
    return $a;
}

/**
 * O e-mail para a equipe do sistema sobre um evento que precisa de gente
 * (estorno, split bloqueado ou desligado). Função pura: [assunto, texto].
 */
function alertaDoEventoAsaas(array $evento, string $acao, ?string $nomeEscola): array {
    $tipo = (string) ($evento['event'] ?? '');
    $escola = $nomeEscola ?? 'escola não identificada';
    $explicacao = match ($acao) {
        'alerta_split' => str_contains($tipo, 'DIVERGENCE')
            ? 'O Asaas bloqueou o repasse ao sócio por divergência no split. Há 2 dias úteis para corrigir no painel do Asaas; depois o split da cobrança é cancelado.'
            : 'O Asaas desligou o split desta assinatura: as próximas mensalidades sairiam sem o repasse ao sócio. Confira no painel do Asaas e corrija.',
        'estorno_parcial' => 'Parte de uma mensalidade foi devolvida. A assinatura não muda; confira se foi combinado com a escola.',
        default => 'Uma mensalidade foi estornada ou contestada. O mês dela deixou de contar como pago.',
    };
    $detalhes = array_values(array_filter([
        "Evento: $tipo (" . (string) ($evento['id'] ?? '') . ')',
        "Escola: $escola",
        isset($evento['payment']['id']) ? 'Cobrança: ' . $evento['payment']['id'] : null,
        assinaturaAsaasDoEvento($evento) !== null ? 'Assinatura: ' . assinaturaAsaasDoEvento($evento) : null,
        isset($evento['payment']['value']) ? 'Valor: ' . precoBr((float) $evento['payment']['value']) : null,
        isset($evento['subscription']['split'][0]['disabledReason']) ? 'Motivo: ' . $evento['subscription']['split'][0]['disabledReason'] : null,
    ]));
    return [
        "BioFrequência - pagamento: $tipo ($escola)",
        "$explicacao\n\n" . implode("\n", $detalhes) . "\n\nEquipe BioFrequência",
    ];
}

/** Manda o alerta para ADMIN_EMAILS pelo remetente do sistema. Extra: falhar não muda nada. */
function alertarEquipeDoPagamento(string $assunto, string $texto): void {
    if (!emailConfigurado()) {
        error_log("[BioFrequenciaApi] Alerta de pagamento sem e-mail configurado: $assunto");
        return;
    }
    foreach (array_unique(emailsAdministradores()) as $destino) {
        try {
            enviarEmailDetalhado($destino, $assunto, $texto);
        } catch (Throwable $erro) {
            error_log('[BioFrequenciaApi] Alerta de pagamento não enviado: ' . $erro->getMessage());
        }
    }
}

/** A escola do evento: pela assinatura do Asaas; sem ela, pela externalReference ("escola:<id>"). */
function escolaDoEvento(PDO $conexao, array $evento): ?int {
    $idAssinatura = assinaturaAsaasDoEvento($evento);
    if ($idAssinatura !== null) {
        $stmt = $conexao->prepare("SELECT id_escola FROM tb_assinatura WHERE asaas_assinatura_id = ?");
        $stmt->execute([$idAssinatura]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }
    $idEscola = escolaDaReferencia($evento['payment']['externalReference'] ?? $evento['subscription']['externalReference'] ?? null);
    if ($idEscola === null) {
        return null;
    }
    $stmt = $conexao->prepare("SELECT id_escola FROM tb_assinatura WHERE id_escola = ?");
    $stmt->execute([$idEscola]);
    return $stmt->fetchColumn() === false ? null : $idEscola;
}

/**
 * Grava e aplica um evento do Asaas. Devolve o que aconteceu e, se for o
 * caso, o alerta a mandar (DEPOIS da resposta ao Asaas, por quem chamou).
 *
 * @return array{resultado: string, id_escola: ?int, alerta: ?array}
 *   resultado: processado | repetido | sem_escola | erro
 */
function registrarEventoAsaas(PDO $conexao, array $evento, string $corpo): array {
    $idEvento = mb_substr((string) $evento['id'], 0, 100);
    $tipo = mb_substr((string) $evento['event'], 0, 60);
    $acao = acaoDoEventoAsaas($tipo);
    try {
        $conexao->beginTransaction();
        $conexao->prepare("
            INSERT INTO tb_evento_pagamento (id_evento, tipo, payload) VALUES (?, ?, CAST(? AS jsonb))
            ON CONFLICT (id_evento) DO NOTHING
        ")->execute([$idEvento, $tipo, $corpo]);
        $trava = $conexao->prepare("SELECT processado_em FROM tb_evento_pagamento WHERE id_evento = ? FOR UPDATE");
        $trava->execute([$idEvento]);
        if ($trava->fetchColumn() !== null) {
            $conexao->commit();
            return ['resultado' => 'repetido', 'id_escola' => null, 'alerta' => null];
        }

        $idEscola = escolaDoEvento($conexao, $evento);
        $nomeEscola = null;
        if ($idEscola !== null) {
            $linha = $conexao->prepare("SELECT " . COLUNAS_ASSINATURA . " FROM tb_assinatura WHERE id_escola = ? FOR UPDATE");
            $linha->execute([$idEscola]);
            $antes = $linha->fetch(PDO::FETCH_ASSOC);
            $depois = assinaturaDepoisDoEvento($antes, $acao, cobrancaDoEvento($evento));
            if ($depois !== $antes) {
                $conexao->prepare("
                    UPDATE tb_assinatura
                    SET plano = ?, plano_pendente = ?, situacao = ?, cobranca_atual_id = ?, link_pagamento = ?,
                        vencimento = ?, pago_ate = ?, em_atraso_desde = ?, atualizado_em = NOW(), atualizado_por = NULL
                    WHERE id_escola = ?
                ")->execute([
                    $depois['plano'], $depois['plano_pendente'], $depois['situacao'], $depois['cobranca_atual_id'], $depois['link_pagamento'],
                    $depois['vencimento'], $depois['pago_ate'], $depois['em_atraso_desde'], $idEscola,
                ]);
            }
            $nome = $conexao->prepare("SELECT nome_escola FROM tb_escola WHERE id_escola = ?");
            $nome->execute([$idEscola]);
            $nomeEscola = $nome->fetchColumn() ?: null;
        }
        $conexao->prepare("UPDATE tb_evento_pagamento SET processado_em = NOW(), id_escola = ?, erro = NULL WHERE id_evento = ?")
            ->execute([$idEscola, $idEvento]);
        $conexao->commit();
    } catch (Throwable $erro) {
        if ($conexao->inTransaction()) {
            $conexao->rollBack();
        }
        error_log('[BioFrequenciaApi] Evento do Asaas não aplicado: ' . $erro->getMessage());
        try {
            // Fica gravado com o erro, sem processado_em: uma nova entrega tenta de novo.
            $conexao->prepare("
                INSERT INTO tb_evento_pagamento (id_evento, tipo, payload, erro) VALUES (?, ?, CAST(? AS jsonb), ?)
                ON CONFLICT (id_evento) DO UPDATE SET erro = EXCLUDED.erro
            ")->execute([$idEvento, $tipo, $corpo, mb_substr('Não aplicado: ' . $erro->getMessage(), 0, 300)]);
        } catch (Throwable $erroAoGravar) {
            error_log('[BioFrequenciaApi] Evento do Asaas não gravado: ' . $erroAoGravar->getMessage());
        }
        return ['resultado' => 'erro', 'id_escola' => null, 'alerta' => null];
    }
    return [
        'resultado' => $idEscola === null ? 'sem_escola' : 'processado',
        'id_escola' => $idEscola,
        'alerta' => in_array($acao, ACOES_QUE_ALERTAM, true) ? alertaDoEventoAsaas($evento, $acao, $nomeEscola) : null,
    ];
}

// ------------------------------------------------- pedidos da gestão

/** CNPJ com os dois dígitos verificadores. Função pura. */
function cnpjValido(?string $cnpj): bool {
    $d = preg_replace('/\D/', '', (string) $cnpj) ?? '';
    if (strlen($d) !== 14 || preg_match('/^(\d)\1{13}$/', $d)) {
        return false;
    }
    foreach ([12, 13] as $posicao) {
        $soma = 0;
        $peso = $posicao - 7;
        for ($i = 0; $i < $posicao; $i++) {
            $soma += (int) $d[$i] * $peso--;
            if ($peso < 2) {
                $peso = 9;
            }
        }
        $verificador = $soma % 11 < 2 ? 0 : 11 - $soma % 11;
        if ((int) $d[$posicao] !== $verificador) {
            return false;
        }
    }
    return true;
}

/**
 * Os dados de quem paga, vindos da tela (função pura):
 * { plano, ciclo?, cpf_cnpj, nome, email } -> [dados prontos, erro, campo].
 * ciclo: "mensal" (padrão) ou "anual".
 */
function lerPedidoDeAssinatura(array $dados): array {
    $plano = $dados['plano'] ?? null;
    if (!is_string($plano) || !isset(PLANOS[$plano])) {
        return [null, 'Escolha o plano: Básico ou Pro.', 'plano'];
    }
    $ciclo = $dados['ciclo'] ?? 'mensal';
    if (!is_string($ciclo) || !isset(CICLOS[$ciclo])) {
        return [null, 'Escolha a forma de cobrança: mensal ou anual.', 'ciclo'];
    }
    $documento = preg_replace('/\D/', '', is_string($dados['cpf_cnpj'] ?? null) ? $dados['cpf_cnpj'] : '') ?? '';
    if (!(strlen($documento) === 14 ? cnpjValido($documento) : (strlen($documento) === 11 && cpfValido($documento)))) {
        return [null, 'Informe o CNPJ da APM da escola (ou um CPF) válido, de quem vai pagar a mensalidade.', 'cpf_cnpj'];
    }
    $nome = trim((string) preg_replace('/\s+/u', ' ', is_string($dados['nome'] ?? null) ? $dados['nome'] : ''));
    if (mb_strlen($nome) < 3 || mb_strlen($nome) > 100) {
        return [null, 'Informe o nome de quem paga (ex.: APM da E.E. ...), com até 100 caracteres.', 'nome'];
    }
    $email = mb_strtolower(trim(is_string($dados['email'] ?? null) ? $dados['email'] : ''));
    if (!emailValido($email) || mb_strlen($email) > 150) {
        return [null, 'Informe um e-mail válido para receber as cobranças.', 'email'];
    }
    return [['plano' => $plano, 'ciclo' => $ciclo, 'cpf_cnpj' => $documento, 'nome' => $nome, 'email' => $email], null, null];
}

/**
 * A conta que pede, que tem de ser da gestão: encerra com 403 e um código
 * fixo ("somente_gestao") - nunca 401, que o site trata como sessão vencida.
 */
function exigirGestaoParaAssinatura(PDO $conexao, $idCoordenacao): array {
    $conta = contaDaCoordenacao($conexao, $idCoordenacao);
    if ($conta['papel'] !== 'gestor') {
        enviarErro(TEXTO_SOMENTE_GESTAO, 403, null, ['codigo' => 'somente_gestao']);
    }
    return $conta;
}

/** Encerra com 409 "cobranca_desligada" quando COBRANCA_ATIVA está desligada. */
function exigirCobrancaAtiva(): void {
    if (!cobrancaAtiva()) {
        enviarErro('A cobrança ainda não foi ligada no BioFrequência: por enquanto, nada a pagar.', 409, null, ['codigo' => 'cobranca_desligada']);
    }
}

/** Encerra com 503 "cobranca_nao_configurada" quando falta configurar o Asaas no servidor. */
function exigirAsaasConfigurado(): void {
    $faltando = configuracaoAsaasFaltando();
    if ($faltando !== []) {
        error_log('[BioFrequenciaApi] Cobrança sem configuração: ' . implode(', ', $faltando));
        enviarErro('O pagamento ainda não está disponível. Avise a equipe do BioFrequência.', 503, null, ['codigo' => 'cobranca_nao_configurada']);
    }
}

/**
 * Trava a assinatura da escola por alguns instantes (assinar, trocar,
 * cancelar): dois cliques não criam duas assinaturas no Asaas. Cria a linha
 * se ela não existe. Não usa trava de sessão do banco (o pooler do Supabase
 * em modo transação não a garante). Devolve a linha travada, ou null se
 * outra operação está em andamento.
 */
function travarAssinatura(PDO $conexao, int $idEscola): ?array {
    $conexao->prepare("INSERT INTO tb_assinatura (id_escola) VALUES (?) ON CONFLICT (id_escola) DO NOTHING")->execute([$idEscola]);
    $stmt = $conexao->prepare("
        UPDATE tb_assinatura SET processando_desde = NOW()
        WHERE id_escola = ? AND (processando_desde IS NULL OR processando_desde < NOW() - INTERVAL '2 minutes')
        RETURNING id_escola
    ");
    $stmt->execute([$idEscola]);
    if ($stmt->fetchColumn() === false) {
        return null;
    }
    return linhaDaAssinatura($conexao, $idEscola);
}

function destravarAssinatura(PDO $conexao, int $idEscola): void {
    $conexao->prepare("UPDATE tb_assinatura SET processando_desde = NULL WHERE id_escola = ?")->execute([$idEscola]);
}

/** Encerra com 409 "operacao_em_andamento" (outra aba ou clique duplo). */
function exigirAssinaturaTravada(PDO $conexao, int $idEscola): array {
    try {
        $assinatura = travarAssinatura($conexao, $idEscola);
    } catch (PDOException $erro) {
        enviarErro('Erro no servidor ao abrir a assinatura da escola.', 500, $erro);
    }
    if ($assinatura === null) {
        enviarErro('Já há um pedido sobre o plano da escola em andamento. Aguarde um instante e confira de novo.', 409, null, ['codigo' => 'operacao_em_andamento']);
    }
    return $assinatura;
}

/** Destrava e encerra com o erro (a trava nunca fica presa por um erro no meio). */
function falharComAssinaturaTravada(PDO $conexao, int $idEscola, string $mensagem, int $http, array $dados = [], ?Throwable $erro = null): void {
    try {
        destravarAssinatura($conexao, $idEscola);
    } catch (PDOException $erroAoDestravar) {
        error_log('[BioFrequenciaApi] Assinatura não destravada: ' . $erroAoDestravar->getMessage());
    }
    enviarErro($mensagem, $http, $erro, $dados === [] ? null : $dados);
}

/** Situações em que a escola tem uma assinatura viva no Asaas. */
const SITUACOES_COM_ASSINATURA_VIVA = ['aguardando_pagamento', 'ativa', 'em_atraso'];

function temAssinaturaViva(array $assinatura): bool {
    return ($assinatura['asaas_assinatura_id'] ?? null) !== null
        && (in_array($assinatura['situacao'], SITUACOES_COM_ASSINATURA_VIVA, true) || $assinatura['situacao'] === 'cortesia');
}

/**
 * Sem a cobrança em aberto guardada (já paga, ou o aviso do Asaas ainda não
 * chegou), busca a próxima no Asaas e guarda o link. Só leitura no Asaas;
 * sem resposta, a tela fica sem o link até o próximo aviso.
 */
function atualizarCobrancaAberta(PDO $conexao, array $assinatura): array {
    if (($assinatura['asaas_assinatura_id'] ?? null) === null || ($assinatura['cobranca_atual_id'] ?? null) !== null
        || !in_array($assinatura['situacao'], SITUACOES_COM_ASSINATURA_VIVA, true) || configuracaoAsaasFaltando() !== []) {
        return $assinatura;
    }
    $aberta = cobrancaAbertaAsaas($assinatura['asaas_assinatura_id']);
    if ($aberta === null) {
        return $assinatura;
    }
    $conexao->prepare("
        UPDATE tb_assinatura SET cobranca_atual_id = ?, link_pagamento = ?, vencimento = ?
        WHERE id_escola = ? AND cobranca_atual_id IS NULL
    ")->execute([$aberta['id'], $aberta['invoiceUrl'], $aberta['dueDate'], $assinatura['id_escola']]);
    return ['cobranca_atual_id' => $aberta['id'], 'link_pagamento' => $aberta['invoiceUrl'], 'vencimento' => $aberta['dueDate']] + $assinatura;
}
