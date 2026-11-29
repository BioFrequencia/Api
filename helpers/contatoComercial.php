<?php
require_once __DIR__ . '/validacao.php';
require_once __DIR__ . '/emailConta.php';
require_once __DIR__ . '/avisos.php';

/**
 * Contato comercial do site público (migração 017): o formulário aberto a
 * qualquer visitante, sem login (publico/contato.php). As regras ficam
 * aqui, sem banco - testadas em tests/helpers_test.php.
 *
 * Contra robôs e abuso, sem captcha:
 *   - o campo "site" fica escondido no formulário e nenhuma pessoa o
 *     preenche. Preenchido, a resposta é a mesma do sucesso e nada é
 *     gravado nem avisado: o robô não fica sabendo que foi descoberto;
 *   - no máximo CONTATOS_POR_REDE_POR_HORA mensagens por rede (o IP vira
 *     hash e nunca é gravado) e CONTATOS_POR_DIA no sistema todo. O limite
 *     do dia também segura quem forja o X-Forwarded-For para trocar de
 *     "rede" a cada mensagem.
 */

const CONTATOS_POR_REDE_POR_HORA = 5;
const CONTATOS_POR_DIA = 100;
const CONTATOS_POR_PAGINA = 20;
/** Trava da contagem + gravação (pg_advisory_xact_lock): mensagens ao mesmo tempo não furam o limite. */
const TRAVA_CONTATO_COMERCIAL = 7017;

const MENSAGEM_CONTATO_RECEBIDO = 'Recebemos sua mensagem. A equipe do BioFrequência vai responder pelo e-mail informado.';
const MENSAGEM_CONTATO_LIMITE = 'Recebemos muitas mensagens agora. Tente de novo mais tarde.';
const MENSAGEM_CONTATO_SEM_CONSENTIMENTO = 'Para enviarmos uma resposta, aceite o uso dos seus dados para este contato.';

/** Campo de uma linha: sem caracteres de controle e com os espaços repetidos juntados; null quando não é texto. */
function linhaDoContato($valor): ?string {
    if (!is_string($valor)) {
        return null;
    }
    return trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', $valor));
}

/**
 * A mensagem: quebras de linha padronizadas e sem os outros caracteres de
 * controle (um \0 vindo no JSON derruba o INSERT no PostgreSQL).
 */
function textoDoContato($valor): ?string {
    if (!is_string($valor)) {
        return null;
    }
    $texto = str_replace(["\r\n", "\r"], "\n", $valor);
    return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $texto));
}

/**
 * Campo opcional de uma linha: null quando não veio ou veio vazio; false
 * quando não é texto ou passa do tamanho.
 */
function opcionalDoContato(array $dados, string $campo, int $maximo) {
    if (($dados[$campo] ?? null) === null) {
        return null;
    }
    $valor = linhaDoContato($dados[$campo]);
    if ($valor === null || mb_strlen($valor) > $maximo) {
        return false;
    }
    return $valor === '' ? null : $valor;
}

/**
 * Os campos do formulário, conferidos e arrumados (o e-mail em
 * minúsculas, o telefone só com os dígitos). O campo com erro vai junto,
 * para o site destacá-lo.
 *
 * @return array{0: ?array, 1: ?string, 2: ?string} [contato, mensagem de erro, campo com erro]
 */
function lerContatoComercial(array $dados): array {
    $nome = linhaDoContato($dados['nome'] ?? null) ?? '';
    if (mb_strlen($nome) < 2 || mb_strlen($nome) > 120) {
        return [null, 'Informe o seu nome (de 2 a 120 caracteres).', 'nome'];
    }

    $email = mb_strtolower(linhaDoContato($dados['email'] ?? null) ?? '');
    if (!emailValido($email) || mb_strlen($email) > 150) {
        return [null, 'Informe um e-mail válido para a resposta (até 150 caracteres).', 'email'];
    }

    $telefone = opcionalDoContato($dados, 'telefone', 30);
    if ($telefone !== null) {
        $digitos = $telefone === false ? '' : (string) preg_replace('/\D/', '', $telefone);
        if (strlen($digitos) < 10 || strlen($digitos) > 11) {
            return [null, 'Telefone inválido: informe o DDD e o número (10 ou 11 dígitos), ou deixe em branco.', 'telefone'];
        }
        $telefone = $digitos;
    }

    $escola = opcionalDoContato($dados, 'escola', 150);
    if ($escola === false) {
        return [null, 'O nome da escola ou instituição pode ter até 150 caracteres.', 'escola'];
    }

    $cargo = opcionalDoContato($dados, 'cargo', 80);
    if ($cargo === false) {
        return [null, 'O cargo pode ter até 80 caracteres.', 'cargo'];
    }

    $mensagem = textoDoContato($dados['mensagem'] ?? null) ?? '';
    if (mb_strlen($mensagem) < 10 || mb_strlen($mensagem) > 2000) {
        return [null, 'Escreva a mensagem com 10 a 2000 caracteres.', 'mensagem'];
    }

    // LGPD: só guardamos e respondemos com a autorização marcada no formulário.
    if (($dados['consentimento'] ?? null) !== true) {
        return [null, MENSAGEM_CONTATO_SEM_CONSENTIMENTO, 'consentimento'];
    }

    return [[
        'nome'     => $nome,
        'email'    => $email,
        'telefone' => $telefone,
        'escola'   => $escola,
        'cargo'    => $cargo,
        'mensagem' => $mensagem,
    ], null, null];
}

/** O campo escondido "site" veio preenchido: quem mandou foi um robô. */
function contatoPareceRobo(array $dados): bool {
    $site = $dados['site'] ?? null;
    return $site !== null && !(is_string($site) && trim($site) === '');
}

/** Já chegou mensagem demais (da mesma rede na última hora, ou de todo mundo no último dia)? */
function contatoPassouDoLimite(int $daRedeNaUltimaHora, int $noUltimoDia): bool {
    return $daRedeNaUltimaHora >= CONTATOS_POR_REDE_POR_HORA || $noUltimoDia >= CONTATOS_POR_DIA;
}

/**
 * IP de quem mandou a mensagem, para o limite por rede (função pura).
 *
 * O X-Forwarded-For só vale com CONFIAR_PROXY=1, ligado no Render (a API
 * fica atrás do balanceador, e o REMOTE_ADDR é o do balanceador): aí vale
 * o ÚLTIMO endereço do cabeçalho, o que o balanceador acrescentou. O
 * proxy do Render acrescenta ao X-Forwarded-For que chegou em vez de
 * trocá-lo, então o começo do cabeçalho pode ter sido escrito pelo
 * próprio visitante para escapar do limite (o mesmo critério do limite de
 * login, helpers/tentativas.php). Sem a variável - XAMPP, Docker local,
 * qualquer servidor exposto direto -, o cabeçalho é ignorado; vale o
 * REMOTE_ADDR.
 */
function ipDoVisitante(array $servidor, bool $confiarProxy): string {
    if ($confiarProxy) {
        $partes = array_map('trim', explode(',', (string) ($servidor['HTTP_X_FORWARDED_FOR'] ?? '')));
        $ultimo = end($partes);
        if (is_string($ultimo) && filter_var($ultimo, FILTER_VALIDATE_IP)) {
            return $ultimo;
        }
    }
    return (string) ($servidor['REMOTE_ADDR'] ?? '0.0.0.0');
}

function confiarNoProxy(): bool {
    return trim((string) getenv('CONFIAR_PROXY')) === '1';
}

/**
 * Hash do IP para o limite por rede: HMAC-SHA256 com uma chave derivada da
 * JWT_SECRET_KEY só para este fim. Sem a chave, que não está no banco, o
 * hash não volta a ser um IP (são só 2^32 endereços IPv4); e o mesmo IP
 * não dá o mesmo hash aqui e no limite de login (tb_tentativa_login).
 */
function hashDoIpDoContato(string $ip, string $segredo): string {
    return hash_hmac('sha256', $ip, hash('sha256', 'biofrequencia:contato-comercial:' . $segredo));
}

/** Assunto, texto e HTML do aviso à equipe do sistema (função pura). */
function mensagemDoContatoComercial(array $contato, string $linkDaLista): array {
    $assunto = "Novo contato pelo site: {$contato['nome']}";
    $dados = [
        "Nome: {$contato['nome']}",
        "E-mail: {$contato['email']}",
        'Telefone: ' . ($contato['telefone'] !== null ? telefoneDeContatoBr($contato['telefone']) : 'não informado'),
        'Escola ou instituição: ' . ($contato['escola'] ?? 'não informada'),
        'Cargo: ' . ($contato['cargo'] ?? 'não informado'),
    ];
    $abertura = 'Chegou uma mensagem pelo formulário de contato do site.';
    $responder = 'Para responder, responda a este e-mail: a resposta vai para quem escreveu.';
    $texto = "$abertura\n\n" . implode("\n", $dados) . "\n\nMensagem:\n{$contato['mensagem']}\n\n$responder\nTodos os contatos: $linkDaLista\n\nEquipe BioFrequência";
    // No HTML, cada parágrafo da mensagem vira um <p> (htmlDoEmail escapa tudo).
    $paragrafos = array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/', $contato['mensagem']) ?: [])));
    $html = htmlDoEmail([$abertura, ...$dados, 'Mensagem:', ...$paragrafos], 'Ver todos os contatos', $linkDaLista, $responder);
    return [$assunto, $texto, $html];
}

/**
 * Avisa a equipe do sistema (ADMIN_EMAILS) do contato novo, pelo remetente
 * do sistema e com "responder para" o e-mail de quem escreveu. É um extra:
 * sem provedor de e-mail, ou se ele recusar, a mensagem continua gravada e
 * aparece em Administração > Contatos.
 */
function avisarEquipeDoContato(array $contato): void {
    if (!emailConfigurado()) {
        return;
    }
    [$assunto, $texto, $html] = mensagemDoContatoComercial($contato, urlDoSite() . '/admin?aba=contatos');
    foreach (array_unique(emailsAdministradores()) as $destino) {
        try {
            [$resultado] = enviarEmailDetalhado($destino, $assunto, $texto, $html, null, $contato['email']);
            if ($resultado === ENVIO_FALHOU) {
                error_log('[BioFrequenciaApi] aviso de contato comercial não enviado (provedor recusou)');
            }
        } catch (Throwable $erro) {
            error_log('[BioFrequenciaApi] aviso de contato comercial não enviado: ' . $erro->getMessage());
        }
    }
}
