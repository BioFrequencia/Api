<?php
require_once __DIR__ . '/plano.php';

/**
 * Cliente do Asaas (cobrança das mensalidades): cURL puro, como
 * helpers/provedores.php. Nenhuma chave fica no código.
 *
 *   ASAAS_API_URL           https://api-sandbox.asaas.com/v3 (testes) ou
 *                           https://api.asaas.com/v3 (produção). A chave só
 *                           funciona no ambiente que a criou.
 *   ASAAS_API_KEY           a chave de API ($aact_prod_... ou $aact_hmlg_...),
 *                           no cabeçalho access_token. O "$" do começo some
 *                           quando a chave passa por um .env/docker-compose
 *                           sem ser escrita como "$$": aqui ele volta.
 *   ASAAS_WEBHOOK_TOKEN     o token do webhook (32 a 255 caracteres), que o
 *                           Asaas manda no cabeçalho asaas-access-token
 *   ASAAS_CARTEIRA_SOCIO    o walletId do sócio, que recebe a parte dele de
 *                           cada mensalidade (split)
 *   ASAAS_PERCENTUAL_SOCIO  a parte do sócio, em % do valor líquido (padrão 50)
 *
 * Toda assinatura nasce com o split [{walletId: sócio, percentualValue}]: o
 * resto fica na conta que emite. Nunca se manda split null ou [] numa
 * atualização - isso DESLIGARIA o split; a troca de plano nem menciona o
 * campo (o Asaas mantém o que já está).
 *
 * Nos testes, ASAAS_API_URL aponta para tests/mock_provedores.php.
 */

const ASAAS_USER_AGENT = 'BioFrequencia/1.0';
const ASAAS_PERCENTUAL_PADRAO = 50.0;

/** O endereço da API (sem barra no fim), ou null se não configurado. */
function urlBaseAsaas(): ?string {
    $url = rtrim(trim((string) getenv('ASAAS_API_URL')), '/');
    return $url === '' ? null : $url;
}

/**
 * A chave como deve ir no cabeçalho. Se o "$" inicial se perdeu (variável
 * de ambiente interpolada), ele volta. Função pura (recebe o valor).
 */
function chaveAsaasNormalizada(?string $chave): ?string {
    $chave = trim((string) $chave);
    if ($chave === '') {
        return null;
    }
    return str_starts_with($chave, 'aact_') ? '$' . $chave : $chave;
}

/** "50", "50,5", "33.3" -> float entre 0 (exclusive) e 100; vazio -> 50; inválido -> null. Função pura. */
function percentualDoSocio(?string $valor): ?float {
    $valor = trim((string) $valor);
    if ($valor === '') {
        return ASAAS_PERCENTUAL_PADRAO;
    }
    if (!preg_match('/^\d{1,3}([.,]\d{1,4})?$/', $valor)) {
        return null;
    }
    $numero = (float) str_replace(',', '.', $valor);
    return $numero > 0 && $numero <= 100 ? $numero : null;
}

/**
 * O que falta para cobrar (para a mensagem de erro e o diagnóstico), ou []
 * quando está tudo certo. Sem a carteira do sócio NENHUMA assinatura é
 * criada: o split é obrigatório.
 */
function configuracaoAsaasFaltando(): array {
    $faltando = [];
    if (urlBaseAsaas() === null) {
        $faltando[] = 'ASAAS_API_URL';
    }
    if (chaveAsaasNormalizada(getenv('ASAAS_API_KEY') ?: null) === null) {
        $faltando[] = 'ASAAS_API_KEY';
    }
    if (cobrancaSemSplit()) {
        return $faltando;
    }
    if (trim((string) getenv('ASAAS_CARTEIRA_SOCIO')) === '') {
        $faltando[] = 'ASAAS_CARTEIRA_SOCIO';
    }
    if (percentualDoSocio(getenv('ASAAS_PERCENTUAL_SOCIO') ?: null) === null) {
        $faltando[] = 'ASAAS_PERCENTUAL_SOCIO';
    }
    return $faltando;
}

/**
 * ASAAS_SEM_SPLIT=1 desliga a divisão de propósito (só uma conta recebe tudo).
 * Precisa ser explícito: esquecer a carteira do sócio continua bloqueando a cobrança.
 */
function cobrancaSemSplit(): bool {
    return trim((string) getenv('ASAAS_SEM_SPLIT')) === '1';
}

/** O split de toda mensalidade: a parte do sócio. Função pura. */
function splitDoSocio(string $carteira, float $percentual): array {
    return [[
        'walletId' => $carteira,
        'percentualValue' => $percentual,
        'description' => 'Repasse ao sócio (' . rtrim(rtrim(number_format($percentual, 2, ',', ''), '0'), ',') . '%)',
    ]];
}

function descricaoDaMensalidade(string $plano, string $ciclo = 'mensal'): string {
    return 'BioFrequência ' . PLANOS[$plano]['nome'] . ' - ' . CICLOS[$ciclo]['cobranca'];
}

/**
 * O corpo do POST /subscriptions. billingType UNDEFINED: a escola escolhe
 * Pix, boleto ou cartão na página da cobrança. cycle: MONTHLY (mensal) ou
 * YEARLY (anual), com o preço do plano no ciclo. Função pura.
 */
function corpoDaAssinaturaAsaas(string $idCliente, string $plano, string $primeiroVencimento, int $idEscola, ?string $carteira, ?float $percentual,
                                string $urlSite, string $ciclo = 'mensal'): array {
    $corpo = [
        'customer' => $idCliente,
        'billingType' => 'UNDEFINED',
        'value' => precoDoPlano($plano, $ciclo),
        'nextDueDate' => $primeiroVencimento,
        'cycle' => CICLOS[$ciclo]['asaas'],
        'description' => descricaoDaMensalidade($plano, $ciclo),
        'externalReference' => referenciaDaEscola($idEscola),
        'callback' => ['successUrl' => rtrim($urlSite, '/') . '/escola?aba=plano', 'autoRedirect' => true],
    ];
    if ($carteira !== null && $percentual !== null) {
        $corpo['split'] = splitDoSocio($carteira, $percentual);
    }
    return $corpo;
}

/**
 * O corpo do PUT /subscriptions/{id} na troca de plano, no mesmo ciclo: o
 * valor novo vale também para as cobranças já geradas e ainda não pagas. SEM o campo split
 * (mandar split vazio desligaria a divisão). Função pura.
 */
function corpoDaTrocaDePlanoAsaas(string $plano, string $ciclo = 'mensal'): array {
    return [
        'value' => precoDoPlano($plano, $ciclo),
        'description' => descricaoDaMensalidade($plano, $ciclo),
        'updatePendingPayments' => true,
    ];
}

/**
 * O corpo do PUT /subscriptions/{id} na troca entre mensal e anual: o ciclo
 * e o valor do plano no ciclo novo. updatePendingPayments: a próxima
 * cobrança (a já gerada e ainda não paga) vem no valor novo; o que já foi
 * pago não muda e não há cobrança proporcional. SEM split. Função pura.
 */
function corpoDaTrocaDeCicloAsaas(string $plano, string $ciclo): array {
    return [
        'cycle' => CICLOS[$ciclo]['asaas'],
        'value' => precoDoPlano($plano, $ciclo),
        'description' => descricaoDaMensalidade($plano, $ciclo),
        'updatePendingPayments' => true,
    ];
}

function referenciaDaEscola(int $idEscola): string {
    return "escola:$idEscola";
}

/** "escola:12" -> 12; outra coisa -> null. Função pura. */
function escolaDaReferencia($referencia): ?int {
    return is_string($referencia) && preg_match('/^escola:(\d{1,10})$/', $referencia, $m) ? (int) $m[1] : null;
}

/**
 * A recusa do Asaas em português, para a tela: o Asaas responde
 * { errors: [{ code, description }] }. Função pura.
 */
function motivoDaFalhaAsaas(int $status, ?string $resposta): string {
    if ($status === 0 || $resposta === null) {
        return 'O Asaas não respondeu agora. Tente de novo em alguns minutos.';
    }
    if ($status === 401) {
        return 'O Asaas recusou a chave de API do sistema. Avise a equipe do BioFrequência.';
    }
    $descricoes = [];
    foreach ((array) (json_decode($resposta, true)['errors'] ?? []) as $erro) {
        $texto = trim((string) ($erro['description'] ?? ''));
        if ($texto !== '') {
            $descricoes[] = $texto;
        }
    }
    $detalhe = mb_substr(implode(' ', $descricoes), 0, 250);
    return $detalhe !== '' ? "O Asaas recusou: $detalhe" : "O Asaas recusou o pedido (HTTP $status). Tente de novo mais tarde.";
}

/**
 * Se o Asaas recusou o callback da assinatura: o endereço de volta ao site
 * tem de ser do domínio cadastrado em Minha Conta › Informações, e a conta
 * sem domínio recusa toda assinatura com callback (400 "invalid_object",
 * "Não há nenhum domínio configurado em sua conta..."). O código do erro é
 * genérico: vale o texto. Função pura.
 */
function recusaPeloCallbackAsaas(int $status, ?array $resposta): bool {
    if ($status !== 400) {
        return false;
    }
    foreach ((array) ($resposta['errors'] ?? []) as $erro) {
        $texto = mb_strtolower((string) ($erro['description'] ?? ''));
        foreach (['domínio', 'dominio', 'callback', 'successurl'] as $trecho) {
            if (str_contains($texto, $trecho)) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Uma chamada à API do Asaas. Para o log vai só o método, o caminho e o
 * código HTTP (a resposta pode ter CPF/CNPJ e e-mail).
 *
 * @return array{0: int, 1: ?array, 2: ?string} [status HTTP, corpo lido, motivo da falha (null se 2xx)]
 */
function chamarAsaas(string $metodo, string $caminho, ?array $corpo = null): array {
    $base = urlBaseAsaas();
    $chave = chaveAsaasNormalizada(getenv('ASAAS_API_KEY') ?: null);
    if ($base === null || $chave === null) {
        return [0, null, 'A cobrança não está configurada neste servidor.'];
    }
    $ch = curl_init($base . $caminho);
    $opcoes = [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'access_token: ' . $chave,
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: ' . ASAAS_USER_AGENT,
        ],
    ];
    if ($corpo !== null) {
        $opcoes[CURLOPT_POSTFIELDS] = json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $opcoes);
    $resposta = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $texto = $resposta === false ? null : (string) $resposta;
    $lido = $texto === null ? null : json_decode($texto, true);
    if ($texto === null || $status < 200 || $status >= 300) {
        error_log("[BioFrequenciaApi] Asaas $metodo " . strtok($caminho, '?') . ": HTTP $status");
        return [$status, is_array($lido) ? $lido : null, motivoDaFalhaAsaas($resposta === false ? 0 : $status, $texto)];
    }
    return [$status, is_array($lido) ? $lido : [], null];
}

/**
 * O cliente da escola no Asaas (um por escola, pela externalReference
 * "escola:<id>"): atualiza os dados de quem paga ou cria.
 *
 * @return array{0: ?string, 1: ?string, 2: int} [id do cliente, motivo da falha, status HTTP da falha]
 */
function clienteAsaasDaEscola(int $idEscola, string $cpfCnpj, string $nome, string $email): array {
    $dados = ['name' => $nome, 'cpfCnpj' => $cpfCnpj, 'email' => $email, 'externalReference' => referenciaDaEscola($idEscola)];
    [$status, $lista, $erro] = chamarAsaas('GET', '/customers?externalReference=' . rawurlencode(referenciaDaEscola($idEscola)));
    if ($erro !== null) {
        return [null, $erro, $status];
    }
    $existente = $lista['data'][0]['id'] ?? null;
    if (is_string($existente) && $existente !== '') {
        [$status, , $erro] = chamarAsaas('PUT', '/customers/' . rawurlencode($existente), $dados);
        return $erro === null ? [$existente, null, $status] : [null, $erro, $status];
    }
    [$status, $criado, $erro] = chamarAsaas('POST', '/customers', $dados);
    $id = $criado['id'] ?? null;
    return $erro === null && is_string($id) ? [$id, null, $status] : [null, $erro ?? 'O Asaas não devolveu o cliente criado.', $status];
}

/**
 * Como responder à tela quando o Asaas recusou: dado inválido (400) vira
 * 422 "asaas_recusou"; o resto (fora do ar, chave recusada) 502
 * "asaas_indisponivel". Função pura.
 *
 * @return array{0: int, 1: string}
 */
function respostaDaFalhaAsaas(int $status): array {
    return $status === 400 ? [422, 'asaas_recusou'] : [502, 'asaas_indisponivel'];
}

/**
 * A cobrança em aberto mais antiga da assinatura (pendente ou vencida),
 * com a página para pagar. null quando não há (ou o Asaas não respondeu).
 *
 * @return ?array{id: string, invoiceUrl: ?string, dueDate: string, status: string, value: float}
 */
function cobrancaAbertaAsaas(string $idAssinatura): ?array {
    $abertas = [];
    foreach (['OVERDUE', 'PENDING'] as $status) {
        [, $lista, $erro] = chamarAsaas('GET', '/subscriptions/' . rawurlencode($idAssinatura) . '/payments?status=' . $status);
        if ($erro !== null) {
            return null;
        }
        foreach ((array) ($lista['data'] ?? []) as $cobranca) {
            if (is_array($cobranca) && isset($cobranca['id'], $cobranca['dueDate'])) {
                $abertas[] = $cobranca;
            }
        }
    }
    return cobrancaMaisAntiga($abertas);
}

/** A de vencimento mais antigo. Função pura. */
function cobrancaMaisAntiga(array $cobrancas): ?array {
    usort($cobrancas, fn($a, $b) => strcmp((string) $a['dueDate'], (string) $b['dueDate']));
    $primeira = $cobrancas[0] ?? null;
    return $primeira === null ? null : [
        'id' => (string) $primeira['id'],
        'invoiceUrl' => isset($primeira['invoiceUrl']) ? (string) $primeira['invoiceUrl'] : null,
        'dueDate' => (string) $primeira['dueDate'],
        'status' => (string) ($primeira['status'] ?? ''),
        'value' => (float) ($primeira['value'] ?? 0),
    ];
}
