<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/avisos.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Escola › Envio de avisos: por onde os avisos às famílias saem e como.
 *
 *   {} -> { canais: { email: bool, whatsapp: bool },
 *           envio_automatico: bool, motivo_envio_manual: ?{codigo, texto},
 *           plano_efetivo: "basico"|"pro", cobranca_ativa: bool,
 *           email_respostas: ?string, pode_editar: bool }
 *
 * canais: se o e-mail e o número de WhatsApp do BioFrequência estão
 * configurados no servidor (valem para todas as escolas; nenhuma escola
 * cadastra provedor, chave ou número). envio_automatico false (Básico,
 * com a cobrança ligada): os avisos esperam em Notificações até alguém da
 * escola clicar "Enviar". email_respostas: o e-mail de contato da escola,
 * que vai como "responder para".
 *
 * Toda conta da escola vê; só a gestão altera o e-mail para respostas.
 */
$idCoordenacao = autenticar();
$conta = contaDaCoordenacao($conexao, $idCoordenacao);

try {
    $plano = planoDaEscola($conexao, $conta['id_escola']);
    $busca = $conexao->prepare("SELECT email_contato FROM tb_escola WHERE id_escola = ?");
    $busca->execute([$conta['id_escola']]);
    $emailRespostas = trim((string) $busca->fetchColumn());
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar o envio de avisos.", 500, $erro);
}
enviarSucesso("Envio de avisos carregado.", [
    'canais' => provedoresConfigurados(),
    'envio_automatico' => $plano['recursos']['envio_automatico'],
    'motivo_envio_manual' => $plano['motivo_envio_manual'],
    'plano_efetivo' => $plano['plano_efetivo'],
    'cobranca_ativa' => $plano['cobranca_ativa'],
    'email_respostas' => $emailRespostas === '' ? null : $emailRespostas,
    'pode_editar' => $conta['papel'] === 'gestor',
]);
