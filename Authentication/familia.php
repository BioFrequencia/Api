<?php

require_once __DIR__ . "/../config/config.php";
require_once __DIR__ . "/../vendor/autoload.php";
require_once __DIR__ . "/../database/conexao.php";
require_once __DIR__ . "/../helpers/familia.php";
// Só pelo obterCabecalhoAuthorization: o autenticar() da equipe nunca é chamado aqui.
require_once __DIR__ . "/Authentication.php";

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\ExpiredException;

/**
 * Autenticação do app BioFrequência Família (helpers/familia.php).
 *
 * O token da família é assinado com uma chave derivada da JWT_SECRET_KEY
 * só para ele e leva "escopo": "familia": o autenticar() da equipe recusa
 * esse token, e autenticarFamilia() recusa o da equipe. O token leva só o
 * id da sessão (tb_sessao_familia); o CPF e o e-mail do login ficam no banco.
 */

const ESCOPO_TOKEN_FAMILIA = 'familia';

function chaveDoTokenFamilia(): string {
    return hash_hmac('sha256', 'biofrequencia:token-familia', JWT_SECRET_KEY);
}

function criarTokenFamilia(string $idSessao, int $duracaoSegundos): string {
    return JWT::encode([
        "iss"    => "biofrequencia-api",
        "aud"    => "biofrequencia-familia",
        "escopo" => ESCOPO_TOKEN_FAMILIA,
        "iat"    => time(),
        "exp"    => time() + $duracaoSegundos,
        "sub"    => $idSessao,
        "sid"    => $idSessao,
    ], chaveDoTokenFamilia(), 'HS256');
}

/**
 * Confere o token do app da família e devolve a sessão: { id_sessao, cpf, chave_email }.
 * Encerra com 401 quando o token não vem, não é da família, venceu, a
 * sessão foi encerrada ou nenhum cadastro tem mais o CPF e o e-mail que
 * receberam o código (aí a sessão é encerrada também). Não confere a
 * escola: cada endpoint confere os cadastros e as escolas liberadas a cada
 * requisição (exigirCadastrosDaFamilia).
 */
function autenticarFamilia(): array {
    global $conexao;
    if (!preg_match('/Bearer\s+(\S+)/', obterCabecalhoAuthorization(), $partes)) {
        enviarErro("Entre com o seu CPF para continuar.", 401);
    }
    try {
        $token = JWT::decode($partes[1], new Key(chaveDoTokenFamilia(), 'HS256'));
    } catch (ExpiredException $erro) {
        enviarErro("Sessão expirada. Entre de novo.", 401);
    } catch (Throwable $erro) {
        enviarErro("Token inválido ou expirado", 401);
    }
    $idSessao = $token->sid ?? null;
    if (($token->escopo ?? null) !== ESCOPO_TOKEN_FAMILIA || !is_string($idSessao) || preg_match('/^[0-9a-f]{32}$/', $idSessao) !== 1) {
        enviarErro("Token inválido ou expirado", 401);
    }
    try {
        $sessao = sessaoFamiliaAberta($conexao, $idSessao);
        if ($sessao !== null && !emailDaSessaoFamiliaCadastrado($conexao, $sessao['cpf'], $sessao['chave_email'])) {
            encerrarSessaoFamilia($conexao, $idSessao);
            $sessao = null;
        }
    } catch (PDOException $erro) {
        enviarErro("Erro no servidor ao conferir a sessão.", 500, $erro);
    }
    if ($sessao === null) {
        enviarErro("Sessão encerrada. Entre de novo.", 401);
    }
    return ['id_sessao' => $idSessao] + $sessao;
}
