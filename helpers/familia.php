<?php
require_once __DIR__ . '/validacao.php';
require_once __DIR__ . '/validacaoResponsavel.php';
require_once __DIR__ . '/plano.php';
require_once __DIR__ . '/conta.php';
require_once __DIR__ . '/sessao.php';
require_once __DIR__ . '/emailConta.php';
require_once __DIR__ . '/contatoComercial.php';

/**
 * App BioFrequência Família (migração 023, docs/APP-FAMILIA.md): os
 * responsáveis veem, só para leitura, as entradas, as entradas atrasadas,
 * as saídas antecipadas e os avisos dos próprios filhos.
 *
 * Quem é o responsável: o CPF e o e-mail que recebeu o código. Cada escola
 * tem o próprio cadastro dele (tb_responsavel.id_escola, migração 018) e
 * grava ali o CPF e o e-mail que quiser, sem conferência. Por isso a sessão
 * vale só para os cadastros com o mesmo CPF E o mesmo e-mail do login: um
 * e-mail errado numa escola não abre os filhos das outras. Ainda assim, só
 * os das escolas liberadas e só os alunos vinculados a esses cadastros na
 * mesma escola (LGPD: dados de menores).
 *
 * Escola liberada: com a cobrança ligada, só o Pro com o acesso liberado;
 * com ela desligada, só com FAMILIA_ATIVA=1 (padrão: desligado). Conferido
 * a cada requisição, nunca guardado na sessão.
 *
 * A autenticação é própria (Authentication/familia.php): o token da
 * família não vale nos endpoints da equipe da escola, nem o da equipe
 * aqui, e o bloqueio da escola sem plano (helpers/acesso.php) não passa
 * por estes endpoints - a regra deles é a escola liberada.
 */

const VALIDADE_CODIGO_FAMILIA_SEGUNDOS = 600;
const TENTATIVAS_POR_CODIGO_FAMILIA = 5;
const ESPERA_ENTRE_CODIGOS_SEGUNDOS = 60;
const CODIGOS_POR_CPF_POR_HORA = 5;
const CODIGOS_POR_REDE_POR_HORA = 20;
/** Sessão do app sem "manter conectado": 1 dia. Com ele: 30 dias (como o "Lembrar de mim" da equipe). */
const DURACAO_SESSAO_FAMILIA = 60 * 60 * 24;
const DURACAO_SESSAO_FAMILIA_LEMBRAR = DURACAO_SESSAO_LEMBRAR;
const DIAS_PADRAO_REGISTROS_FAMILIA = 30;
const DIAS_MAXIMOS_REGISTROS_FAMILIA = 366;
const TIPOS_REGISTRO_FAMILIA = ['presenca', 'entrada_atrasada', 'saida_antecipada'];

/** A mesma resposta exista o CPF ou não: o pedido não revela quem está cadastrado. */
const MENSAGEM_CODIGO_FAMILIA = 'Se o CPF estiver cadastrado, enviamos um código para o e-mail informado à escola.';
/** A mesma recusa para código errado, vencido, já usado, esgotado ou CPF sem código. */
const MENSAGEM_CODIGO_FAMILIA_INVALIDO = 'Código inválido ou vencido. Confira o código ou peça um novo.';
const MENSAGEM_FAMILIA_INDISPONIVEL = 'O BioFrequência Família não está disponível para a escola dos seus filhos no momento. Fale com a escola.';

/** Expressão SQL do CPF só com dígitos (a mesma do índice ix_responsavel_cpf_digitos). */
function sqlCpfDoResponsavel(string $tabela = 'r'): string {
    return "regexp_replace(COALESCE($tabela.cpf_responsavel, ''), '[^0-9]', '', 'g')";
}

// ---------------------------------------------------------------- regras (funções puras)

function familiaAtivaSemCobranca(): bool {
    return valorLigado(getenv('FAMILIA_ATIVA'));
}

/**
 * A escola está liberada para o app (função pura). Com a cobrança ligada:
 * acesso liberado e plano efetivo Pro. Desligada: só com FAMILIA_ATIVA.
 */
function familiaLiberada(bool $cobrancaAtiva, bool $familiaAtiva, ?string $acesso, ?string $planoEfetivo): bool {
    if (!$cobrancaAtiva) {
        return $familiaAtiva;
    }
    return $acesso === 'liberado' && $planoEfetivo === 'pro';
}

/** O CPF só com dígitos, ou null se não for um CPF válido. */
function cpfDaFamilia($cpf): ?string {
    return is_string($cpf) && cpfValido($cpf) ? somenteDigitos($cpf) : null;
}

function codigoFamiliaValido($codigo): bool {
    return is_string($codigo) && preg_match('/^\d{6}$/', $codigo) === 1;
}

function gerarCodigoFamilia(): string {
    return sprintf('%06d', random_int(0, 999999));
}

function segredoDaFamilia(): string {
    return defined('JWT_SECRET_KEY') ? (string) JWT_SECRET_KEY : '';
}

/** HMAC do CPF: o banco nunca liga um pedido de código a um CPF sem a chave da API. */
function chaveDoCpfDaFamilia(string $cpf, string $segredo): string {
    return hash_hmac('sha256', 'familia-cpf|' . $cpf, $segredo);
}

/** HMAC do e-mail (minúsculo, sem espaços): o código e a sessão ficam presos ao e-mail que recebeu o código. */
function chaveDoEmailDaFamilia(string $email, string $segredo): string {
    return hash_hmac('sha256', 'familia-email|' . mb_strtolower(trim($email)), $segredo);
}

/** HMAC do código (são só 10^6 códigos: sem a chave, o hash não é revertido por força bruta). */
function hashDoCodigoFamilia(string $codigo, string $chaveCpf, string $chaveEmail, string $segredo): string {
    return hash_hmac('sha256', 'familia-codigo|' . $chaveCpf . '|' . $chaveEmail . '|' . $codigo, $segredo);
}

function chaveDaRedeDaFamilia(string $ip, string $segredo): string {
    return hash_hmac('sha256', 'familia-rede|' . $ip, $segredo);
}

/**
 * Segundos até poder pedir outro código, ou null (função pura). Valem a
 * espera de 1 minuto entre pedidos do mesmo CPF, 5 pedidos por CPF e 20
 * por rede em 1 hora. Conta todo pedido, exista o CPF ou não.
 *
 * @param int[] $idadesCpf  há quantos segundos foi cada pedido com o CPF
 * @param int[] $idadesRede há quantos segundos foi cada pedido da rede
 */
function esperaParaNovoCodigo(array $idadesCpf, array $idadesRede): ?int {
    $espera = null;
    $naHora = fn(array $idades) => array_values(array_filter($idades, fn($idade) => $idade >= 0 && $idade < 3600));
    $cpf = $naHora($idadesCpf);
    $rede = $naHora($idadesRede);
    if ($cpf !== [] && min($cpf) < ESPERA_ENTRE_CODIGOS_SEGUNDOS) {
        $espera = ESPERA_ENTRE_CODIGOS_SEGUNDOS - min($cpf);
    }
    foreach ([[$cpf, CODIGOS_POR_CPF_POR_HORA], [$rede, CODIGOS_POR_REDE_POR_HORA]] as [$idades, $limite]) {
        if (count($idades) < $limite) {
            continue;
        }
        sort($idades);
        // Libera quando o pedido que completou o limite sai da janela de 1 hora.
        $espera = max($espera ?? 0, 3600 - $idades[$limite - 1]);
    }
    return $espera;
}

function mensagemDeEsperaDoCodigo(int $segundos): string {
    if ($segundos <= ESPERA_ENTRE_CODIGOS_SEGUNDOS) {
        return 'Acabamos de receber um pedido de código. Espere 1 minuto antes de pedir outro.';
    }
    $minutos = (int) ceil($segundos / 60);
    return "Muitos pedidos de código. Por segurança, espere $minutos minutos e tente de novo.";
}

/**
 * O que fazer com o código digitado (função pura). $linhas: os códigos
 * ainda não usados do último pedido do CPF, um por e-mail (id_codigo,
 * chave_email, codigo_hash, tentativas, vencido). As tentativas valem para
 * o pedido inteiro: cada erro conta em todos eles.
 * ['valido', a linha do e-mail que recebeu o código] | ['errado', null]
 * (conta a tentativa) | ['recusado', null] (sem código, vencido ou esgotado).
 */
function resultadoDoCodigoFamilia(array $linhas, string $codigo, string $chaveCpf, string $segredo): array {
    $vivas = array_filter($linhas, fn(array $linha) => !valorBooleano($linha['vencido'] ?? true)
        && (int) $linha['tentativas'] < TENTATIVAS_POR_CODIGO_FAMILIA);
    if ($vivas === []) {
        return ['recusado', null];
    }
    foreach ($vivas as $linha) {
        if (hash_equals((string) $linha['codigo_hash'], hashDoCodigoFamilia($codigo, $chaveCpf, (string) $linha['chave_email'], $segredo))) {
            return ['valido', $linha];
        }
    }
    return ['errado', null];
}

/**
 * Um código diferente para cada e-mail (função pura): cada um entra só com
 * o próprio. @param string[] $emails @return array<string, string> e-mail => código
 */
function codigosPorEmailDaFamilia(array $emails): array {
    $codigos = [];
    foreach ($emails as $email) {
        do {
            $codigo = gerarCodigoFamilia();
        } while (in_array($codigo, $codigos, true));
        $codigos[$email] = $codigo;
    }
    return $codigos;
}

/** Assunto, texto e HTML do e-mail com o código (função pura). */
function mensagemDoCodigoFamilia(string $nome, string $codigo): array {
    $ola = trim($nome) !== '' ? 'Olá, ' . primeiroNome($nome) . '!' : 'Olá!';
    $assunto = 'Seu código de acesso ao BioFrequência Família';
    $pedido = 'Use este código para entrar no app BioFrequência Família:';
    $validade = 'O código vale por ' . intdiv(VALIDADE_CODIGO_FAMILIA_SEGUNDOS, 60) . ' minutos e só funciona uma vez.';
    $cuidado = 'Não passe este código para ninguém: nem a escola nem a equipe do BioFrequência pedem o código.';
    $ignorar = 'Se não foi você que pediu, ignore este e-mail: ninguém entra sem o código.';
    $texto = "$ola\n\n$pedido\n\n$codigo\n\n$validade $cuidado\n\n$ignorar\n\nEquipe BioFrequência";
    $e = fn(string $valor) => htmlspecialchars($valor, ENT_QUOTES, 'UTF-8');
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#211f2b;max-width:520px">'
        . '<p>' . $e($ola) . '</p><p>' . $e($pedido) . '</p>'
        . '<p style="font-size:28px;font-weight:bold;letter-spacing:6px;color:#452ff6">' . $e($codigo) . '</p>'
        . '<p>' . $e("$validade $cuidado") . '</p>'
        . '<p style="color:#6b6f77;font-size:13px">' . $e($ignorar) . '</p>'
        . '<p>Equipe BioFrequência</p></div>';
    return [$assunto, $texto, $html];
}

/** Página e tamanho da página (padrão 20, no máximo 100). Função pura. */
function paginacaoDaFamilia(array $dados): array {
    $pagina = max(1, (int) ($dados['pagina'] ?? 1));
    $porPagina = max(1, min(100, (int) ($dados['por_pagina'] ?? 20)));
    return [$pagina, $porPagina, ($pagina - 1) * $porPagina];
}

/**
 * O período dos registros (função pura): { inicio?, fim? } em AAAA-MM-DD,
 * no calendário da escola. Padrão: os últimos 30 dias até hoje; no máximo
 * 366 dias. @return array{0: ?string, 1: ?string, 2: ?string} [início, fim, erro]
 */
function periodoDosRegistrosFamilia($periodo, string $hoje): array {
    if ($periodo !== null && !is_array($periodo)) {
        return [null, null, 'Informe o período como { inicio, fim }, no formato AAAA-MM-DD.'];
    }
    $fim = $periodo['fim'] ?? $hoje;
    if (!dataIsoValida($fim)) {
        return [null, null, 'Informe o período no formato AAAA-MM-DD.'];
    }
    $inicio = $periodo['inicio'] ?? (new DateTimeImmutable($fim))->modify('-' . (DIAS_PADRAO_REGISTROS_FAMILIA - 1) . ' days')->format('Y-m-d');
    if (!dataIsoValida($inicio)) {
        return [null, null, 'Informe o período no formato AAAA-MM-DD.'];
    }
    if ($inicio > $fim) {
        return [null, null, 'A data inicial não pode ser depois da final.'];
    }
    if ((new DateTimeImmutable($inicio))->diff(new DateTimeImmutable($fim))->days >= DIAS_MAXIMOS_REGISTROS_FAMILIA) {
        return [null, null, 'Escolha um período de até ' . DIAS_MAXIMOS_REGISTROS_FAMILIA . ' dias.'];
    }
    return [$inicio, $fim, null];
}

/** Um momento do banco (UTC) para o app: data e hora no fuso da escola e o instante em ISO 8601. Função pura. */
function momentoParaFamilia(string $momentoUtc): array {
    $utc = new DateTimeImmutable($momentoUtc, new DateTimeZone('UTC'));
    $local = $utc->setTimezone(fusoEscola());
    return ['data' => $local->format('Y-m-d'), 'hora' => $local->format('H:i'), 'momento' => $utc->format('Y-m-d\TH:i:s\Z')];
}

/** O texto do aviso: o que foi marcado como enviado pelo link wa.me guarda o link, e o app mostra a mensagem. Função pura. */
function textoDoAvisoFamilia(string $mensagem): string {
    if (str_starts_with($mensagem, 'https://wa.me/')) {
        parse_str((string) parse_url($mensagem, PHP_URL_QUERY), $parametros);
        if (is_string($parametros['text'] ?? null)) {
            return $parametros['text'];
        }
    }
    return $mensagem;
}

// ---------------------------------------------------------------- banco

/** A escola está liberada para o app hoje (guardado durante a requisição). */
function escolaLiberadaParaFamilia(PDO $conexao, int $idEscola): bool {
    static $porEscola = [];
    if (!array_key_exists($idEscola, $porEscola)) {
        $porEscola[$idEscola] = cobrancaAtiva()
            ? familiaLiberada(true, false, acessoDaEscolaNoBanco($conexao, $idEscola)['acesso'], planoEfetivoNoBanco($conexao, $idEscola))
            : familiaLiberada(false, familiaAtivaSemCobranca(), null, null);
    }
    return $porEscola[$idEscola];
}

/**
 * Os cadastros do responsável que valem no app: o mesmo CPF, das escolas
 * liberadas e com algum aluno ativo vinculado na mesma escola. Do mais
 * novo ao mais antigo.
 *
 * $chaveEmail: o e-mail da sessão (chaveDoEmailDaFamilia) - só os cadastros
 * com esse e-mail, conferido a cada requisição (a escola que corrige o
 * e-mail corta o acesso na hora). null só no pedido do código, que precisa
 * de todos os e-mails para mandar um código a cada um.
 *
 * @return array<int, array{id_responsavel: int, id_escola: int, nome_responsavel: string, email: ?string, nome_escola: string, municipio: ?string}>
 */
function cadastrosDaFamilia(PDO $conexao, string $cpf, ?string $chaveEmail): array {
    $stmt = $conexao->prepare("
        SELECT r.id_responsavel, r.id_escola, COALESCE(r.nome_responsavel, '') AS nome_responsavel,
               NULLIF(trim(COALESCE(r.email_responsavel, '')), '') AS email, e.nome_escola, e.municipio
        FROM tb_responsavel r
        JOIN tb_escola e ON e.id_escola = r.id_escola
        WHERE " . sqlCpfDoResponsavel() . " = ?
          AND EXISTS (SELECT 1 FROM tb_aluno_responsavel ar
                        JOIN tb_aluno a ON a.id_aluno = ar.id_aluno
                        JOIN tb_sala s ON s.id_sala = a.id_sala
                       WHERE ar.id_responsavel = r.id_responsavel AND s.id_escola = r.id_escola AND a.situacao_aluno = 'ativo')
        ORDER BY r.id_responsavel DESC
    ");
    $stmt->execute([$cpf]);
    $segredo = segredoDaFamilia();
    $cadastros = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        if ($chaveEmail !== null && ($linha['email'] === null || !hash_equals($chaveEmail, chaveDoEmailDaFamilia($linha['email'], $segredo)))) {
            continue;
        }
        if (escolaLiberadaParaFamilia($conexao, (int) $linha['id_escola'])) {
            $linha['id_responsavel'] = (int) $linha['id_responsavel'];
            $linha['id_escola'] = (int) $linha['id_escola'];
            $cadastros[] = $linha;
        }
    }
    return $cadastros;
}

/** Os cadastros da sessão que valem no app, ou 403 "familia_indisponivel" quando não sobra nenhum. */
function exigirCadastrosDaFamilia(PDO $conexao, array $sessao): array {
    try {
        $cadastros = cadastrosDaFamilia($conexao, $sessao['cpf'], $sessao['chave_email']);
    } catch (PDOException $erro) {
        enviarErro("Erro no servidor ao carregar os dados da família.", 500, $erro);
    }
    if ($cadastros === []) {
        enviarErro(MENSAGEM_FAMILIA_INDISPONIVEL, 403, null, ['codigo' => 'familia_indisponivel']);
    }
    return $cadastros;
}

/** As escolas dos cadastros para o app (uma vez cada). Função pura. */
function escolasParaFamilia(array $cadastros): array {
    $escolas = [];
    foreach ($cadastros as $cadastro) {
        $escolas[$cadastro['id_escola']] ??= [
            'id_escola'   => $cadastro['id_escola'],
            'nome_escola' => $cadastro['nome_escola'],
            'municipio'   => $cadastro['municipio'],
        ];
    }
    return array_values($escolas);
}

/** ids e "?, ?" dos cadastros, para o IN das consultas: só eles valem, nunca o CPF sozinho. */
function responsaveisDosCadastros(array $cadastros): array {
    $ids = array_values(array_unique(array_column($cadastros, 'id_responsavel')));
    return [$ids, implode(', ', array_fill(0, count($ids), '?'))];
}

/** Os alunos ativos vinculados aos cadastros da sessão ($cadastros), na escola de cada cadastro. Com $idAluno, só ele. */
function alunosDaFamilia(PDO $conexao, array $cadastros, ?int $idAluno = null): array {
    [$ids, $marcadores] = responsaveisDosCadastros($cadastros);
    $stmt = $conexao->prepare("
        SELECT a.id_aluno, a.nome_aluno, s.id_sala, s.nome_sala AS turma, s.periodo_sala AS periodo,
               s.id_escola, e.nome_escola AS escola, MIN(ar.parentesco) AS parentesco
        FROM tb_responsavel r
        JOIN tb_aluno_responsavel ar ON ar.id_responsavel = r.id_responsavel
        JOIN tb_aluno a ON a.id_aluno = ar.id_aluno
        JOIN tb_sala s ON s.id_sala = a.id_sala AND s.id_escola = r.id_escola
        JOIN tb_escola e ON e.id_escola = s.id_escola
        WHERE r.id_responsavel IN ($marcadores) AND a.situacao_aluno = 'ativo'
          AND (?::int IS NULL OR a.id_aluno = ?::int)
        GROUP BY a.id_aluno, a.nome_aluno, s.id_sala, s.nome_sala, s.periodo_sala, s.id_escola, e.nome_escola
        ORDER BY a.nome_aluno, a.id_aluno
    ");
    $stmt->execute(array_merge($ids, [$idAluno, $idAluno]));
    return array_map(function (array $linha): array {
        foreach (['id_aluno', 'id_sala', 'id_escola'] as $campo) {
            $linha[$campo] = (int) $linha[$campo];
        }
        return $linha;
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function criarSessaoFamilia(PDO $conexao, string $cpf, string $chaveEmail, bool $lembrar, int $duracaoSegundos, ?string $userAgent): string {
    $idSessao = bin2hex(random_bytes(16));
    // lembrar vai como texto 'true'/'false' (ver helpers/registroEvento.php).
    $conexao->prepare("
        INSERT INTO tb_sessao_familia (id_sessao, cpf_responsavel, chave_email, dispositivo, lembrar, expira_em)
        VALUES (?, ?, ?, ?, ?, NOW() + make_interval(secs => ?))
    ")->execute([$idSessao, $cpf, $chaveEmail, mb_substr(descreverDispositivo($userAgent, 'site'), 0, 120), $lembrar ? 'true' : 'false', $duracaoSegundos]);
    return $idSessao;
}

/** O CPF e o e-mail (HMAC) da sessão ainda aberta, ou null (encerrada, vencida ou inexistente). */
function sessaoFamiliaAberta(PDO $conexao, string $idSessao): ?array {
    $stmt = $conexao->prepare("
        SELECT cpf_responsavel, chave_email, ultimo_acesso < NOW() - INTERVAL '5 minutes' AS desatualizada
        FROM tb_sessao_familia
        WHERE id_sessao = ? AND encerrada_em IS NULL AND expira_em > NOW()
    ");
    $stmt->execute([$idSessao]);
    $linha = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$linha) {
        return null;
    }
    if (valorBooleano($linha['desatualizada'])) {
        $conexao->prepare("UPDATE tb_sessao_familia SET ultimo_acesso = NOW() WHERE id_sessao = ?")->execute([$idSessao]);
    }
    return ['cpf' => (string) $linha['cpf_responsavel'], 'chave_email' => (string) $linha['chave_email']];
}

/**
 * Algum cadastro (em qualquer escola) ainda tem o CPF e o e-mail da sessão?
 * Se a escola corrigiu o e-mail, trocou o CPF ou apagou o cadastro, a
 * sessão aberta por aquele e-mail deixa de valer.
 */
function emailDaSessaoFamiliaCadastrado(PDO $conexao, string $cpf, string $chaveEmail): bool {
    $stmt = $conexao->prepare("
        SELECT NULLIF(trim(COALESCE(r.email_responsavel, '')), '') AS email
        FROM tb_responsavel r
        WHERE " . sqlCpfDoResponsavel() . " = ?
    ");
    $stmt->execute([$cpf]);
    $segredo = segredoDaFamilia();
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
        if ($email !== null && hash_equals($chaveEmail, chaveDoEmailDaFamilia($email, $segredo))) {
            return true;
        }
    }
    return false;
}

function encerrarSessaoFamilia(PDO $conexao, string $idSessao): void {
    $conexao->prepare("UPDATE tb_sessao_familia SET encerrada_em = NOW() WHERE id_sessao = ? AND encerrada_em IS NULL")->execute([$idSessao]);
}
