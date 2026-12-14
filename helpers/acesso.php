<?php
require_once __DIR__ . '/resposta.php';
require_once __DIR__ . '/escola.php';
require_once __DIR__ . '/plano.php';

/**
 * O bloqueio da escola sem plano pago (COBRANCA_ATIVA ligada). As regras
 * de quando a escola está liberada ficam em helpers/plano.php
 * (acessoDaEscola); aqui fica onde elas valem.
 *
 * Bloqueia por padrão: autenticar() (Authentication/Authentication.php)
 * chama exigirAcessoDaEscola em TODA requisição com login, então um
 * endpoint novo já nasce bloqueado para a escola sem plano. Só os
 * endpoints da lista abaixo continuam abertos - os de que a escola
 * bloqueada precisa para entrar, ver o plano, pagar e pedir ajuda. Os
 * endpoints sem login (entrar, cadastro, esqueci a senha, confirmar
 * e-mail, aviso do Asaas, formulário do site, agendador) não passam por
 * aqui. Os do celular do aluno (assinados, sem login) passam por
 * exigirAcessoDaEscolaDoDispositivo.
 *
 * A equipe do sistema (ADMIN_EMAILS) nunca é bloqueada.
 */

/** Endpoints com login que a escola bloqueada ainda usa (caminho a partir da raiz da API). */
const ENDPOINTS_LIBERADOS_SEM_ASSINATURA = [
    // A conta: dados, sessão, senha e preferências.
    'conta/perfil.php',
    'conta/atualizarPerfil.php',
    'conta/alterarSenha.php',
    'conta/sair.php',
    'conta/renovarSessao.php',
    'conta/sessoes.php',
    'conta/encerrarSessao.php',
    'conta/preferencias.php',
    'conta/salvarPreferencias.php',
    // Os documentos legais: aceitar e ver os próprios aceites.
    'conta/aceitar.php',
    'conta/aceites.php',
    // O plano e o pagamento.
    'assinatura/situacao.php',
    'assinatura/assinar.php',
    'assinatura/trocarPlano.php',
    'assinatura/trocarCiclo.php',
    'assinatura/cancelar.php',
    // Pedir ajuda.
    'suporte/abrirChamado.php',
    'suporte/listarChamados.php',
    // Ver e apagar a própria conversa com o assistente (dado pessoal).
    'ia/conversa.php',
    'ia/limparConversa.php',
];

/**
 * Pastas inteiras liberadas: a área da equipe do sistema (cada endpoint
 * exige ADMIN_EMAILS) e os direitos dos titulares (LGPD: exportar,
 * anonimizar, pedidos e retenção valem também com a escola bloqueada).
 */
const PASTAS_LIBERADAS_SEM_ASSINATURA = ['admin/', 'lgpd/'];

/** O endpoint continua aberto para a escola bloqueada? null (desconhecido) nunca é. Função pura. */
function endpointLiberadoSemAssinatura(?string $caminho): bool {
    if ($caminho === null) {
        return false;
    }
    if (in_array($caminho, ENDPOINTS_LIBERADOS_SEM_ASSINATURA, true)) {
        return true;
    }
    foreach (PASTAS_LIBERADAS_SEM_ASSINATURA as $pasta) {
        if (str_starts_with($caminho, $pasta)) {
            return true;
        }
    }
    return false;
}

/** "C:/api/conta/perfil.php" dentro de "C:/api" -> "conta/perfil.php"; fora da raiz, null. Função pura. */
function caminhoDentroDaRaiz(string $arquivo, string $raiz): ?string {
    $arquivo = str_replace('\\', '/', $arquivo);
    $raiz = rtrim(str_replace('\\', '/', $raiz), '/') . '/';
    return $arquivo !== '' && str_starts_with($arquivo, $raiz) ? substr($arquivo, strlen($raiz)) : null;
}

/** O endpoint desta requisição, pelo arquivo que o servidor executou (nunca pela URL). */
function endpointDaRequisicao(): ?string {
    $arquivo = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $raiz = realpath(__DIR__ . '/..');
    return $arquivo === false || $raiz === false ? null : caminhoDentroDaRaiz($arquivo, $raiz);
}

/** O corpo do 403 "assinatura_necessaria" (função pura). */
function dadosDeAssinaturaNecessaria(array $acesso, bool $gestao): array {
    return [
        'codigo' => 'assinatura_necessaria',
        'acesso' => 'bloqueado',
        'motivo_acesso' => $acesso['motivo_acesso'],
        'pode_gerenciar' => $gestao,
    ];
}

/**
 * Encerra com 403 "assinatura_necessaria" quando a escola da conta está
 * bloqueada e o endpoint não é da lista. Com a cobrança desligada, nem lê
 * o banco.
 */
function exigirAcessoDaEscola(PDO $conexao, int $idCoordenacao): void {
    static $liberadas = [];
    if (!cobrancaAtiva() || isset($liberadas[$idCoordenacao]) || endpointLiberadoSemAssinatura(endpointDaRequisicao())) {
        return;
    }
    $conta = contaDaCoordenacao($conexao, $idCoordenacao);
    if ($conta['administrador']) {
        $liberadas[$idCoordenacao] = true;
        return;
    }
    try {
        $acesso = acessoDaEscolaNoBanco($conexao, $conta['id_escola']);
    } catch (PDOException $erro) {
        enviarErro("Erro no servidor ao conferir o plano da escola.", 500, $erro);
    }
    if ($acesso['acesso'] === 'liberado') {
        $liberadas[$idCoordenacao] = true;
        return;
    }
    $gestao = $conta['papel'] === 'gestor';
    enviarErro(mensagemDoAcesso($acesso, $gestao), 403, null, dadosDeAssinaturaNecessaria($acesso, $gestao));
}

/** O mesmo bloqueio para o celular do aluno (check-in e ocorrência assinados). */
function exigirAcessoDaEscolaDoDispositivo(PDO $conexao, int $idEscola): void {
    if (!cobrancaAtiva()) {
        return;
    }
    try {
        $acesso = acessoDaEscolaNoBanco($conexao, $idEscola);
    } catch (PDOException $erro) {
        enviarErro("Erro no servidor ao conferir o plano da escola.", 500, $erro);
    }
    if ($acesso['acesso'] === 'bloqueado') {
        enviarErro("O BioFrequência da sua escola está bloqueado no momento. Avise a coordenação da escola.", 403, null,
            dadosDeAssinaturaNecessaria($acesso, false));
    }
}

/**
 * Recurso só do Pro (ex.: o teste do canal próprio de envio): encerra com
 * 403 "recurso_do_plano_pro" quando a escola não tem envio automático.
 */
function exigirEnvioAutomaticoDoPlano(PDO $conexao, int $idEscola, bool $gestao): void {
    if (envioAutomaticoLiberado($conexao, $idEscola)) {
        return;
    }
    enviarErro(
        "O envio automático pelo e-mail e pelo WhatsApp da escola faz parte do plano Pro. "
            . ($gestao ? 'Para usar, troque para o Pro em Escola › Plano.' : 'Fale com a gestão da escola.'),
        403, null, ['codigo' => 'recurso_do_plano_pro']
    );
}

/**
 * Limite de contas ativas na equipe da escola pelo plano (Básico 5, Pro 15).
 * Vale onde uma conta passa a ficar ativa numa escola: encerra com 409
 * "limite_de_contas". Nunca desativa ninguém: a escola que já passou do
 * limite (ex.: voltou ao Básico) fica como está e só não ativa outras.
 * Só com a cobrança ligada; a equipe do sistema (ADMIN_EMAILS) não tem limite.
 */
function exigirVagaNaEquipe(PDO $conexao, int $idEscola, bool $administrador): void {
    if (!cobrancaAtiva() || $administrador) {
        return;
    }
    try {
        $emUso = $conexao->prepare("SELECT count(*) FROM tb_coordenacao WHERE id_escola = ? AND situacao = 'ativo'");
        $emUso->execute([$idEscola]);
        $limite = limiteDeContasAtingido(planoEfetivoNoBanco($conexao, $idEscola), (int) $emUso->fetchColumn());
    } catch (PDOException $erro) {
        enviarErro("Erro no servidor ao conferir o plano da escola.", 500, $erro);
    }
    if ($limite !== null) {
        enviarErro(mensagemDoLimiteDeContas($limite), 409, null, $limite);
    }
}

/** Endpoints que o software desktop usa mesmo fora do Pro (para mostrar o aviso do plano). */
const ENDPOINTS_DO_DESKTOP_SEM_PRO = ['conta/perfil.php', 'conta/sair.php', 'assinatura/situacao.php'];

const TEXTO_DESKTOP_SO_NO_PRO = 'O software desktop faz parte do plano Pro. Use o BioFrequência pelo site ou mude para o Pro em Escola › Plano.';

/** A requisição veio do software desktop (cabeçalho X-BioFrequencia-Cliente: desktop)? Função pura sobre $_SERVER. */
function requisicaoDoDesktop(array $servidor): bool {
    return mb_strtolower(trim((string) ($servidor['HTTP_X_BIOFREQUENCIA_CLIENTE'] ?? ''))) === 'desktop';
}

/** O software desktop é do Pro: encerra com 403 "recurso_do_plano_pro" fora dele (cobrança ligada, conta que não é da equipe do sistema). */
function exigirPlanoDoDesktop(PDO $conexao, int $idCoordenacao): void {
    if (!cobrancaAtiva() || !requisicaoDoDesktop($_SERVER) || in_array(endpointDaRequisicao(), ENDPOINTS_DO_DESKTOP_SEM_PRO, true)) {
        return;
    }
    $conta = contaDaCoordenacao($conexao, $idCoordenacao);
    if ($conta['administrador']) {
        return;
    }
    try {
        $plano = planoEfetivoNoBanco($conexao, $conta['id_escola']);
    } catch (PDOException $erro) {
        enviarErro("Erro no servidor ao conferir o plano da escola.", 500, $erro);
    }
    if ($plano !== 'pro') {
        enviarErro(TEXTO_DESKTOP_SO_NO_PRO, 403, null, ['codigo' => 'recurso_do_plano_pro', 'recurso' => 'software_desktop']);
    }
}
