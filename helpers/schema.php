<?php
/**
 * O que este código espera encontrar no banco, por migração. Conferido
 * pelo health.php - ver o comentário de lá para o porquê.
 *
 * "tabela" para tabela inteira, "tabela.coluna" para coluna adicionada
 * numa migração posterior e "tabela.coluna:nulo" para coluna que uma
 * migração passou a aceitar vazia. Ao criar uma migração nova que o código
 * passe a usar, acrescente aqui um objeto que só ela cria.
 */
const OBJETOS_POR_MIGRACAO = [
    '002' => ['tb_acompanhamento', 'tb_alerta_encerrado'],
    '003' => ['tb_biometria_facial', 'tb_verificacao_facial', 'tb_codigo_vinculo', 'tb_dispositivo_aluno', 'tb_checkin_biometrico'],
    '005' => ['tb_escola', 'tb_ocorrencia_pendente', 'tb_alerta_nivel', 'tb_coordenacao.id_escola', 'tb_sala.id_escola', 'tb_notificacao.canal', 'tb_notificacao.nivel_alerta'],
    '006' => ['tb_presenca', 'tb_consentimento_biometria', 'tb_biometria_digital', 'tb_identificacao_biometrica', 'tb_biometria_facial.cifrado'],
    '007' => ['tb_sessao', 'tb_preferencia_coordenacao', 'tb_chamado_suporte'],
    '008' => ['tb_saida_antecipada', 'tb_configuracao_escola', 'tb_calendario_escola', 'tb_aviso_limite', 'tb_catalogo_escolas',
              'tb_escola.codigo_cie', 'tb_coordenacao.papel', 'tb_coordenacao.situacao', 'tb_sala.horario_inicio',
              'tb_atraso.origem', 'tb_responsavel.canal_preferido', 'tb_aluno_responsavel.parentesco', 'tb_aluno.criado_em',
              'tb_notificacao.tipo_aviso'],
    '009' => ['tb_verificacao_email', 'tb_coordenacao.email_verificado_em'],
    '010' => ['tb_tentativa_login', 'tb_coordenacao.cargo'],
    '011' => ['tb_notificacao.chave_envio', 'tb_notificacao.id_coordenacao', 'tb_configuracao_escola.aviso_entrada_atrasada'],
    '012' => ['tb_auditoria_registro', 'tb_atraso.cancelado_em', 'tb_atraso.criado_em', 'tb_saida_antecipada.cancelado_em',
              'tb_presenca.cancelado_em', 'tb_escola.email_contato', 'tb_notificacao.erro_envio', 'tb_notificacao.confirmado_por',
              'tb_identificacao_biometrica.situacao'],
    '013' => ['tb_aluno.dta_nasc_aluno:nulo'],
    '014' => ['tb_aluno.situacao_aluno', 'tb_configuracao_escola.resumo_periodico'],
    '015' => ['tb_canal_envio', 'tb_notificacao.remetente_envio'],
    '016' => ['tb_matricula', 'tb_backup_nome_aluno', 'tb_sala.situacao_sala', 'tb_atraso.id_sala', 'tb_saida_antecipada.id_sala',
              'tb_presenca.id_sala', 'tb_configuracao_escola.ano_letivo_encerrado'],
    '017' => ['tb_contato_comercial'],
    '018' => ['tb_responsavel.id_escola'],
    '019' => ['tb_assinatura', 'tb_evento_pagamento'],
    '020' => ['tb_assinatura.ciclo'],
    '022' => ['tb_uso_assistente_ia'],
    '023' => ['tb_codigo_familia.chave_email', 'tb_pedido_codigo_familia', 'tb_sessao_familia.chave_email'],
    '024' => ['tb_registro_offline', 'tb_registro_offline.pos_processado_em'],
    '025' => ['tb_log_acesso_dado'],
    '026' => ['tb_descadastro_whatsapp', 'tb_notificacao.envio_manual_por', 'tb_notificacao.enviando_desde'],
    '027' => ['tb_conversa_assistente_ia'],
    '028' => ['tb_aceite_documento', 'tb_descadastro_email', 'tb_evento_consentimento_biometria', 'tb_pedido_titular',
              'tb_configuracao_escola.retencao_meses', 'tb_aluno.anonimizado_em', 'tb_responsavel.anonimizado_em', 'tb_aluno.genero_aluno:nulo'],
];

/** Lista das migrações (números) com algum objeto ausente no banco. */
function migracoesPendentes(PDO $pdo): array {
    $existentes = [];
    $stmt = $pdo->query("
        SELECT table_name, NULL AS column_name, NULL AS is_nullable FROM information_schema.tables WHERE table_schema = current_schema()
        UNION ALL
        SELECT table_name, column_name, is_nullable FROM information_schema.columns WHERE table_schema = current_schema()
    ");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        if ($linha['column_name'] === null) {
            $existentes[$linha['table_name']] = true;
            continue;
        }
        $coluna = $linha['table_name'] . '.' . $linha['column_name'];
        $existentes[$coluna] = true;
        if ($linha['is_nullable'] === 'YES') $existentes[$coluna . ':nulo'] = true;
    }

    $pendentes = [];
    foreach (OBJETOS_POR_MIGRACAO as $migracao => $objetos) {
        foreach ($objetos as $objeto) {
            if (!isset($existentes[$objeto])) {
                $pendentes[] = $migracao;
                break;
            }
        }
    }
    return $pendentes;
}
