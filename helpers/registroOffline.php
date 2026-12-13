<?php
require_once __DIR__ . '/tempo.php';
require_once __DIR__ . '/calendario.php';
require_once __DIR__ . '/acesso.php';
require_once __DIR__ . '/registroEvento.php';
require_once __DIR__ . '/avisos.php';
require_once __DIR__ . '/sessao.php';

/**
 * Registros feitos sem internet pelo software desktop (migração 024).
 *
 * O desktop dá a cada entrada atrasada, saída antecipada e presença um
 * id_local (UUID) quando o formulário abre e, sem internet, guarda o
 * registro e o envia depois com o mesmo id_local. Como o desktop não sabe
 * se um envio interrompido chegou, ele reenvia: o mesmo id_local na mesma
 * escola devolve sempre o mesmo registro (ja_registrado), sem gravar outro
 * nem avisar a família de novo. Sem id_local, nada muda (site e apps).
 *
 * O envio direto (com internet) leva só o id_local e segue as regras de
 * sempre. O registro que ficou guardado no computador leva também
 * guardado_em (quando foi guardado, UTC): só ele exige o momento, que vale
 * por até JANELA_OFFLINE_DIAS (depois, o caminho é a importação por
 * planilha), e só ele leva no aviso à família a explicação do atraso.
 *
 * Os avisos (e, na presença, a entrada atrasada) saem depois de gravar.
 * pos_processado_em fica NULL até terminarem: o reenvio de um registro cuja
 * primeira requisição morreu no meio refaz essa etapa.
 */

const JANELA_OFFLINE_DIAS = 7;
const AVISO_OFFLINE_ATRASADO_MINUTOS = 30;
const TRAVA_REGISTRO_OFFLINE = 7304;
/** Depois disso sem terminar, a etapa depois de gravar é dada como interrompida e o reenvio a refaz. */
const POS_PROCESSAMENTO_INTERROMPIDO_MINUTOS = 2;

const REGISTROS_OFFLINE = [
    'atraso'   => ['tabela' => 'tb_atraso', 'id' => 'id_atraso', 'data' => 'dta_atraso'],
    'saida'    => ['tabela' => 'tb_saida_antecipada', 'id' => 'id_saida', 'data' => 'dta_saida'],
    'presenca' => ['tabela' => 'tb_presenca', 'id' => 'id_presenca', 'data' => 'registrada_em'],
];

/** Problema no id_local enviado, ou null. Função pura. */
function problemaNoIdLocal($valor): ?string {
    if (!is_string($valor) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $valor) !== 1) {
        return "Identificador do registro (id_local) inválido.";
    }
    return null;
}

/** id_local do pedido (em minúsculas), null quando não veio; 422 se inválido. */
function lerIdLocal(array $dados): ?string {
    $valor = $dados['id_local'] ?? null;
    if ($valor === null || $valor === '') {
        return null;
    }
    $problema = problemaNoIdLocal($valor);
    if ($problema !== null) {
        enviarErro($problema, 422, null, ['campo' => 'id_local']);
    }
    return strtolower($valor);
}

/** guardado_em ('AAAA-MM-DD HH:MM:SS', UTC) normalizado; null se inválido. No futuro (relógio do computador adiantado) vale agora. Função pura. */
function guardadoEmUtc($valor, ?DateTimeImmutable $agora = null): ?string {
    if (!is_string($valor)) {
        return null;
    }
    $utc = new DateTimeZone('UTC');
    $momento = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $valor, $utc);
    if ($momento === false || $momento->format('Y-m-d H:i:s') !== $valor) {
        return null;
    }
    $agora = ($agora ?? agoraUtc())->setTimezone($utc);
    return min($momento, $agora)->format('Y-m-d H:i:s');
}

/**
 * Quando o registro foi guardado no computador (UTC), ou null no envio
 * direto. Só o software desktop guarda registros, e sempre com id_local:
 * fora disso, 422.
 */
function lerGuardadoEm(array $dados, ?string $idLocal): ?string {
    $valor = $dados['guardado_em'] ?? null;
    if ($valor === null || $valor === '') {
        return null;
    }
    if ($idLocal === null || !requisicaoDoDesktop($_SERVER)) {
        enviarErro("Registros guardados sem conexão só são aceitos do software desktop, com o id_local.", 422, null, ['campo' => 'guardado_em']);
    }
    $guardadoEm = guardadoEmUtc($valor);
    if ($guardadoEm === null) {
        enviarErro("Data de quando o registro foi guardado (guardado_em) inválida.", 422, null, ['campo' => 'guardado_em']);
    }
    return $guardadoEm;
}

/**
 * Problema no momento de um registro feito sem internet, ou null. O futuro
 * já é recusado por lerMomentoDoEvento. Função pura.
 */
function problemaNoMomentoOffline(?string $momentoUtc, ?DateTimeImmutable $agora = null): ?string {
    if ($momentoUtc === null) {
        return "Informe a data e a hora do registro (AAAA-MM-DD HH:MM).";
    }
    $momento = new DateTimeImmutable($momentoUtc, new DateTimeZone('UTC'));
    if ($momento < ($agora ?? agoraUtc())->modify('-' . JANELA_OFFLINE_DIAS . ' days')) {
        $local = $momento->setTimezone(fusoEscola());
        return sprintf(
            'Registros feitos sem internet podem ser enviados em até %d dias. Este é de %s às %s: lance-o pela importação de planilha.',
            JANELA_OFFLINE_DIAS, dataBr($local->format('Y-m-d')), $local->format('H:i')
        );
    }
    return null;
}

/** O momento (UTC) do registro sem internet; 422 se faltar ou passar da janela. */
function exigirMomentoOffline(?string $momentoUtc): string {
    $problema = problemaNoMomentoOffline($momentoUtc);
    if ($problema !== null) {
        enviarErro($problema, 422, null, ['codigo' => $momentoUtc === null ? 'momento_obrigatorio' : 'fora_da_janela_offline']);
    }
    return $momentoUtc;
}

/** A presença guardada sem conexão é de um dia de aula? 422 com o motivo quando não é. */
function exigirDiaLetivoDaPresenca(PDO $conexao, int $idEscola, string $momentoUtc): void {
    $data = dataNaEscola($momentoUtc);
    try {
        $situacao = situacaoDoDia($data, calendarioDaEscola($conexao, $idEscola, $data, $data));
    } catch (PDOException $erro) {
        enviarErro("Erro no servidor ao conferir o calendário da escola.", 500, $erro);
    }
    if (!$situacao['letivo']) {
        enviarErro(sprintf('Não houve aula em %s (%s): a presença não foi registrada.', dataBr($data), $situacao['motivo']), 422, null, ['dia' => $situacao]);
    }
}

/**
 * O registro ficou guardado no computador tanto tempo que vale explicar à
 * família por que o aviso chega agora? Conta desde quando foi guardado
 * (guardado_em), não desde o horário do registro: um lançamento feito
 * depois, com internet, não leva a explicação. Função pura.
 */
function avisoOfflineAtrasado(?string $guardadoEmUtc, ?DateTimeImmutable $agora = null): bool {
    if ($guardadoEmUtc === null) {
        return false;
    }
    $guardadoEm = new DateTimeImmutable($guardadoEmUtc, new DateTimeZone('UTC'));
    return $guardadoEm < ($agora ?? agoraUtc())->modify('-' . AVISO_OFFLINE_ATRASADO_MINUTOS . ' minutes');
}

/** @return ?array{tipo: string, id_registro: int, momento_original: string, pos_pendente: bool} */
function registroOfflineExistente(PDO $conexao, int $idEscola, string $idLocal): ?array {
    $stmt = $conexao->prepare("
        SELECT tipo, id_registro, momento_original, (pos_processado_em IS NULL) AS pos_pendente
        FROM tb_registro_offline WHERE id_escola = ? AND id_local = ?::uuid
    ");
    $stmt->execute([$idEscola, $idLocal]);
    $linha = $stmt->fetch(PDO::FETCH_ASSOC);
    return $linha ? [
        'tipo'             => $linha['tipo'],
        'id_registro'      => (int) $linha['id_registro'],
        'momento_original' => $linha['momento_original'],
        'pos_pendente'     => valorBooleano($linha['pos_pendente']),
    ] : null;
}

/**
 * Trava o id_local até o fim da transação e devolve o mapeamento gravado
 * por outro envio do mesmo id_local enquanto este validava (ou null).
 * Precisa ser chamada DENTRO da transação, antes de gravar o registro.
 */
function travarRegistroOffline(PDO $conexao, int $idEscola, string $idLocal): ?array {
    $conexao->prepare("SELECT pg_advisory_xact_lock(?, hashtext(?::text || ':' || ?::text))")
        ->execute([TRAVA_REGISTRO_OFFLINE, $idEscola, $idLocal]);
    return registroOfflineExistente($conexao, $idEscola, $idLocal);
}

/**
 * Liga o id_local ao registro gravado (ou ao que já existia no dia). Dentro
 * da transação, depois de travarRegistroOffline. $posPendente: ainda há
 * avisos a enviar depois de gravar (concluirPosProcessamento os dá por feitos).
 */
function gravarRegistroOffline(
    PDO $conexao, int $idEscola, string $idLocal, string $tipo, int $idRegistro, int $idCoordenacao, string $momentoUtc, bool $posPendente
): void {
    $conexao->prepare("
        INSERT INTO tb_registro_offline (id_escola, id_local, tipo, id_registro, id_coordenacao, momento_original, pos_processado_em)
        VALUES (?, ?::uuid, ?, ?, ?, ?, CASE WHEN ?::boolean THEN NULL ELSE NOW() END)
    ")->execute([$idEscola, $idLocal, $tipo, $idRegistro, $idCoordenacao, $momentoUtc, $posPendente ? 'true' : 'false']);
}

/** Os avisos (e a entrada atrasada da presença) deste id_local terminaram. */
function concluirPosProcessamento(PDO $conexao, int $idEscola, string $idLocal): void {
    try {
        $conexao->prepare("UPDATE tb_registro_offline SET pos_processado_em = NOW() WHERE id_escola = ? AND id_local = ?::uuid")
            ->execute([$idEscola, $idLocal]);
    } catch (PDOException $erro) {
        // O registro e os avisos valem; no pior caso, um reenvio repete os avisos.
        error_log('[BioFrequenciaApi] Fim dos avisos do registro offline não gravado: ' . $erro->getMessage());
    }
}

/**
 * O reenvio assume a etapa depois de gravar que a primeira requisição não
 * terminou. false: ela pode ainda estar andando (começou há menos de
 * POS_PROCESSAMENTO_INTERROMPIDO_MINUTOS) - o desktop tenta de novo depois.
 */
function assumirPosProcessamento(PDO $conexao, int $idEscola, string $idLocal): bool {
    try {
        $stmt = $conexao->prepare("
            UPDATE tb_registro_offline SET pos_iniciado_em = NOW()
            WHERE id_escola = ? AND id_local = ?::uuid AND pos_processado_em IS NULL
              AND pos_iniciado_em < NOW() - make_interval(mins => ?)
            RETURNING 1
        ");
        $stmt->execute([$idEscola, $idLocal, POS_PROCESSAMENTO_INTERROMPIDO_MINUTOS]);
        return $stmt->fetchColumn() !== false;
    } catch (PDOException $erro) {
        enviarErro("Erro no servidor ao conferir o registro enviado.", 500, $erro);
    }
}

/** A etapa depois de gravar ainda pode estar andando: 503, e o desktop reenvia mais tarde. */
function enviarRegistroEmProcessamento(): void {
    enviarErro("Este registro ainda está sendo processado no servidor. Ele será reenviado em instantes.", 503, null, ['codigo' => 'registro_em_processamento']);
}

/**
 * O registro já gravado para este id_local: a linha da tabela do tipo, com
 * 'id' e 'data' (UTC). Encerra com 409 se o id_local foi usado noutro tipo
 * de registro ou noutro aluno (erro do cliente, nunca um reenvio).
 */
function registroDoIdLocal(PDO $conexao, array $mapa, string $tipo, int $idAluno): array {
    $c = REGISTROS_OFFLINE[$tipo];
    $linha = false;
    if ($mapa['tipo'] === $tipo) {
        try {
            $stmt = $conexao->prepare("SELECT *, {$c['id']} AS id, {$c['data']} AS data FROM {$c['tabela']} WHERE {$c['id']} = ?");
            $stmt->execute([$mapa['id_registro']]);
            $linha = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $erro) {
            enviarErro("Erro no servidor ao conferir o registro enviado.", 500, $erro);
        }
    }
    if (!$linha || (int) $linha['id_aluno'] !== $idAluno) {
        enviarErro("Este identificador (id_local) já foi usado em outro registro.", 409, null, ['codigo' => 'id_local_em_uso']);
    }
    $linha['id'] = (int) $linha['id'];
    return $linha;
}

/**
 * Responde ao reenvio de uma entrada atrasada ou saída antecipada já
 * recebida: a mesma resposta do primeiro envio, sem avisos - a não ser que
 * a primeira requisição tenha morrido antes de avisar a família.
 */
function enviarEventoOfflineRepetido(
    PDO $conexao, array $mapa, string $tipo, int $idAluno, string $idLocal, int $idEscola, ?string $guardadoEm
): void {
    $c = REGISTROS_OFFLINE[$tipo];
    $registro = registroDoIdLocal($conexao, $mapa, $tipo, $idAluno);
    $avisos = null;
    if ($mapa['pos_pendente']) {
        if (!assumirPosProcessamento($conexao, $idEscola, $idLocal)) {
            enviarRegistroEmProcessamento();
        }
        $e = EVENTOS_FREQUENCIA[$tipo];
        try {
            $nomeAluno = (string) (turmaDoAluno($conexao, $idAluno)['nome_aluno'] ?? '');
        } catch (PDOException $erro) {
            enviarErro("Erro no servidor ao conferir o registro enviado.", 500, $erro);
        }
        $avisos = avisosDepoisDoRegistro(
            $conexao, $idEscola, $idAluno, $nomeAluno, $tipo, $registro['data'], $registro[$e['motivo']] ?? null,
            $registro['retirado_por'] ?? null, avisoOfflineAtrasado($guardadoEm)
        );
        concluirPosProcessamento($conexao, $idEscola, $idLocal);
    }
    enviarSucesso("Este registro já tinha sido recebido. Nada foi lançado em duplicidade.", [
        $c['id']        => $registro['id'],
        $c['data']      => $registro['data'],
        "avisos"        => $avisos,
        "id_local"      => $idLocal,
        "ja_registrado" => true,
        "ja_existia"    => false,
    ]);
}
