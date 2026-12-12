<?php
/**
 * Provedores FALSOS de WhatsApp e de e-mail, só para os testes de
 * integração - nenhuma mensagem real sai daqui. Sobe com:
 *   php -S 127.0.0.1:8099 tests/mock_provedores.php
 * e a API é apontada para ele com WHATSAPP_API_URL=http://127.0.0.1:8099/
 * e EMAIL_API_URL=http://127.0.0.1:8099/email.
 *
 * Cada envio vira uma linha JSON no log (WHATSAPP_LOG ou EMAIL_LOG), que o
 * teste lê para conferir o que saiu - inclusive os links de confirmação
 * de e-mail. Números de WhatsApp terminados em 0000 e e-mails para
 * @falha.test simulam falha do provedor (HTTP 500); e-mails para
 * @recusado.test, a recusa do Resend em modo de teste (HTTP 403, com o
 * destino ecoado na resposta - a API não pode gravá-lo).
 */
$dados = json_decode(file_get_contents('php://input'), true) ?? [];
$caminho = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Content-Type: application/json');

/*
 * Canais próprios das escolas (migração 015): a API usa
 * PROVEDORES_FALSOS_URL=http://.../provedor e chama /provedor/brevo/...,
 * /provedor/resend/... e /provedor/meta/... como chamaria a Brevo, o Resend
 * e a Meta. Chaves terminadas em "invalida" são recusadas; tokens da Meta
 * terminados em "vencido" dão o erro 190; chaves da Brevo terminadas em
 * "foradoar" simulam o provedor fora do ar (HTTP 503) e chaves do Resend
 * terminadas em "restrita", uma chave só de envio (restricted_api_key).
 */
if (str_starts_with($caminho, '/provedor/')) {
    $logEmail = getenv('EMAIL_LOG') ?: sys_get_temp_dir() . '/email.log';
    $logWhatsapp = getenv('WHATSAPP_LOG') ?: sys_get_temp_dir() . '/whatsapp.log';
    $registrar = fn(string $log, array $linha) => file_put_contents($log, json_encode($linha, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    $bearer = preg_replace('/^Bearer\s+/i', '', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));

    if ($caminho === '/provedor/brevo/v3/senders') {
        if (str_ends_with((string) ($_SERVER['HTTP_API_KEY'] ?? ''), 'invalida')) {
            http_response_code(401);
            echo json_encode(['code' => 'unauthorized', 'message' => 'Key not found']);
            return;
        }
        if (str_ends_with((string) ($_SERVER['HTTP_API_KEY'] ?? ''), 'foradoar')) {
            http_response_code(503);
            echo json_encode(['message' => 'Service unavailable']);
            return;
        }
        echo json_encode(['senders' => [
            ['id' => 1, 'name' => 'Escola 1', 'email' => 'secretaria@escola1.test', 'active' => true],
            ['id' => 2, 'name' => 'Pendente', 'email' => 'pendente@escola1.test', 'active' => false],
            ['id' => 3, 'name' => 'Escola 2', 'email' => 'secretaria@escola2.test', 'active' => true],
        ]]);
        return;
    }
    if ($caminho === '/provedor/resend/domains') {
        if (str_ends_with($bearer, 'restrita')) {
            http_response_code(401);
            echo json_encode(['statusCode' => 401, 'name' => 'restricted_api_key', 'message' => 'This API key is restricted to only send emails']);
            return;
        }
        echo json_encode(['data' => [['name' => 'escola2.test', 'status' => 'verified']]]);
        return;
    }
    if ($caminho === '/provedor/brevo/v3/smtp/email' || $caminho === '/provedor/resend/emails') {
        $brevo = str_contains($caminho, 'brevo');
        $destinos = $brevo ? array_map(fn($d) => (string) ($d['email'] ?? ''), (array) ($dados['to'] ?? [])) : array_map('strval', (array) ($dados['to'] ?? []));
        $registrar($logEmail, [
            'to' => $destinos,
            'provedor' => $brevo ? 'brevo' : 'resend',
            'from' => $brevo ? ($dados['sender']['email'] ?? null) : ($dados['from'] ?? null),
            'nome_remetente' => $brevo ? ($dados['sender']['name'] ?? null) : null,
            'auth' => $brevo ? ($_SERVER['HTTP_API_KEY'] ?? null) : $bearer,
            'assunto' => $dados['subject'] ?? null,
            'texto' => $brevo ? ($dados['textContent'] ?? null) : ($dados['text'] ?? null),
            'reply_to' => $brevo ? ($dados['replyTo']['email'] ?? null) : ($dados['reply_to'] ?? null),
        ]);
        if (array_filter($destinos, fn($destino) => str_ends_with($destino, '@falha.test'))) {
            http_response_code(500);
            echo json_encode(['message' => 'falha simulada']);
            return;
        }
        http_response_code($brevo ? 201 : 200);
        echo json_encode($brevo ? ['messageId' => '<teste@brevo>'] : ['id' => 'email-teste']);
        return;
    }
    if (preg_match('#^/provedor/meta/v[\d.]+/(\d+)(/messages)?$#', $caminho, $partes)) {
        if (str_ends_with($bearer, 'vencido')) {
            http_response_code(401);
            echo json_encode(['error' => ['message' => 'Error validating access token: Session has expired.', 'type' => 'OAuthException', 'code' => 190]]);
            return;
        }
        $numeros = ['100000000000001' => '+55 11 3333-0001', '100000000000002' => '+55 11 3333-0002'];
        if (!isset($numeros[$partes[1]])) {
            http_response_code(400);
            echo json_encode(['error' => ['message' => 'Unsupported get request.', 'type' => 'GraphMethodException', 'code' => 100]]);
            return;
        }
        if (($partes[2] ?? '') === '') {
            echo json_encode(['display_phone_number' => $numeros[$partes[1]], 'verified_name' => 'Escola Teste', 'id' => $partes[1]]);
            return;
        }
        $destino = (string) ($dados['to'] ?? '');
        $registrar($logWhatsapp, [
            'to' => $destino,
            'auth' => 'Bearer ' . $bearer,
            'id_numero' => $partes[1],
            'modelo' => $dados['template']['name'] ?? null,
            'texto' => $dados['template']['components'][0]['parameters'][0]['text'] ?? ($dados['text']['body'] ?? null),
        ]);
        if (str_ends_with($destino, '0000')) {
            http_response_code(500);
            echo json_encode(['error' => ['message' => 'falha simulada']]);
            return;
        }
        echo json_encode(['messages' => [['id' => 'wamid.escola-' . bin2hex(random_bytes(4))]]]);
        return;
    }
    http_response_code(404);
    echo json_encode(['message' => 'caminho falso desconhecido']);
    return;
}

/*
 * Asaas FALSO (cobrança das mensalidades): a API usa
 * ASAAS_API_URL=http://.../asaas/v3. Guarda clientes, assinaturas e
 * cobranças num arquivo (ASAAS_ESTADO) e registra cada pedido em ASAAS_LOG
 * (método, rota, corpo, chave e User-Agent), que o teste lê. Chave que não
 * começa com "$aact_" é recusada (401), como no Asaas; assinatura sem split,
 * e atualização com split vazio (que desligaria o repasse), também (400).
 * As rotas /_simular/... (só do teste) fazem o que o Asaas faria sozinho:
 * marcar uma cobrança como paga ou vencida e gerar a mensalidade seguinte.
 */
if (str_starts_with($caminho, '/asaas/v3/')) {
    $rota = substr($caminho, strlen('/asaas/v3'));
    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $cabecalhos = array_change_key_case(function_exists('getallheaders') ? (getallheaders() ?: []) : [], CASE_LOWER);
    $chave = (string) ($cabecalhos['access_token'] ?? $_SERVER['HTTP_ACCESS_TOKEN'] ?? '');
    parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $consulta);
    file_put_contents(getenv('ASAAS_LOG') ?: sys_get_temp_dir() . '/asaas.log', json_encode([
        'metodo' => $metodo, 'rota' => $rota, 'consulta' => $consulta, 'corpo' => $dados,
        'chave' => $chave, 'user_agent' => $cabecalhos['user-agent'] ?? null,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);

    $erroAsaas = function (int $status, string $codigo, string $descricao) {
        http_response_code($status);
        echo json_encode(['errors' => [['code' => $codigo, 'description' => $descricao]]], JSON_UNESCAPED_UNICODE);
    };
    if (!str_starts_with($chave, '$aact_')) {
        $erroAsaas(401, 'invalid_access_token', 'A chave de API fornecida é inválida');
        return;
    }

    $arquivo = fopen(getenv('ASAAS_ESTADO') ?: sys_get_temp_dir() . '/asaas-estado.json', 'c+');
    flock($arquivo, LOCK_EX);
    $estado = json_decode((string) stream_get_contents($arquivo), true) ?: ['seq' => 0, 'clientes' => [], 'assinaturas' => [], 'cobrancas' => []];
    $novoId = function (string $prefixo) use (&$estado): string {
        return $prefixo . '_teste' . str_pad((string) ++$estado['seq'], 6, '0', STR_PAD_LEFT);
    };
    $lista = fn(array $itens) => ['object' => 'list', 'hasMore' => false, 'totalCount' => count($itens), 'limit' => 10, 'offset' => 0, 'data' => array_values($itens)];
    $status = 200;
    $resposta = null;

    if ($metodo === 'GET' && $rota === '/customers') {
        $resposta = $lista(array_filter($estado['clientes'], fn($c) =>
            (!isset($consulta['externalReference']) || ($c['externalReference'] ?? null) === $consulta['externalReference'])
            && (!isset($consulta['cpfCnpj']) || $c['cpfCnpj'] === $consulta['cpfCnpj'])));
    } elseif ($metodo === 'POST' && $rota === '/customers') {
        if (empty($dados['name']) || empty($dados['cpfCnpj'])) {
            $status = 400;
            $resposta = ['errors' => [['code' => 'invalid_object', 'description' => 'Informe o nome e o CPF/CNPJ do cliente.']]];
        } else {
            $id = $novoId('cus');
            $estado['clientes'][$id] = ['object' => 'customer', 'id' => $id] + $dados;
            $resposta = $estado['clientes'][$id];
        }
    } elseif ($metodo === 'PUT' && preg_match('#^/customers/([\w-]+)$#', $rota, $m)) {
        if (!isset($estado['clientes'][$m[1]])) {
            $status = 404;
            $resposta = ['errors' => [['code' => 'not_found', 'description' => 'Cliente não encontrado.']]];
        } else {
            $estado['clientes'][$m[1]] = $dados + $estado['clientes'][$m[1]];
            $resposta = $estado['clientes'][$m[1]];
        }
    } elseif ($metodo === 'POST' && $rota === '/subscriptions') {
        $split = $dados['split'] ?? null;
        $splitValido = is_array($split) && $split !== [] && array_filter($split, fn($s) => empty($s['walletId']) || !is_numeric($s['percentualValue'] ?? null)) === [];
        if (!isset($estado['clientes'][$dados['customer'] ?? '']) || ($dados['billingType'] ?? '') !== 'UNDEFINED'
            || !in_array($dados['cycle'] ?? '', ['MONTHLY', 'YEARLY'], true) || !is_numeric($dados['value'] ?? null) || empty($dados['nextDueDate']) || !$splitValido) {
            $status = 400;
            $resposta = ['errors' => [['code' => 'invalid_object', 'description' => 'Assinatura inválida para o teste (cliente, UNDEFINED, MONTHLY ou YEARLY, valor, vencimento e split).']]];
        } else {
            $id = $novoId('sub');
            $estado['assinaturas'][$id] = ['object' => 'subscription', 'id' => $id, 'status' => 'ACTIVE', 'deleted' => false] + $dados;
            $idCobranca = $novoId('pay');
            $estado['cobrancas'][$idCobranca] = [
                'object' => 'payment', 'id' => $idCobranca, 'subscription' => $id, 'customer' => $dados['customer'],
                'value' => (float) $dados['value'], 'dueDate' => $dados['nextDueDate'], 'status' => 'PENDING', 'billingType' => 'UNDEFINED',
                'invoiceUrl' => "https://sandbox.asaas.test/i/$idCobranca", 'externalReference' => $dados['externalReference'] ?? null,
            ];
            $resposta = $estado['assinaturas'][$id];
        }
    } elseif ($metodo === 'GET' && preg_match('#^/subscriptions/([\w-]+)/payments$#', $rota, $m)) {
        $resposta = $lista(array_filter($estado['cobrancas'], fn($c) => $c['subscription'] === $m[1]
            && (!isset($consulta['status']) || $c['status'] === $consulta['status'])));
    } elseif (in_array($metodo, ['PUT', 'DELETE'], true) && preg_match('#^/subscriptions/([\w-]+)$#', $rota, $m)) {
        $assinatura = $estado['assinaturas'][$m[1]] ?? null;
        if ($assinatura === null || $assinatura['deleted']) {
            $status = 404;
            $resposta = ['errors' => [['code' => 'not_found', 'description' => 'Assinatura não encontrada.']]];
        } elseif ($metodo === 'DELETE') {
            $estado['assinaturas'][$m[1]]['deleted'] = true;
            $estado['cobrancas'] = array_filter($estado['cobrancas'], fn($c) => $c['subscription'] !== $m[1] || !in_array($c['status'], ['PENDING', 'OVERDUE'], true));
            $resposta = ['deleted' => true, 'id' => $m[1]];
        } elseif (array_key_exists('split', $dados) && empty($dados['split'])) {
            $status = 400;
            $resposta = ['errors' => [['code' => 'split_removido', 'description' => 'Split vazio desligaria o repasse ao sócio.']]];
        } else {
            $estado['assinaturas'][$m[1]] = $dados + $assinatura;
            if (($dados['updatePendingPayments'] ?? false) === true && isset($dados['value'])) {
                foreach ($estado['cobrancas'] as $id => $cobranca) {
                    if ($cobranca['subscription'] === $m[1] && $cobranca['status'] === 'PENDING') {
                        $estado['cobrancas'][$id]['value'] = (float) $dados['value'];
                    }
                }
            }
            $resposta = $estado['assinaturas'][$m[1]];
        }
    } elseif ($metodo === 'POST' && preg_match('#^/_simular/payments/([\w-]+)$#', $rota, $m) && isset($estado['cobrancas'][$m[1]])) {
        // Só do teste: a escola pagou (ou a cobrança venceu), como o Asaas faria antes do aviso.
        $estado['cobrancas'][$m[1]] = $dados + $estado['cobrancas'][$m[1]];
        $resposta = $estado['cobrancas'][$m[1]];
    } elseif ($metodo === 'POST' && preg_match('#^/_simular/subscriptions/([\w-]+)/payments$#', $rota, $m) && isset($estado['assinaturas'][$m[1]])) {
        // Só do teste: a mensalidade seguinte que o Asaas gera sozinho.
        $idCobranca = $novoId('pay');
        $estado['cobrancas'][$idCobranca] = $dados + [
            'object' => 'payment', 'id' => $idCobranca, 'subscription' => $m[1], 'customer' => $estado['assinaturas'][$m[1]]['customer'],
            'value' => (float) $estado['assinaturas'][$m[1]]['value'], 'status' => 'PENDING', 'billingType' => 'UNDEFINED',
            'invoiceUrl' => "https://sandbox.asaas.test/i/$idCobranca", 'externalReference' => $estado['assinaturas'][$m[1]]['externalReference'] ?? null,
        ];
        $resposta = $estado['cobrancas'][$idCobranca];
    } else {
        $status = 404;
        $resposta = ['errors' => [['code' => 'not_found', 'description' => "Rota falsa desconhecida: $metodo $rota"]]];
    }

    ftruncate($arquivo, 0);
    rewind($arquivo);
    fwrite($arquivo, json_encode($estado, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($arquivo);
    flock($arquivo, LOCK_UN);
    fclose($arquivo);
    http_response_code($status);
    echo json_encode($resposta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return;
}

/*
 * Workers AI FALSO (Assistente BioFrequência): a API usa
 * IA_API_URL=http://.../cloudflare/client/v4 e chama
 * /accounts/{conta}/ai/run/{modelo}, como na Cloudflare. Cada pedido vira
 * uma linha em IA_LOG (conta, modelo, token e o corpo inteiro), que o teste
 * lê para conferir que nenhum dado pessoal saiu. Token terminado em
 * "invalido" é recusado (401); pergunta com "#falha-do-provedor#" dá 500 e
 * com "#limite-do-provedor#", o 429 da cota gratuita esgotada. A resposta
 * cita o primeiro "Aluno N" do contexto, para o teste ver o nome voltar.
 */
if (preg_match('#^/cloudflare/client/v4/accounts/([^/]+)/ai/run/(@.+)$#', $caminho, $partes)) {
    $bearer = preg_replace('/^Bearer\s+/i', '', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    $mensagens = (array) ($dados['messages'] ?? []);
    $usuario = (string) ($mensagens === [] ? '' : (end($mensagens)['content'] ?? ''));
    file_put_contents(getenv('IA_LOG') ?: sys_get_temp_dir() . '/ia.log', json_encode([
        'conta' => $partes[1], 'modelo' => $partes[2], 'auth' => $bearer, 'corpo' => $dados,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    $erroCloudflare = function (int $status, int $codigo, string $mensagem) {
        http_response_code($status);
        echo json_encode(['result' => null, 'success' => false, 'errors' => [['code' => $codigo, 'message' => $mensagem]], 'messages' => []]);
    };
    if (str_ends_with($bearer, 'invalido')) {
        $erroCloudflare(401, 10000, 'Authentication error');
        return;
    }
    if (str_contains($usuario, '#falha-do-provedor#')) {
        $erroCloudflare(500, 3043, 'Internal server error');
        return;
    }
    if (str_contains($usuario, '#limite-do-provedor#')) {
        $erroCloudflare(429, 4006, 'you have used up your daily free allocation of 10,000 neurons');
        return;
    }
    $aluno = preg_match('/"aluno":"(Aluno \d+)"/u', $usuario, $m) ? $m[1] : null;
    echo json_encode(['result' => ['response' => $aluno === null
            ? 'Pelos dados enviados, nenhum aluno teve ocorrências no período.'
            : "Pelos dados, $aluno é quem mais precisa de atenção. Sugestão: conversar com a família.",
        'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20, 'total_tokens' => 120]],
        'success' => true, 'errors' => [], 'messages' => []], JSON_UNESCAPED_UNICODE);
    return;
}

if (str_starts_with($caminho, '/email')) {
    // Formato da API do Resend: { from, to: [...], subject, text, html? }
    $destinos = array_map('strval', (array) ($dados['to'] ?? []));
    $log = getenv('EMAIL_LOG') ?: sys_get_temp_dir() . '/email.log';
    file_put_contents($log, json_encode([
        'to'      => $destinos,
        'from'    => $dados['from'] ?? null,
        'auth'    => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        'assunto' => $dados['subject'] ?? null,
        'texto'   => $dados['text'] ?? null,
        'html'    => $dados['html'] ?? null,
        'chave'   => $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null,
        'reply_to' => $dados['reply_to'] ?? null,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    if (array_filter($destinos, fn($destino) => str_ends_with($destino, '@falha.test'))) {
        http_response_code(500);
        echo json_encode(['message' => 'falha simulada']);
        return;
    }
    $recusados = array_values(array_filter($destinos, fn($destino) => str_ends_with($destino, '@recusado.test')));
    if ($recusados !== []) {
        http_response_code(403);
        echo json_encode(['statusCode' => 403, 'name' => 'validation_error',
            'message' => "You can only send testing emails to your own email address ({$recusados[0]})."]);
        return;
    }
    echo json_encode(['id' => 'email-teste-' . bin2hex(random_bytes(4))]);
    return;
}

$destino = (string) ($dados['to'] ?? '');
$log = getenv('WHATSAPP_LOG') ?: sys_get_temp_dir() . '/whatsapp.log';

file_put_contents($log, json_encode([
    'to'    => $destino,
    'auth'  => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'texto' => $dados['text']['body'] ?? null,
]) . "\n", FILE_APPEND | LOCK_EX);

if (str_ends_with($destino, '0000')) {
    http_response_code(500);
    echo json_encode(['error' => ['message' => 'falha simulada']]);
    return;
}
echo json_encode(['messages' => [['id' => 'wamid.teste-' . bin2hex(random_bytes(4))]]]);
