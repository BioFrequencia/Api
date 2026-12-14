<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/assistenteIa.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Se a escola de quem está logado pode usar o Assistente BioFrequência
 * agora, para a tela decidir o que mostrar:
 *
 *   {} -> { disponivel, motivo: null | "ia_desligada" | "recurso_do_plano_pro" | "limite_diario",
 *           mensagem (null quando disponível), perguntas_restantes_hoje, limite_diario,
 *           pode_gerenciar, sugestoes: [perguntas de exemplo],
 *           conversa_guardada (false sem BIOMETRIA_CHAVE), dias_da_conversa }
 */
$idCoordenacao = autenticar();
$conta = contaDaCoordenacao($conexao, $idCoordenacao);
$gestao = $conta['papel'] === 'gestor';

try {
    $situacao = situacaoDoAssistenteNoBanco($conexao, $conta['id_escola']);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar o assistente.", 500, $erro);
}
enviarSucesso("Situação do assistente.", $situacao + [
    'mensagem' => $situacao['motivo'] === null ? null : mensagemDoAssistente($situacao['motivo'], $gestao),
    'limite_diario' => limiteDiarioDaIa(),
    'pode_gerenciar' => $gestao,
    'sugestoes' => IA_SUGESTOES,
    'conversa_guardada' => chaveBiometria() !== null,
    'dias_da_conversa' => IA_CONVERSA_DIAS,
]);
