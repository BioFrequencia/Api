<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/avisos.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Escola › Envio automático: os canais próprios da escola (e-mail e
 * WhatsApp) e, sem eles, por onde os avisos saem hoje. Nenhum segredo: da
 * chave só o final.
 *
 *   {} -> { canais: { email: ?{...}, whatsapp: ?{...} },
 *           sistema: { email: bool, whatsapp: bool },
 *           envio_automatico: bool, motivo_envio_manual: ?{codigo, texto},
 *           plano_efetivo: "basico"|"pro", cobranca_ativa: bool,
 *           chave_servidor: bool, pode_editar: bool }
 *
 * envio_automatico false (plano Básico, com a cobrança ligada): os canais
 * ficam guardados, mas os avisos saem pelos links (wa.me e mailto:) - o
 * motivo vem em motivo_envio_manual (ex.: "Plano Básico: envio manual.").
 *
 * Toda conta da escola vê; só a gestão altera.
 */
$idCoordenacao = autenticar();
$conta = contaDaCoordenacao($conexao, $idCoordenacao);

try {
    $canais = canaisDaEscolaParaTela($conexao, $conta['id_escola']);
    $plano = planoDaEscola($conexao, $conta['id_escola']);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar o envio automático.", 500, $erro);
}
enviarSucesso("Envio automático carregado.", [
    'canais' => $canais,
    'sistema' => provedoresConfigurados(),
    'envio_automatico' => $plano['recursos']['envio_automatico'],
    'motivo_envio_manual' => $plano['motivo_envio_manual'],
    'plano_efetivo' => $plano['plano_efetivo'],
    'cobranca_ativa' => $plano['cobranca_ativa'],
    // Sem a chave do servidor, a credencial não pode ser guardada cifrada.
    'chave_servidor' => chaveDosCanaisDeEnvio() !== null,
    'pode_editar' => $conta['papel'] === 'gestor',
]);
