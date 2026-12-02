<?php
/**
 * Cria ou edita um romaneio.
 *  - Saída: descrição do que sai do arquivo (+ data e retorno previsto).
 *  - Entrada: caixas novas, aprovadas por um administrador (as caixas são criadas na aprovação).
 *  - Documentos/outros: entrada com descrição, setor de origem e motivo do envio (tipo Entrada, categoria 'documento').
 * Edição (POST id): Arquivo/admin editam qualquer romaneio, a qualquer momento;
 * usuário de setor edita os do próprio setor enquanto não estiverem concluídos. O tipo não muda na edição.
 */
require_once __DIR__ . '/bootstrap.php';
api_guard(NIVEL_SETOR, ['POST']);
exigir_setor_do_usuario();

$id = (int) ($_POST['id'] ?? 0);
$atual = null;
if ($id) {
    $st = $pdo->prepare('SELECT * FROM romaneios WHERE id = ?');
    $st->execute([$id]);
    $atual = $st->fetch();
    if (!$atual || !can_access_setor($atual['setor_id'])) {
        json_out('error', 'Romaneio não encontrado. Ele pode ter sido excluído.', [], 404);
    }
    if (!rom_pode_editar($atual)) {
        json_out('error', 'Este romaneio já foi concluído e não pode mais ser editado pelo setor. Fale com a equipe do Arquivo.', [], 403);
    }
}

// Tipo: na edição vem do registro (não muda); na criação, do formulário
if ($atual) {
    $modo = rom_eh_documento($atual) ? 'Documentos' : $atual['tipo'];
} else {
    $modo = in_array($_POST['tipo'] ?? '', ['Saída', 'Entrada', 'Documentos'], true) ? $_POST['tipo'] : 'Saída';
}
$tipo = $modo === 'Saída' ? 'Saída' : 'Entrada';
$categoria = $modo === 'Documentos' ? 'documento' : 'caixa';

$data_saida = post_date('data_saida') ?: ($atual['data_saida'] ?? null) ?: date('Y-m-d');

// Setor do romaneio (na entrada de documentos, é o setor de onde os documentos vieram):
// equipe do Arquivo escolhe; usuário de setor usa sempre o próprio setor
$setor_id = $atual ? (int) $atual['setor_id'] : (int) user_setor();
if (user_level() >= NIVEL_ARQUIVO && !empty($_POST['setor_id'])) {
    $setor_id = (int) $_POST['setor_id'];
    if (!setor_nome($setor_id)) {
        json_out('error', 'Setor inválido.', [], 422);
    }
}
if (!$setor_id) {
    json_out('error', $modo === 'Documentos' ? 'Informe o setor de onde vieram os documentos.' : 'Informe o setor do romaneio.', [], 422);
}

$descricao = trim(str_replace("\r\n", "\n", (string) ($_POST['descricao'] ?? '')));
if (mb_strlen($descricao) > 2000) {
    json_out('error', 'A descrição pode ter no máximo 2000 caracteres.', [], 422);
}

/** Grava (INSERT ou UPDATE) e responde. */
function rom_gravar($atual, array $campos, $logCriar = '')
{
    global $pdo;
    if ($atual) {
        $sets = implode(', ', array_map(function ($c) { return "$c = ?"; }, array_keys($campos)));
        $pdo->prepare("UPDATE romaneios SET $sets WHERE id = ?")->execute(array_merge(array_values($campos), [(int) $atual['id']]));
        $id = (int) $atual['id'];
        log_activity('editar', 'romaneio', $id, 'Romaneio #' . fmt_id($id) . ' editado');
        json_out('ok', 'Romaneio #' . fmt_id($id) . ' atualizado.', ['id' => $id]);
    }
    $campos['usuario_id'] = user_id();
    $cols = implode(', ', array_keys($campos));
    $pdo->prepare("INSERT INTO romaneios ($cols) VALUES (" . implode(', ', array_fill(0, count($campos), '?')) . ')')->execute(array_values($campos));
    $id = (int) $pdo->lastInsertId();
    log_activity('criar', 'romaneio', $id, $logCriar);
    return $id;
}

try {
    // ---------- Saída ----------
    if ($modo === 'Saída') {
        $data_retorno = post_date('data_retorno');
        if ($descricao === '') {
            json_out('error', 'Descreva o que deve sair do arquivo (ex.: contratos do RH de 2019).', [], 422);
        }
        if ($data_retorno && $data_retorno < $data_saida) {
            json_out('error', 'A data de retorno não pode ser anterior à data da movimentação.', [], 422);
        }
        $campos = ['conteudo' => $descricao, 'data_saida' => $data_saida, 'data_retorno' => $data_retorno, 'setor_id' => $setor_id];
        if (!$atual) $campos += ['tipo' => 'Saída', 'categoria' => 'caixa', 'status' => 'Pendente', 'aprovado' => 'Sim'];
        $novo = rom_gravar($atual, $campos, 'Romaneio de saída: ' . mb_strimwidth($descricao, 0, 120, '…'));
        json_out('ok', 'Romaneio de saída #' . fmt_id($novo) . ' registrado.', ['id' => $novo]);
    }

    // ---------- Documentos/outros ----------
    if ($modo === 'Documentos') {
        $motivo = trim(str_replace("\r\n", "\n", (string) ($_POST['motivo'] ?? '')));
        if ($descricao === '') {
            json_out('error', 'Descreva os documentos ou itens que estão sendo enviados ao Arquivo.', [], 422);
        }
        if ($motivo === '') {
            json_out('error', 'Informe o motivo do envio.', [], 422);
        }
        if (mb_strlen($motivo) > 500) {
            json_out('error', 'O motivo pode ter no máximo 500 caracteres.', [], 422);
        }
        $json = json_encode(['descricao' => $descricao, 'motivo' => $motivo, 'caixas' => []], JSON_UNESCAPED_UNICODE);
        $campos = ['conteudo' => $json, 'data_saida' => $data_saida, 'setor_id' => $setor_id];
        if (!$atual) $campos += ['tipo' => 'Entrada', 'categoria' => 'documento', 'status' => 'Pendente de Aprovação', 'aprovado' => 'Não'];
        $novo = rom_gravar($atual, $campos, 'Romaneio de entrada de documentos/outros aguardando aprovação');
        notify(user_ids_by_level(NIVEL_ADMIN), 'Romaneio de documentos/outros #' . fmt_id($novo) . ' (' . (setor_nome($setor_id) ?: 'setor') . ') aguarda aprovação.', 'php/romaneio-conf.php?id=' . $novo);
        json_out('ok', 'Romaneio de documentos/outros #' . fmt_id($novo) . ' enviado para aprovação.', ['id' => $novo]);
    }

    // ---------- Entrada de caixas novas ----------
    // Já aprovada: as caixas foram criadas e são editadas em Caixas; aqui só data e setor
    if ($atual && $atual['aprovado'] === 'Sim') {
        rom_gravar($atual, ['data_saida' => $data_saida, 'setor_id' => $setor_id], '');
    }
    $novas = (array) ($_POST['new_caixas'] ?? []);
    $itens = [];
    foreach ($novas as $c) {
        if (!is_array($c)) continue;
        $conteudo = trim((string) ($c['conteudo'] ?? ''));
        if ($conteudo === '') {
            json_out('error', 'Informe o conteúdo de cada caixa de entrada.', [], 422);
        }
        $ini = valid_date($c['data_inicio'] ?? '') ? $c['data_inicio'] : null;
        $fim = valid_date($c['data_fim'] ?? '') ? $c['data_fim'] : null;
        if ($ini && $fim && $fim < $ini) {
            json_out('error', "A data fim da caixa “{$conteudo}” é anterior à data início.", [], 422);
        }
        // Usuário de setor só cadastra caixas do próprio setor; a equipe do Arquivo pode escolher o setor de cada caixa
        $setor_caixa = (user_level() >= NIVEL_ARQUIVO && !empty($c['setor_id'])) ? (int) $c['setor_id'] : (int) $setor_id;
        $itens[] = [
            'conteudo'    => $conteudo,
            'setor_id'    => $setor_caixa,
            'data_inicio' => $ini,
            'data_fim'    => $fim,
            'observacao'  => trim((string) ($c['observacao'] ?? '')),
        ];
    }
    if (!$itens) {
        json_out('error', 'Adicione pelo menos uma caixa ao romaneio de entrada.', [], 422);
    }
    $campos = ['conteudo' => json_encode($itens, JSON_UNESCAPED_UNICODE), 'data_saida' => $data_saida, 'setor_id' => $setor_id];
    if (!$atual) $campos += ['tipo' => 'Entrada', 'categoria' => 'caixa', 'status' => 'Pendente de Aprovação', 'aprovado' => 'Não'];
    $novo = rom_gravar($atual, $campos, 'Romaneio de entrada com ' . count($itens) . ' caixa(s) aguardando aprovação');
    notify(user_ids_by_level(NIVEL_ADMIN), 'Romaneio de entrada #' . fmt_id($novo) . ' (' . (setor_nome($setor_id) ?: 'setor') . ') aguarda aprovação.', 'php/romaneio-conf.php?id=' . $novo);
    json_out('ok', 'Romaneio de entrada #' . fmt_id($novo) . ' enviado para aprovação.', ['id' => $novo]);
} catch (PDOException $e) {
    json_out('error', db_error_message($e, 'Não foi possível salvar o romaneio. Tente novamente.'), [], 500);
}
