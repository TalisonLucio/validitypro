<?php
session_start();

// ========== CONTROLE DO TUTORIAL ==========
if (isset($_GET['pular_tutorial'])) {
    $_SESSION['tutorial_concluido'] = true;
    unset($_SESSION['tutorial_pendente']);
    header("Location: index.php");
    exit();
}
if (isset($_GET['tutorial_concluido'])) {
    $_SESSION['tutorial_concluido'] = true;
    unset($_SESSION['tutorial_pendente']);
    header("Location: index.php");
    exit();
}

$mostrar_tutorial = isset($_SESSION['tutorial_pendente']) && !isset($_SESSION['tutorial_concluido']);

// Verifica login
if (!isset($_SESSION['usuario_id'])) {
    header("Location: login.php");
    exit();
}

include('config/database.php');
$usuario_id = $_SESSION['usuario_id'];

// Buscar dados do usuário (nome, login, tema, foto)
$sql_user = "SELECT usuario_nome, usuario_login, email, foto_perfil, tema FROM usuarios WHERE id = ?";
$stmt_user = $conn->prepare($sql_user);
$stmt_user->bind_param("i", $usuario_id);
$stmt_user->execute();
$user_data = $stmt_user->get_result()->fetch_assoc();
$stmt_user->close();

// Se não encontrou, define valores padrão
if (!$user_data) {
    $user_data = [
        'usuario_nome' => $_SESSION['usuario_login'] ?? 'Usuário',
        'usuario_login' => $_SESSION['usuario_login'] ?? 'usuario',
        'foto_perfil' => null,
        'tema' => 'dark'
    ];
}

// Armazenar tema na sessão
$_SESSION['usuario_tema'] = $user_data['tema'] ?? 'dark';
$tema_usuario = $_SESSION['usuario_tema'];

// ========== CONTROLE DE SESSÃO ATIVA E PLANO ==========

// 1. Limpar sessões expiradas
$sql_limpa = "DELETE FROM sessoes_ativas WHERE expira_em < NOW() OR ultima_atividade < DATE_SUB(NOW(), INTERVAL 30 MINUTE)";
$stmt_limpa = $conn->prepare($sql_limpa);
$stmt_limpa->execute();
$stmt_limpa->close();

// 2. Verificar se a sessão atual existe e não expirou
$session_db_id = $_SESSION['session_db_id'] ?? 0;
$sql_check = "SELECT sa.id, u.status_conta, u.data_expiracao 
              FROM sessoes_ativas sa
              JOIN usuarios u ON sa.usuario_id = u.id
              WHERE sa.id = ? AND sa.usuario_id = ? AND sa.expira_em > NOW()";
$stmt_check = $conn->prepare($sql_check);
$stmt_check->bind_param("ii", $session_db_id, $usuario_id);
$stmt_check->execute();
$result_check = $stmt_check->get_result();

if ($result_check->num_rows === 0) {
    session_destroy();
    header("Location: login.php?erro=sessao_expirada");
    exit();
}
$dados_sessao = $result_check->fetch_assoc();
$stmt_check->close();

// 3. Verificar status da conta e expiração
if ($dados_sessao['status_conta'] != 'ativo') {
    session_destroy();
    header("Location: login.php?erro=conta_inativa");
    exit();
}
if ($dados_sessao['data_expiracao'] && strtotime($dados_sessao['data_expiracao']) < time()) {
    session_destroy();
    header("Location: login.php?erro=assinatura_expirada");
    exit();
}

// 4. Atualizar última atividade
$sql_update = "UPDATE sessoes_ativas SET ultima_atividade = NOW() WHERE id = ?";
$stmt_update = $conn->prepare($sql_update);
$stmt_update->bind_param("i", $session_db_id);
$stmt_update->execute();
$stmt_update->close();

// ========== NOTIFICAÇÃO DE VENCIMENTO ==========
$dias_notificar = 60;
$hoje = date('Y-m-d');
$data_limite = date('Y-m-d', strtotime("+$dias_notificar days"));

$sql_notificacao = "SELECT data_expiracao, DATEDIFF(data_expiracao, CURDATE()) as dias_restantes
                    FROM usuarios 
                    WHERE id = ? AND status_conta = 'ativo' AND data_expiracao IS NOT NULL
                    AND data_expiracao BETWEEN CURDATE() AND ?";
$stmt_notif = $conn->prepare($sql_notificacao);
$stmt_notif->bind_param("is", $usuario_id, $data_limite);
$stmt_notif->execute();
$result_notif = $stmt_notif->get_result();
$notificacao_vencimento = null;
if ($row_notif = $result_notif->fetch_assoc()) {
    $notificacao_vencimento = [
        'data_expiracao' => $row_notif['data_expiracao'],
        'dias_restantes' => $row_notif['dias_restantes']
    ];
}
$stmt_notif->close();

// ========== CONFIGURAÇÕES DE VISUALIZAÇÃO ==========
$ver_modo = isset($_GET['ver']) ? $_GET['ver'] : 'todos';
$itens_por_pagina = isset($_GET['itens']) ? intval($_GET['itens']) : 50;
$pagina_atual = isset($_GET['pagina']) ? intval($_GET['pagina']) : 1;

$opcoes_itens = [50, 100, 200, 500];
if (!in_array($itens_por_pagina, $opcoes_itens)) $itens_por_pagina = 50;
if ($pagina_atual < 1) $pagina_atual = 1;
$offset = ($pagina_atual - 1) * $itens_por_pagina;

// ========== CONSTRUIR WHERE ==========
$where_conditions = ["e.usuario_id = ?", "e.total_fisico > 0"];
switch ($ver_modo) {
    case 'com_validade':
        $where_conditions[] = "EXISTS (SELECT 1 FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0 AND vp.data_validade IS NOT NULL)";
        break;
    case 'sem_validade':
        $where_conditions[] = "NOT EXISTS (SELECT 1 FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0)";
        break;
    case 'vencendo':
        $where_conditions[] = "EXISTS (SELECT 1 FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0 AND vp.data_validade <= DATE_ADD(CURDATE(), INTERVAL 60 DAY))";
        break;
    case 'vencidos':
        $where_conditions[] = "EXISTS (SELECT 1 FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0 AND vp.data_validade < CURDATE())";
        break;
    default:
        break;
}
$where_clause = implode(" AND ", $where_conditions);

// ========== CONTAGEM ==========
$sql_count = "SELECT COUNT(DISTINCT e.codigo_material) as total FROM estoque_atual e WHERE $where_clause";
$stmt_count = $conn->prepare($sql_count);
$stmt_count->bind_param("i", $usuario_id);
$stmt_count->execute();
$result_count = $stmt_count->get_result();
$row_count = $result_count->fetch_assoc();
$total_registros = $row_count['total'];
$stmt_count->close();

$total_paginas = ceil($total_registros / $itens_por_pagina);
if ($pagina_atual > $total_paginas && $total_paginas > 0) {
    $pagina_atual = $total_paginas;
    $offset = ($pagina_atual - 1) * $itens_por_pagina;
}

// ========== QUERY PRINCIPAL ==========
$sql = "SELECT 
            e.*,
            (SELECT MIN(vp.data_validade) FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0) as data_validade_proxima,
            (SELECT vp.referencia FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0 AND vp.data_validade = (SELECT MIN(vp2.data_validade) FROM validade_produtos vp2 WHERE vp2.codigo_material = e.codigo_material AND vp2.usuario_id = e.usuario_id AND vp2.status = 'ativo' AND vp2.quantidade_atual > 0) LIMIT 1) as referencia_validade,
            (SELECT vp.lote FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0 AND vp.data_validade IS NOT NULL ORDER BY vp.data_validade ASC LIMIT 1) as numero_lote_proximo,
            (SELECT SUM(vp.quantidade_atual) FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo') as quantidade_total_lotes,
            (SELECT COUNT(*) FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id) as total_lotes_historico
        FROM estoque_atual e 
        WHERE $where_clause 
        ORDER BY CASE WHEN data_validade_proxima IS NULL THEN 1 ELSE 0 END, data_validade_proxima ASC, e.codigo_material ASC
        LIMIT ? OFFSET ?";

$stmt = $conn->prepare($sql);
if (!$stmt) die("Erro na preparação da query: " . $conn->error);
$stmt->bind_param("iii", $usuario_id, $itens_por_pagina, $offset);
$stmt->execute();
$result = $stmt->get_result();

// ========== LOTES POR PRODUTO ==========
$produtos_pagina = [];
$codigos_material = [];
while ($row = $result->fetch_assoc()) {
    $produtos_pagina[] = $row;
    $codigos_material[] = $row['codigo_material'];
}
$result->data_seek(0);

$lotes_por_produto = [];
if (!empty($codigos_material)) {
    $placeholders = implode(',', array_fill(0, count($codigos_material), '?'));
    $sql_lotes = "SELECT codigo_material, lote, referencia, data_validade, quantidade_atual, id, status, data_criacao
                  FROM validade_produtos
                  WHERE usuario_id = ? AND codigo_material IN ($placeholders) AND status = 'ativo' AND quantidade_atual > 0
                  ORDER BY CASE WHEN data_validade IS NULL THEN 1 ELSE 0 END, data_validade ASC, lote ASC";
    $stmt_lotes = $conn->prepare($sql_lotes);
    $types = 'i' . str_repeat('s', count($codigos_material));
    $params_lotes = array_merge([$usuario_id], $codigos_material);
    $stmt_lotes->bind_param($types, ...$params_lotes);
    $stmt_lotes->execute();
    $result_lotes = $stmt_lotes->get_result();
    while ($lote = $result_lotes->fetch_assoc()) {
        $codigo = $lote['codigo_material'];
        if (!isset($lotes_por_produto[$codigo])) $lotes_por_produto[$codigo] = [];
        $lotes_por_produto[$codigo][] = $lote;
    }
    $stmt_lotes->close();
}

// ========== ESTATÍSTICAS GERAIS ==========
$sql_geral = "SELECT 
                COUNT(DISTINCT e.codigo_material) as total_estoque,
                COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0 AND vp.data_validade IS NOT NULL) THEN e.codigo_material END) as total_com_validade,
                COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0 AND vp.data_validade < CURDATE()) THEN e.codigo_material END) as total_vencidos,
                COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0 AND vp.data_validade BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)) THEN e.codigo_material END) as total_vencendo_30,
                COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM validade_produtos vp WHERE vp.codigo_material = e.codigo_material AND vp.usuario_id = e.usuario_id AND vp.status = 'ativo' AND vp.quantidade_atual > 0 AND vp.data_validade BETWEEN DATE_ADD(CURDATE(), INTERVAL 31 DAY) AND DATE_ADD(CURDATE(), INTERVAL 60 DAY)) THEN e.codigo_material END) as total_vencendo_60,
                (SELECT COUNT(*) FROM validade_produtos WHERE usuario_id = ? AND status = 'ativo' AND quantidade_atual > 0) as lotes_ativos_geral,
                (SELECT COUNT(*) FROM validade_produtos WHERE usuario_id = ? AND status = 'baixado') as lotes_baixados_geral,
                (SELECT COUNT(DISTINCT codigo_material) FROM validade_produtos WHERE usuario_id = ? AND status = 'ativo' AND quantidade_atual > 0) as produtos_com_lote
              FROM estoque_atual e 
              WHERE e.usuario_id = ? AND e.total_fisico > 0";

$stmt_geral = $conn->prepare($sql_geral);
$stmt_geral->bind_param("iiii", $usuario_id, $usuario_id, $usuario_id, $usuario_id);
$stmt_geral->execute();
$result_geral = $stmt_geral->get_result();
$row_geral = $result_geral->fetch_assoc();
$stmt_geral->close();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ValidityPro | Sistema Inteligente de Controle de Validade</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* Seu CSS completo - mantido exatamente como estava */
        :root {
            --preto-luxo: #0a0a0a;
            --preto-escuro: #111111;
            --preto-medio: #1a1a1a;
            --cinza-escuro: #353535;
            --cinza-medio: #454545;
            --cinza-claro: #666666;
            --cinza-suave: #888888;
            --dourado: #D4AF37;
            --dourado-claro: #E6C158;
            --dourado-escuro: #B8941F;
            --branco-gelo: #f0f0f0;
            --verde-sucesso: #10b981;
            --vermelho-alerta: #ef4444;
            --laranja-alerta: #f59e0b;
            --amarelo-alerta: #eab308;
        }
        
        * { 
            margin: 0; 
            padding: 0; 
            box-sizing: border-box;
            font-family: 'Segoe UI', 'Helvetica Neue', Arial, sans-serif;
        }
        
        body { 
            background: linear-gradient(135deg, var(--preto-escuro) 0%, var(--preto-medio) 100%);
            color: var(--branco-gelo);
            min-height: 100vh;
            line-height: 1.6;
            padding: 0;
            background-attachment: fixed;
        }
        
        .luxe-container {
            max-width: 1800px;
            margin: 0 auto;
            padding: 0 20px;
        }
        
        /* HEADER LUXUOSO */
        .luxe-header {
            background: linear-gradient(to right, var(--preto-luxo), var(--preto-medio));
            border-bottom: 1px solid var(--dourado);
            box-shadow: 0 4px 30px rgba(212, 175, 55, 0.1);
            padding: 15px 0;
            position: sticky;
            top: 0;
            z-index: 1000;
            backdrop-filter: blur(10px);
        }
        
        .header-content {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .logo-brand {
            display: flex;
            align-items: center;
            gap: 20px;
        }
        
        .logo-img {
            width: 70px;
            height: 70px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--dourado);
            box-shadow: 0 0 20px rgba(212, 175, 55, 0.3);
            transition: transform 0.3s ease;
        }
        
        .logo-img:hover {
            transform: scale(1.05);
        }
        
        .brand-text h1 {
            font-size: 28px;
            font-weight: 300;
            letter-spacing: 2px;
            color: var(--dourado);
            text-transform: uppercase;
            margin-bottom: 5px;
        }
        
        .brand-text p {
            font-size: 14px;
            color: var(--cinza-suave);
            letter-spacing: 1px;
            font-weight: 300;
        }
        
        .user-actions {
            display: flex;
            align-items: center;
            gap: 25px;
        }
        
        .user-info {
            display: flex;
            align-items: center;
            gap: 15px;
            text-align: right;
            border-right: 1px solid var(--cinza-claro);
            padding-right: 25px;
        }
        
        .user-avatar {
            width: 45px;
            height: 45px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--dourado);
        }
        
        .user-avatar-placeholder {
            width: 45px;
            height: 45px;
            border-radius: 50%;
            background: var(--cinza-escuro);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--dourado);
            font-weight: bold;
            font-size: 18px;
            border: 2px solid var(--dourado);
        }
        
        .user-info p {
            font-size: 14px;
            color: var(--cinza-suave);
            margin-bottom: 5px;
        }
        
        .user-info strong {
            color: var(--dourado);
            font-weight: 500;
            font-size: 16px;
        }
        
        /* BOTÕES PREMIUM */
        .btn-luxe {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro));
            color: var(--dourado);
            padding: 12px 25px;
            text-decoration: none;
            border-radius: 8px;
            border: 1px solid var(--cinza-claro);
            font-weight: 500;
            letter-spacing: 0.5px;
            transition: all 0.3s ease;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.3);
            position: relative;
            overflow: hidden;
        }
        
        .btn-luxe:before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(212, 175, 55, 0.1), transparent);
            transition: left 0.6s;
        }
        
        .btn-luxe:hover:before {
            left: 100%;
        }
        
        .btn-luxe:hover {
            background: linear-gradient(145deg, var(--cinza-escuro), var(--preto-medio));
            border-color: var(--dourado);
            box-shadow: 0 6px 25px rgba(212, 175, 55, 0.2);
            transform: translateY(-2px);
        }
        
        .btn-luxe.danger {
            background: linear-gradient(145deg, #7f1d1d, #450a0a);
            border-color: #ef4444;
            color: #fca5a5;
        }
        
        .btn-luxe.warning {
            background: linear-gradient(145deg, #78350f, #451a03);
            border-color: #f59e0b;
            color: #fcd34d;
        }
        
        .btn-luxe.info {
            background: linear-gradient(145deg, #0e7490, #164e63);
            border-color: #06b6d4;
            color: #67e8f9;
        }
        
        .btn-luxe.success {
            background: linear-gradient(145deg, #064e3b, #022c22);
            border-color: #10b981;
            color: #6ee7b7;
        }
        
        .btn-luxe.secondary {
            background: linear-gradient(145deg, var(--cinza-escuro), var(--cinza-medio));
            border-color: var(--cinza-suave);
            color: var(--branco-gelo);
        }
        
        /* PAINEL DE AÇÕES */
        .action-panel {
            background: linear-gradient(to bottom, rgba(26, 26, 26, 0.9), rgba(17, 17, 17, 0.95));
            border: 1px solid var(--cinza-claro);
            border-radius: 12px;
            padding: 25px;
            margin: 30px 0;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.4);
            backdrop-filter: blur(10px);
        }
        
        .action-title {
            display: flex;
            align-items: center;
            gap: 15px;
            margin-bottom: 25px;
            padding-bottom: 15px;
            border-bottom: 1px solid var(--cinza-medio);
        }
        
        .action-title i {
            color: var(--dourado);
            font-size: 24px;
        }
        
        .action-title h2 {
            font-size: 22px;
            font-weight: 400;
            color: var(--branco-gelo);
            letter-spacing: 1px;
        }
        
        .action-buttons {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
            gap: 20px;
        }
        
        /* ESTATÍSTICAS PREMIUM */
        .stats-grid-luxe {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 25px;
            margin: 30px 0;
        }
        
        .stat-card-luxe {
            background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro));
            padding: 25px;
            border-radius: 12px;
            border: 1px solid var(--cinza-claro);
            text-align: center;
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.3);
        }
        
        .stat-card-luxe:before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 4px;
            background: var(--dourado);
        }
        
        .stat-card-luxe:hover {
            transform: translateY(-8px);
            border-color: var(--dourado);
            box-shadow: 0 15px 40px rgba(212, 175, 55, 0.15);
        }
        
        .stat-card-luxe.warning:before { background: var(--laranja-alerta); }
        .stat-card-luxe.danger:before { background: var(--vermelho-alerta); }
        .stat-card-luxe.info:before { background: #06b6d4; }
        .stat-card-luxe.success:before { background: var(--verde-sucesso); }
        
        .stat-card-luxe h3 {
            color: var(--cinza-suave);
            font-size: 16px;
            font-weight: 400;
            margin-bottom: 15px;
            letter-spacing: 1px;
            text-transform: uppercase;
        }
        
        .stat-card-luxe .stat-number {
            font-size: 42px;
            font-weight: 300;
            color: var(--dourado);
            margin: 15px 0;
            text-shadow: 0 2px 10px rgba(212, 175, 55, 0.3);
        }
        
        .stat-card-luxe p {
            color: var(--cinza-suave);
            font-size: 14px;
            font-weight: 300;
        }
        
        /* FILTROS */
        .filtros-luxe {
            background: linear-gradient(to right, var(--preto-medio), var(--cinza-escuro));
            padding: 20px;
            border-radius: 10px;
            margin: 25px 0;
            border: 1px solid var(--cinza-claro);
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            align-items: center;
        }
        
        .filtros-luxe span {
            color: var(--cinza-suave);
            font-weight: 300;
            letter-spacing: 1px;
            font-size: 14px;
        }
        
        .filtro-badge-luxe {
            background: linear-gradient(145deg, var(--cinza-escuro), var(--preto-medio));
            color: var(--dourado);
            padding: 10px 20px;
            border-radius: 30px;
            font-size: 14px;
            text-decoration: none;
            border: 1px solid var(--cinza-claro);
            transition: all 0.3s ease;
            letter-spacing: 0.5px;
        }
        
        .filtro-badge-luxe:hover,
        .filtro-badge-luxe.active {
            background: linear-gradient(145deg, var(--dourado-escuro), var(--dourado));
            color: var(--preto-luxo);
            border-color: var(--dourado);
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(212, 175, 55, 0.2);
        }
        
        /* CONTROLES */
        .controls-luxe {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin: 25px 0;
            padding: 20px;
            background: linear-gradient(to right, var(--preto-medio), var(--cinza-escuro));
            border-radius: 10px;
            border: 1px solid var(--cinza-claro);
        }
        
        .controls-left, .controls-right {
            display: flex;
            align-items: center;
            gap: 20px;
        }
        
        .filter-select-luxe {
            background: var(--preto-escuro);
            color: var(--branco-gelo);
            padding: 10px 20px;
            border: 1px solid var(--cinza-claro);
            border-radius: 6px;
            font-size: 14px;
            outline: none;
            transition: all 0.3s ease;
        }
        
        .filter-select-luxe:focus {
            border-color: var(--dourado);
            box-shadow: 0 0 0 2px rgba(212, 175, 55, 0.1);
        }
        
        .page-info-luxe {
            font-weight: 300;
            color: var(--cinza-suave);
            font-size: 14px;
            letter-spacing: 0.5px;
        }
        
        /* TABELA PREMIUM - COM EXPANSOR */
        .table-container-luxe {
            background: linear-gradient(to bottom, var(--preto-medio), var(--preto-escuro));
            border-radius: 12px;
            border: 1px solid var(--cinza-claro);
            overflow: hidden;
            margin: 30px 0;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.4);
        }
        
        .table-header-luxe {
            padding: 25px;
            border-bottom: 1px solid var(--cinza-claro);
        }
        
        .table-header-luxe h3 {
            font-size: 22px;
            font-weight: 400;
            color: var(--dourado);
            letter-spacing: 1px;
        }
        
        .table-luxe {
            width: 100%;
            border-collapse: collapse;
            color: var(--branco-gelo);
            font-size: 14px;
        }
        
        .table-luxe thead {
            background: linear-gradient(to right, var(--preto-luxo), var(--cinza-escuro));
            border-bottom: 2px solid var(--dourado);
        }
        
        .table-luxe th {
            padding: 14px 12px;
            text-align: left;
            font-weight: 500;
            color: var(--dourado);
            letter-spacing: 0.5px;
            font-size: 13px;
            text-transform: uppercase;
            border-right: 1px solid var(--cinza-medio);
            white-space: nowrap;
        }
        
        .table-luxe th:last-child {
            border-right: none;
        }
        
        .table-luxe tbody tr {
            border-bottom: 1px solid var(--cinza-medio);
            transition: all 0.3s ease;
        }
        
        .table-luxe tbody tr:hover {
            background: linear-gradient(to right, rgba(212, 175, 55, 0.05), rgba(212, 175, 55, 0.02));
        }
        
        .table-luxe td {
            padding: 14px 12px;
            color: var(--branco-gelo);
            font-weight: 300;
            border-right: 1px solid var(--cinza-medio);
            vertical-align: middle;
        }
        
        .table-luxe td:last-child {
            border-right: none;
        }
        
        /* BOTÃO EXPANDIR */
        .expand-btn {
            background: transparent;
            border: 1px solid var(--cinza-claro);
            color: var(--dourado);
            width: 32px;
            height: 32px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.2s;
            font-size: 14px;
        }
        
        .expand-btn:hover {
            background: var(--dourado);
            color: var(--preto-luxo);
            border-color: var(--dourado);
        }
        
        .expand-btn.active {
            background: var(--dourado);
            color: var(--preto-luxo);
        }
        
        /* LINHA DE DETALHES DOS LOTES */
        .details-row {
            background: linear-gradient(to right, var(--preto-luxo), var(--cinza-escuro));
            border-top: 1px solid var(--dourado);
            border-bottom: 1px solid var(--cinza-claro);
            display: none;
        }
        
        .details-row.show {
            display: table-row;
        }
        
        .details-cell {
            padding: 20px !important;
            background: rgba(0,0,0,0.3);
        }
        
        .lotes-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
            color: var(--branco-gelo);
            background: var(--preto-medio);
            border-radius: 8px;
            overflow: hidden;
        }
        
        .lotes-table th {
            background: var(--preto-luxo);
            color: var(--dourado);
            padding: 10px;
            text-align: left;
            font-weight: 400;
            letter-spacing: 0.5px;
            border-bottom: 1px solid var(--cinza-claro);
        }
        
        .lotes-table td {
            padding: 8px 10px;
            border-bottom: 1px solid var(--cinza-escuro);
        }
        
        .lotes-table tr:last-child td {
            border-bottom: none;
        }
        
        .badge-lote-status {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 500;
        }
        
        /* COLUNAS AJUSTADAS */
        .table-luxe th:nth-child(1) { width: 50px; text-align: center; }
        .table-luxe th:nth-child(2) { width: 60px; text-align: center; }
        .table-luxe th:nth-child(3) { width: 100px; }
        .table-luxe th:nth-child(4) { min-width: 200px; }
        .table-luxe th:nth-child(5) { width: 90px; text-align: center; }
        .table-luxe th:nth-child(6) { width: 110px; text-align: center; }
        .table-luxe th:nth-child(7) { width: 80px; text-align: center; }
        .table-luxe th:nth-child(8) { width: 70px; text-align: center; }
        .table-luxe th:nth-child(9) { width: 90px; text-align: center; }
        .table-luxe th:nth-child(10) { width: 120px; text-align: center; }
        .table-luxe th:nth-child(11) { width: 100px; text-align: center; }
        .table-luxe th:nth-child(12) { width: 120px; text-align: center; }
        
        .status-badge {
            display: inline-block;
            padding: 6px 15px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 500;
            letter-spacing: 0.5px;
        }
        
        .status-vencido {
            background: linear-gradient(145deg, #7f1d1d, #450a0a);
            color: #fca5a5;
            border: 1px solid #ef4444;
        }
        
        .status-critico {
            background: linear-gradient(145deg, #7f1d1d, #450a0a);
            color: #fca5a5;
            border: 1px solid #ef4444;
        }
        
        .status-proximo {
            background: linear-gradient(145deg, #78350f, #451a03);
            color: #fcd34d;
            border: 1px solid #f59e0b;
        }
        
        .status-atencao {
            background: linear-gradient(145deg, #92400e, #451a03);
            color: #fdba74;
            border: 1px solid #f97316;
        }
        
        .status-ok {
            background: linear-gradient(145deg, #065f46, #064e3b);
            color: #6ee7b7;
            border: 1px solid #10b981;
        }
        
        .status-sem {
            background: linear-gradient(145deg, var(--cinza-escuro), var(--cinza-medio));
            color: var(--cinza-suave);
            border: 1px solid var(--cinza-claro);
        }
        
        /* PAGINAÇÃO */
        .pagination-luxe {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 10px;
            margin: 40px 0;
        }
        
        .pagination-luxe a, .pagination-luxe span {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 45px;
            height: 45px;
            border-radius: 8px;
            text-decoration: none;
            background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro));
            color: var(--cinza-suave);
            border: 1px solid var(--cinza-claro);
            transition: all 0.3s ease;
            font-weight: 300;
        }
        
        .pagination-luxe a:hover {
            background: linear-gradient(145deg, var(--cinza-escuro), var(--preto-medio));
            border-color: var(--dourado);
            color: var(--dourado);
            transform: translateY(-3px);
        }
        
        .pagination-luxe .active {
            background: linear-gradient(145deg, var(--dourado-escuro), var(--dourado));
            color: var(--preto-luxo);
            border-color: var(--dourado);
            font-weight: 500;
        }
        
        /* FOOTER */
        .luxe-footer {
            background: linear-gradient(to right, var(--preto-luxo), var(--preto-medio));
            border-top: 1px solid var(--cinza-claro);
            padding: 30px 0;
            margin-top: 50px;
            text-align: center;
        }
        
        .luxe-footer p {
            color: var(--cinza-suave);
            font-size: 14px;
            font-weight: 300;
            letter-spacing: 0.5px;
            margin-bottom: 10px;
        }
        
        .luxe-footer strong {
            color: var(--dourado);
            font-weight: 400;
        }
        
        /* RESPONSIVIDADE */
        @media (max-width: 1200px) {
            .luxe-container { padding: 0 15px; }
            .action-buttons { grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); }
        }
        
        @media (max-width: 992px) {
            .header-content { flex-direction: column; gap: 20px; }
            .user-info { border-right: none; padding-right: 0; }
            .stats-grid-luxe { grid-template-columns: repeat(2, 1fr); }
        }
        
        @media (max-width: 768px) {
            .controls-luxe { flex-direction: column; gap: 20px; }
            .stats-grid-luxe { grid-template-columns: 1fr; }
            .filtros-luxe { justify-content: center; }
            .table-container-luxe { overflow-x: auto; }
            .table-luxe { min-width: 1300px; }
        }
        /* NOTIFICAÇÃO DE VENCIMENTO */
        .notificacao-vencimento {
            background: linear-gradient(145deg, #7f1d1d, #450a0a);
            border-left: 5px solid var(--dourado);
            border-radius: 8px;
            padding: 15px 25px;
            margin: 20px 0 30px 0;
            box-shadow: 0 5px 20px rgba(212, 175, 55, 0.2);
            animation: pulse-notificacao 2s infinite;
        }

        @keyframes pulse-notificacao {
            0% { box-shadow: 0 5px 20px rgba(212, 175, 55, 0.2); }
            50% { box-shadow: 0 5px 30px rgba(212, 175, 55, 0.6); }
            100% { box-shadow: 0 5px 20px rgba(212, 175, 55, 0.2); }
        }

        .notificacao-conteudo {
            display: flex;
            align-items: center;
            gap: 20px;
            color: #fff;
            flex-wrap: wrap;
        }

        .notificacao-conteudo i {
            font-size: 32px;
            color: var(--dourado);
        }

        .notificacao-texto {
            flex: 1;
            font-size: 16px;
            line-height: 1.5;
        }

        .notificacao-texto strong {
            color: var(--dourado);
            font-weight: 600;
        }

        .btn-notificacao {
            background: var(--dourado);
            color: var(--preto-luxo);
            padding: 10px 25px;
            border-radius: 30px;
            text-decoration: none;
            font-weight: 600;
            letter-spacing: 0.5px;
            transition: all 0.3s ease;
            border: 1px solid var(--dourado);
            white-space: nowrap;
        }

        .btn-notificacao:hover {
            background: transparent;
            color: var(--dourado);
            transform: scale(1.05);
        }

        /* ===== ESTILOS DO TUTORIAL INTERATIVO ===== */
        .tutorial-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.7);
            backdrop-filter: blur(4px);
            z-index: 10000;
            display: flex;
            align-items: center;
            justify-content: center;
            animation: fadeIn 0.3s;
        }

        .tutorial-card {
            background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro));
            border: 2px solid var(--dourado);
            border-radius: 20px;
            padding: 40px;
            max-width: 500px;
            width: 90%;
            text-align: center;
            box-shadow: 0 20px 60px rgba(212, 175, 55, 0.3);
        }

        .tutorial-card h2 {
            color: var(--dourado);
            margin-bottom: 20px;
            font-size: 32px;
        }

        .tutorial-card p {
            color: var(--branco-gelo);
            margin-bottom: 30px;
            font-size: 18px;
        }

        .tutorial-card .btn-luxe {
            width: 100%;
            justify-content: center;
        }

        /* Tooltip do tutorial */
        .tutorial-tooltip {
            position: absolute;
            background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro));
            border: 2px solid var(--dourado);
            border-radius: 12px;
            padding: 20px;
            max-width: 350px;
            color: var(--branco-gelo);
            box-shadow: 0 15px 40px rgba(212, 175, 55, 0.3);
            z-index: 10002;
            pointer-events: auto;
            font-size: 16px;
            line-height: 1.5;
            transition: opacity 0.2s;
        }

        .tutorial-tooltip .tooltip-arrow {
            position: absolute;
            width: 0;
            height: 0;
            border-style: solid;
        }

        .tutorial-tooltip.top .tooltip-arrow {
            bottom: -10px;
            left: 50%;
            transform: translateX(-50%);
            border-width: 10px 10px 0 10px;
            border-color: var(--dourado) transparent transparent transparent;
        }

        .tutorial-tooltip.bottom .tooltip-arrow {
            top: -10px;
            left: 50%;
            transform: translateX(-50%);
            border-width: 0 10px 10px 10px;
            border-color: transparent transparent var(--dourado) transparent;
        }

        .tutorial-tooltip.left .tooltip-arrow {
            right: -10px;
            top: 50%;
            transform: translateY(-50%);
            border-width: 10px 0 10px 10px;
            border-color: transparent transparent transparent var(--dourado);
        }

        .tutorial-tooltip.right .tooltip-arrow {
            left: -10px;
            top: 50%;
            transform: translateY(-50%);
            border-width: 10px 10px 10px 0;
            border-color: transparent var(--dourado) transparent transparent;
        }

        .tutorial-highlight {
            position: relative;
            z-index: 10001 !important;
            box-shadow: 0 0 0 4px var(--dourado), 0 0 20px rgba(212, 175, 55, 0.8) !important;
            border-radius: 4px;
            transition: box-shadow 0.2s;
            pointer-events: auto !important;
        }

        .tutorial-skip {
            position: fixed;
            bottom: 20px;
            right: 20px;
            z-index: 10003;
            background: var(--cinza-escuro);
            border: 1px solid var(--cinza-claro);
            color: var(--cinza-suave);
            padding: 10px 20px;
            border-radius: 30px;
            cursor: pointer;
            font-size: 14px;
            transition: all 0.2s;
            pointer-events: auto;
            text-decoration: none;
        }

        .tutorial-skip:hover {
            border-color: var(--dourado);
            color: var(--dourado);
        }

        .tutorial-progress {
            position: fixed;
            bottom: 20px;
            left: 20px;
            z-index: 10003;
            background: var(--cinza-escuro);
            border: 1px solid var(--cinza-claro);
            color: var(--branco-gelo);
            padding: 8px 16px;
            border-radius: 30px;
            font-size: 14px;
            pointer-events: none;
        }

        /* Impedir interação com o resto da página durante o tutorial */
        body.tutorial-active {
            overflow: hidden;
        }

        body.tutorial-active .luxe-header,
        body.tutorial-active main,
        body.tutorial-active footer {
            pointer-events: none;
        }

        body.tutorial-active .tutorial-highlight,
        body.tutorial-active .tutorial-tooltip,
        body.tutorial-active .tutorial-skip,
        body.tutorial-active .tutorial-progress {
            pointer-events: auto;
        }

        body.tema-light {
    --preto-luxo: #f5f5f5;
    --preto-escuro: #e0e0e0;
    --preto-medio: #d0d0d0;
    --cinza-escuro: #b0b0b0;
    --cinza-medio: #a0a0a0;
    --cinza-claro: #888888;
    --cinza-suave: #666666;
    --dourado: #B8941F;
    --dourado-claro: #D4AF37;
    --dourado-escuro: #8B691F;
    --branco-gelo: #222222;
    --verde-sucesso: #10b981;
    --vermelho-alerta: #ef4444;
    --laranja-alerta: #f59e0b;
    --amarelo-alerta: #eab308;
}
    </style>
</head>
<body class="tema-<?php echo $tema_usuario; ?>">
     <?php if ($mostrar_tutorial): ?>
    <!-- Tela de boas-vindas inicial -->
    <div id="tutorialWelcome" class="tutorial-overlay">
        <div class="tutorial-card">
            <h2><i class="fas fa-graduation-cap"></i> Bem-vindo ao ValidityPro!</h2>
            <p>Vamos fazer um tour rápido. Primeiro, você precisa importar seus produtos. Clique em "Iniciar" para começar.</p>
            <button id="iniciarTutorial" class="btn-luxe" style="width: 100%;">
                <i class="fas fa-play"></i> Iniciar Tutorial
            </button>
        </div>
    </div>

    <div id="tutorialTooltip" class="tutorial-tooltip" style="display: none;">
        <div class="tooltip-arrow"></div>
        <div id="tutorialMensagem" style="margin-bottom: 15px;"></div>
        <div style="display: flex; gap: 10px; justify-content: flex-end;">
            <button id="tutorialNext" class="btn-luxe" style="padding: 8px 15px; font-size: 14px;">Próximo <i class="fas fa-chevron-right"></i></button>
        </div>
    </div>

    <a href="?pular_tutorial=1" id="tutorialSkip" class="tutorial-skip" style="display: none;">
        <i class="fas fa-times"></i> Pular tutorial
    </a>

    <div id="tutorialProgress" class="tutorial-progress" style="display: none;">
        Passo 1 de 1
    </div>

    <script>
        (function() {
            const steps = [
                {
                    element: '.action-buttons a[href="importar.php"]',
                    text: 'Clique no botão "Importar Planilhas" para começar a carregar seus produtos e lotes. Este é o primeiro passo para usar o sistema.',
                    placement: 'bottom'
                }
            ];

            let currentStep = 0;
            let synth = window.speechSynthesis;
            let utterance = null;

            const tooltip = document.getElementById('tutorialTooltip');
            const tooltipMsg = document.getElementById('tutorialMensagem');
            const nextBtn = document.getElementById('tutorialNext');
            const skipLink = document.getElementById('tutorialSkip');
            const progress = document.getElementById('tutorialProgress');
            const welcomeOverlay = document.getElementById('tutorialWelcome');

            // Função para obter voz feminina em português
            function getFemaleVoice() {
                return new Promise((resolve) => {
                    let voices = synth.getVoices();
                    if (voices.length === 0) {
                        synth.onvoiceschanged = () => {
                            voices = synth.getVoices();
                            resolve(chooseVoice(voices));
                        };
                    } else {
                        resolve(chooseVoice(voices));
                    }
                });
            }
            function chooseVoice(voices) {
                let voice = voices.find(v => v.lang === 'pt-BR' && v.name.includes('Maria')) ||
                            voices.find(v => v.lang === 'pt-BR' && v.name.includes('Google')) ||
                            voices.find(v => v.lang === 'pt-BR') ||
                            voices[0];
                return voice;
            }

            async function speak(text) {
                if (synth.speaking) synth.cancel();
                utterance = new SpeechSynthesisUtterance(text);
                utterance.lang = 'pt-BR';
                utterance.voice = await getFemaleVoice();
                utterance.rate = 1.2; // Mais rápido
                utterance.pitch = 1.0;
                synth.speak(utterance);
            }

            function removeHighlight() {
                document.querySelectorAll('.tutorial-highlight').forEach(el => el.classList.remove('tutorial-highlight'));
            }

            function positionTooltip(element, placement) {
                if (!element) return;
                const rect = element.getBoundingClientRect();
                const tooltipRect = tooltip.getBoundingClientRect();
                const scrollTop = window.scrollY || document.documentElement.scrollTop;
                const scrollLeft = window.scrollX || document.documentElement.scrollLeft;

                tooltip.classList.remove('top', 'bottom', 'left', 'right');
                tooltip.classList.add(placement);

                switch (placement) {
                    case 'bottom':
                        tooltip.style.top = (rect.bottom + scrollTop + 10) + 'px';
                        tooltip.style.left = (rect.left + scrollLeft + (rect.width / 2) - (tooltipRect.width / 2)) + 'px';
                        break;
                    case 'top':
                        tooltip.style.top = (rect.top + scrollTop - tooltipRect.height - 10) + 'px';
                        tooltip.style.left = (rect.left + scrollLeft + (rect.width / 2) - (tooltipRect.width / 2)) + 'px';
                        break;
                    case 'left':
                        tooltip.style.top = (rect.top + scrollTop + (rect.height / 2) - (tooltipRect.height / 2)) + 'px';
                        tooltip.style.left = (rect.left + scrollLeft - tooltipRect.width - 10) + 'px';
                        break;
                    case 'right':
                        tooltip.style.top = (rect.top + scrollTop + (rect.height / 2) - (tooltipRect.height / 2)) + 'px';
                        tooltip.style.left = (rect.right + scrollLeft + 10) + 'px';
                        break;
                }
            }

            function showStep(index) {
                if (index >= steps.length) {
                    // Último passo: redireciona para importar.php com parâmetro tutorial
                    window.location.href = 'importar.php?tutorial=1';
                    return;
                }
                const step = steps[index];
                removeHighlight();
                const element = document.querySelector(step.element);
                if (!element) {
                    setTimeout(() => showStep(index), 500);
                    return;
                }
                element.scrollIntoView({ behavior: 'smooth', block: 'center' });
                element.classList.add('tutorial-highlight');
                tooltipMsg.innerHTML = step.text;
                positionTooltip(element, step.placement);
                tooltip.style.display = 'block';
                progress.style.display = 'block';
                speak(step.text);

                // Adiciona listener para o clique no elemento
                const clickHandler = function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    element.removeEventListener('click', clickHandler);
                    // Redireciona para importar.php com tutorial
                    window.location.href = 'importar.php?tutorial=1';
                };
                element.addEventListener('click', clickHandler, { once: true });
            }

            document.getElementById('iniciarTutorial').addEventListener('click', function() {
                welcomeOverlay.style.display = 'none';
                skipLink.style.display = 'block';
                progress.style.display = 'block';
                showStep(0);
            });

            nextBtn.addEventListener('click', function() {
                showStep(currentStep + 1);
            });

            window.addEventListener('beforeunload', function() {
                if (synth.speaking) synth.cancel();
            });
        })();
    </script>
    <?php endif; ?>

    <!-- HEADER DE LUXO -->
<header class="luxe-header">
    <div class="luxe-container">
        <div class="header-content">
            <div class="logo-brand">
                <img src="sua_foto.jpg" alt="ValidityPro Logo" class="logo-img">
                <div class="brand-text">
                    <h1>ValidityPro</h1>
                    <p>Sistema Inteligente de Controle de Validade</p>
                </div>
            </div>
            <div class="user-actions">
    <a href="perfil.php" class="user-info-link" style="text-decoration: none; color: inherit;">
        <div class="user-info">
            <?php
            // Exibir foto de perfil ou placeholder
            $foto_path = 'uploads/perfil/' . ($user_data['foto_perfil'] ?? '');
            if (!empty($user_data['foto_perfil']) && file_exists($foto_path)) {
                echo '<img src="' . htmlspecialchars($foto_path) . '" alt="Avatar" class="user-avatar">';
            } else {
                // Mostrar iniciais do nome
                $iniciais = '';
                if (!empty($user_data['usuario_nome'])) {
                    $nomes = explode(' ', trim($user_data['usuario_nome']));
                    $iniciais = strtoupper(substr($nomes[0], 0, 1));
                    if (isset($nomes[1])) {
                        $iniciais .= strtoupper(substr($nomes[1], 0, 1));
                    }
                } else {
                    $iniciais = strtoupper(substr($user_data['usuario_login'] ?? 'U', 0, 2));
                }
                echo '<div class="user-avatar-placeholder">' . htmlspecialchars($iniciais) . '</div>';
            }
            ?>
            <div>
                <p>Bem-vindo,</p>
                <strong><?php echo htmlspecialchars($user_data['usuario_nome'] ?? $user_data['usuario_login']); ?></strong>
            </div>
        </div>
    </a>
    <a href="logout.php" class="btn-luxe danger">
        <i class="fas fa-sign-out-alt"></i>
        Sair do Sistema
    </a>
</div>
        </div>
    </div>
</header>
    
    <main class="luxe-container">
        <!-- NOTIFICAÇÃO DE VENCIMENTO -->
        <?php if ($notificacao_vencimento): ?>
        <div class="notificacao-vencimento">
            <div class="notificacao-conteudo">
                <i class="fas fa-exclamation-triangle"></i>
                <div class="notificacao-texto">
                    <strong>Atenção!</strong> Sua assinatura vence em 
                    <strong><?php echo $notificacao_vencimento['dias_restantes']; ?> dia(s)</strong> 
                    (<?php echo date('d/m/Y', strtotime($notificacao_vencimento['data_expiracao'])); ?>). 
                    Renove agora para não perder o acesso.
                </div>
                <a href="renovar.php" class="btn-notificacao">Renovar Assinatura</a>
            </div>
        </div>
        <?php endif; ?>

        <!-- PAINEL DE AÇÕES -->
        <div class="action-panel">
            <div class="action-title">
                <i class="fas fa-cogs"></i>
                <h2>Painel de Controle</h2>
            </div>
            <div class="action-buttons">
                <a href="importar.php" class="btn-luxe">
                    <i class="fas fa-file-import"></i>
                    Importar Planilhas
                </a>
                <a href="diagnostico_tabelas.php" class="btn-luxe info">
                    <i class="fas fa-search"></i>
                    Diagnóstico Avançado
                </a>
                <a href="gerenciar_lotes.php" class="btn-luxe success">
                    <i class="fas fa-boxes"></i>
                    Gerenciar Lotes
                </a>
                <!-- NOVOS BOTÕES DE BACKUP -->
                <a href="backup.php" class="btn-luxe info">
                    <i class="fas fa-download"></i>
                    Fazer Backup
                </a>
                <a href="restaurar.php" class="btn-luxe warning">
                    <i class="fas fa-upload"></i>
                    Restaurar Backup
                </a>
            </div>
        </div>
        
        <!-- ESTATÍSTICAS -->
        <div class="stats-grid-luxe">
            <div class="stat-card-luxe">
                <h3><i class="fas fa-boxes"></i> Total em Estoque</h3>
                <div class="stat-number"><?php echo $row_geral['total_estoque'] ?? 0; ?></div>
                <p>Produtos com quantidade > 0</p>
            </div>
            <div class="stat-card-luxe info">
                <h3><i class="fas fa-calendar-check"></i> Com Validade</h3>
                <div class="stat-number"><?php echo $row_geral['total_com_validade'] ?? 0; ?></div>
                <p>Produtos com data de validade</p>
            </div>
            <div class="stat-card-luxe warning">
                <h3><i class="fas fa-exclamation-triangle"></i> Vencem em 30 dias</h3>
                <div class="stat-number"><?php echo $row_geral['total_vencendo_30'] ?? 0; ?></div>
                <p>Próximos do vencimento</p>
            </div>
            <div class="stat-card-luxe danger">
                <h3><i class="fas fa-skull-crossbones"></i> Vencidos</h3>
                <div class="stat-number"><?php echo $row_geral['total_vencidos'] ?? 0; ?></div>
                <p>Produtos vencidos</p>
            </div>
            <div class="stat-card-luxe success">
                <h3><i class="fas fa-layer-group"></i> Lotes Ativos</h3>
                <div class="stat-number"><?php echo $row_geral['lotes_ativos_geral'] ?? 0; ?></div>
                <p>Lotes com quantidade > 0</p>
            </div>
            <div class="stat-card-luxe">
                <h3><i class="fas fa-history"></i> Produtos com Lote</h3>
                <div class="stat-number"><?php echo $row_geral['produtos_com_lote'] ?? 0; ?></div>
                <p>Produtos com pelo menos 1 lote</p>
            </div>
        </div>
        
        <!-- FILTROS -->
        <div class="filtros-luxe">
            <span><i class="fas fa-filter"></i> Filtrar por:</span>
            <a href="index.php?ver=todos" class="<?php echo $ver_modo == 'todos' ? 'filtro-badge-luxe active' : 'filtro-badge-luxe'; ?>">
                <i class="fas fa-th-list"></i> Todos
            </a>
            <a href="index.php?ver=com_validade" class="<?php echo $ver_modo == 'com_validade' ? 'filtro-badge-luxe active' : 'filtro-badge-luxe'; ?>">
                <i class="fas fa-calendar-alt"></i> Com Validade
            </a>
            <a href="index.php?ver=sem_validade" class="<?php echo $ver_modo == 'sem_validade' ? 'filtro-badge-luxe active' : 'filtro-badge-luxe'; ?>">
                <i class="fas fa-calendar-times"></i> Sem Validade
            </a>
            <a href="index.php?ver=vencendo" class="<?php echo $ver_modo == 'vencendo' ? 'filtro-badge-luxe active' : 'filtro-badge-luxe'; ?>">
                <i class="fas fa-clock"></i> Próximos do Vencimento
            </a>
            <a href="index.php?ver=vencidos" class="<?php echo $ver_modo == 'vencidos' ? 'filtro-badge-luxe active' : 'filtro-badge-luxe'; ?>">
                <i class="fas fa-exclamation-circle"></i> Vencidos
            </a>
        </div>
        
        <!-- CONTROLES -->
        <div class="controls-luxe">
            <div class="controls-left">
                <span><i class="fas fa-list-ol"></i> Itens por página:</span>
                <select class="filter-select-luxe" onchange="window.location.href='?ver=<?php echo $ver_modo; ?>&itens='+this.value+'&pagina=1'">
                    <?php foreach ($opcoes_itens as $opcao): ?>
                        <option value="<?php echo $opcao; ?>" <?php echo ($itens_por_pagina == $opcao) ? 'selected' : ''; ?>>
                            <?php echo $opcao; ?> itens
                        </option>
                    <?php endforeach; ?>
                </select>
                
                <span class="page-info-luxe">
                    <i class="fas fa-chart-bar"></i>
                    Mostrando <?php echo min($itens_por_pagina, max(0, $total_registros - $offset)); ?> de <?php echo $total_registros; ?> produtos
                </span>
            </div>
            <div class="controls-right">
    <?php if ($total_registros > 0): ?>
        <button class="btn-luxe secondary" onclick="exportarCSV()">
            <i class="fas fa-file-export"></i>
            Exportar CSV
        </button>
        <a href="relatorio_completo.php?ver=<?php echo urlencode($ver_modo); ?>" target="_blank" class="btn-luxe info">
            <i class="fas fa-file-alt"></i>
            Relatório Completo
        </a>
    <?php endif; ?>
</div>
        </div>
        
        <!-- TABELA DE PRODUTOS COM EXPANSÃO DE LOTES -->
        <?php if ($total_registros > 0): ?>
            <div class="table-container-luxe">
                <div class="table-header-luxe">
                    <h3>
                        <i class="fas fa-box-open"></i>
                        Lista de Produtos em Estoque
                        <?php 
                            echo $ver_modo == 'com_validade' ? '(com validade)' : 
                                 ($ver_modo == 'sem_validade' ? '(sem validade)' : 
                                 ($ver_modo == 'vencendo' ? '(próximos do vencimento)' : 
                                 ($ver_modo == 'vencidos' ? '(vencidos)' : ''))); 
                        ?>
                    </h3>
                    <div style="margin-top: 10px; font-size: 13px; color: var(--cinza-suave);">
                        <i class="fas fa-info-circle"></i> 
                        <strong>Gestão de Lotes:</strong> Clique no botão <i class="fas fa-plus-circle"></i> para visualizar todos os lotes ativos.
                    </div>
                </div>
                
                <div style="overflow-x: auto;">
                    <table class="table-luxe" id="tabela-produtos">
                        <thead>
                            <tr>
                                <th><i class="fas fa-expand-alt"></i></th>
                                <th>#</th>
                                <th>Código</th>
                                <th>Nome do Material</th>
                                <th>Estoque Físico</th>
                                <th>Validade Próxima</th>
                                <th>Dias</th>
                                <th>Total Lotes</th>
                                <th>Soma Lotes</th>
                                <th>NF</th>
                                <th>Status</th>
                                <th>Última Atualização</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $contador = $offset + 1;
                            while ($row = $result->fetch_assoc()): 
                                $codigo_material = $row['codigo_material'];
                                $lotes_produto = $lotes_por_produto[$codigo_material] ?? [];
                                $json_lotes = json_encode($lotes_produto, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                                
                                $data_validade = $row['data_validade_proxima'];
                                $dias_para_vencer = null;
                                $dias_color = '';
                                $status_badge = 'status-sem';
                                $status_text = 'SEM VALIDADE';
                                
                                if ($data_validade) {
                                    $hoje = new DateTime(date('Y-m-d'));
                                    $validade = new DateTime($data_validade);
                                    $diferenca = $hoje->diff($validade);
                                    $dias_para_vencer = $diferenca->days;
                                    if ($diferenca->invert == 1) $dias_para_vencer = -$dias_para_vencer;
                                    
                                    if ($dias_para_vencer < 0) {
                                        $dias_color = 'color: var(--vermelho-alerta);';
                                        $status_badge = 'status-vencido';
                                        $status_text = 'VENCIDO';
                                    } elseif ($dias_para_vencer <= 90) {
                                        $dias_color = 'color: var(--vermelho-alerta);';
                                        $status_badge = 'status-critico';
                                        $status_text = 'CRÍTICO';
                                    } elseif ($dias_para_vencer <= 180) {
                                        $dias_color = 'color: var(--laranja-alerta);';
                                        $status_badge = 'status-atencao';
                                        $status_text = 'ATENÇÃO';
                                    } else {
                                        $dias_color = 'color: var(--verde-sucesso);';
                                        $status_badge = 'status-ok';
                                        $status_text = 'OK';
                                    }
                                }
                                
                                $numero_lote = $row['numero_lote_proximo'] ?? '';
                                $quantidade_total_lotes = $row['quantidade_total_lotes'] ?? 0;
                                $total_lotes_historico = $row['total_lotes_historico'] ?? 0;
                            ?>
                            <tr class="produto-row" data-codigo="<?php echo htmlspecialchars($codigo_material); ?>">
                                <td style="text-align: center;">
                                    <button class="expand-btn" data-lotes='<?php echo $json_lotes; ?>' onclick="toggleLotes(this)">
                                        <i class="fas fa-plus-circle"></i>
                                    </button>
                                </td>
                                <td><?php echo $contador; ?></td>
                                <td><strong><?php echo htmlspecialchars($row['codigo_material']); ?></strong></td>
                                <td><?php echo htmlspecialchars($row['nome_material']); ?></td>
                                <td style="text-align: center; font-weight: 500; color: var(--dourado-claro);">
                                    <?php echo number_format($row['total_fisico'], 0, ',', '.'); ?>
                                </td>
                                <td style="text-align: center;">
                                    <?php if ($data_validade): ?>
                                        <?php echo date('d/m/Y', strtotime($data_validade)); ?>
                                        <?php if ($row['referencia_validade']): ?>
                                            <div style="font-size: 11px; color: var(--cinza-suave); margin-top: 3px;">
                                                Ref: <?php echo htmlspecialchars($row['referencia_validade']); ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="color: var(--cinza-suave); font-style: italic;">-</span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align: center;">
                                    <?php if ($data_validade): ?>
                                        <span style="font-weight: 500; <?php echo $dias_color; ?>">
                                            <?php echo $dias_para_vencer; ?> dias
                                        </span>
                                    <?php else: ?>
                                        <span style="color: var(--cinza-suave); font-style: italic;">-</span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align: center; font-size: 12px; color: var(--cinza-suave);">
                                    <?php echo $total_lotes_historico; ?>
                                </td>
                                <td style="text-align: center;">
                                    <?php echo $quantidade_total_lotes > 0 ? number_format($quantidade_total_lotes, 0, ',', '.') : '0'; ?>
                                </td>
                                <td style="text-align: center; font-size: 12px;">
                                    <?php if (!empty($numero_lote)): ?>
                                        <span style="color: var(--dourado);" title="<?php echo htmlspecialchars($numero_lote); ?>">
                                            <?php 
                                                if (preg_match('/NF-(\d+)/', $numero_lote, $matches)) {
                                                    echo 'NF ' . $matches[1];
                                                } else {
                                                    echo htmlspecialchars(substr($numero_lote, 0, 20)) . (strlen($numero_lote) > 20 ? '...' : '');
                                                }
                                            ?>
                                        </span>
                                    <?php else: ?>
                                        <span style="color: var(--cinza-suave); font-style: italic;">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="status-badge <?php echo $status_badge; ?>">
                                        <?php echo $status_text; ?>
                                    </span>
                                </td>
                                <td>
                                    <?php echo date('d/m/Y H:i', strtotime($row['data_importacao'])); ?>
                                </td>
                            </tr>
                            <tr class="details-row" id="details-<?php echo md5($codigo_material); ?>">
                                <td colspan="12" class="details-cell">
                                    <div style="margin-bottom: 10px;">
                                        <strong style="color: var(--dourado);">Lotes ativos do produto <?php echo htmlspecialchars($codigo_material); ?></strong>
                                    </div>
                                    <table class="lotes-table">
                                        <thead>
                                            <tr>
                                                <th>NF</th>
                                                <th>Referência</th>
                                                <th>Quantidade</th>
                                                <th>Data Validade</th>
                                                <th>Dias</th>
                                                <th>Status</th>
                                                <th>Cadastro</th>
                                            </tr>
                                        </thead>
                                        <tbody id="lotes-body-<?php echo md5($codigo_material); ?>">
                                            <!-- Preenchido via JavaScript -->
                                        </tbody>
                                    </table>
                                </td>
                            </tr>
                            <?php 
                            $contador++;
                            endwhile; 
                            ?>
                        </tbody>
                    </table>
                </div>
            </div>
            
            <!-- PAGINAÇÃO -->
            <?php if ($total_paginas > 1): ?>
                <div class="pagination-luxe">
                    <?php if ($pagina_atual > 1): ?>
                        <a href="?ver=<?php echo $ver_modo; ?>&pagina=1&itens=<?php echo $itens_por_pagina; ?>">
                            <i class="fas fa-angle-double-left"></i>
                        </a>
                        <a href="?ver=<?php echo $ver_modo; ?>&pagina=<?php echo $pagina_atual - 1; ?>&itens=<?php echo $itens_por_pagina; ?>">
                            <i class="fas fa-angle-left"></i>
                        </a>
                    <?php endif; ?>
                    
                    <?php
                    $inicio = max(1, $pagina_atual - 2);
                    $fim = min($total_paginas, $pagina_atual + 2);
                    for ($i = $inicio; $i <= $fim; $i++):
                        if ($i == $pagina_atual):
                    ?>
                        <span class="active"><?php echo $i; ?></span>
                    <?php else: ?>
                        <a href="?ver=<?php echo $ver_modo; ?>&pagina=<?php echo $i; ?>&itens=<?php echo $itens_por_pagina; ?>"><?php echo $i; ?></a>
                    <?php endif; endfor; ?>
                    
                    <?php if ($pagina_atual < $total_paginas): ?>
                        <a href="?ver=<?php echo $ver_modo; ?>&pagina=<?php echo $pagina_atual + 1; ?>&itens=<?php echo $itens_por_pagina; ?>">
                            <i class="fas fa-angle-right"></i>
                        </a>
                        <a href="?ver=<?php echo $ver_modo; ?>&pagina=<?php echo $total_paginas; ?>&itens=<?php echo $itens_por_pagina; ?>">
                            <i class="fas fa-angle-double-right"></i>
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            
        <?php else: ?>
            <div class="action-panel" style="text-align: center; padding: 60px 20px;">
                <i class="fas fa-inbox" style="font-size: 80px; color: var(--cinza-claro); margin-bottom: 30px;"></i>
                <h2 style="color: var(--cinza-suave); font-weight: 300; margin-bottom: 20px;">📭 Nenhum produto encontrado</h2>
                <p style="color: var(--cinza-suave); margin-bottom: 30px; font-size: 16px;">
                    Não há produtos correspondentes aos filtros selecionados.
                </p>
                <a href="index.php?ver=todos" class="btn-luxe">
                    <i class="fas fa-eye"></i>
                    Ver todos os produtos
                </a>
            </div>
        <?php endif; ?>
    </main>
    
    <!-- FOOTER -->
    <footer class="luxe-footer">
        <div class="luxe-container">
            <p><strong>ValidityPro</strong> &copy; <?php echo date('Y'); ?> - Sistema desenvolvido por <strong>Talison Lucio</strong></p>
            <p>
                Modo: <strong><?php echo strtoupper(str_replace('_', ' ', $ver_modo)); ?></strong> | 
                Página <strong><?php echo $pagina_atual; ?></strong> de <strong><?php echo $total_paginas; ?></strong> | 
                Itens por página: <strong><?php echo $itens_por_pagina; ?></strong> |
                Lotes ativos: <strong><?php echo $row_geral['lotes_ativos_geral'] ?? 0; ?></strong>
            </p>
        </div>
    </footer>
    
    <script>
        function toggleLotes(btn) {
            const row = btn.closest('tr');
            const detailsRow = row.nextElementSibling;
            const lotesBody = detailsRow.querySelector('tbody[id^="lotes-body-"]');
            
            if (lotesBody.children.length > 0) {
                detailsRow.classList.toggle('show');
                const icon = btn.querySelector('i');
                if (detailsRow.classList.contains('show')) {
                    icon.classList.remove('fa-plus-circle');
                    icon.classList.add('fa-minus-circle');
                    btn.classList.add('active');
                } else {
                    icon.classList.remove('fa-minus-circle');
                    icon.classList.add('fa-plus-circle');
                    btn.classList.remove('active');
                }
                return;
            }
            
            let lotesData = btn.getAttribute('data-lotes');
            if (!lotesData || lotesData === 'null' || lotesData === '[]') {
                lotesBody.innerHTML = '<tr><td colspan="7" style="text-align: center; color: var(--cinza-suave); padding: 20px;">Nenhum lote ativo encontrado para este produto.</td></tr>';
                detailsRow.classList.add('show');
                const icon = btn.querySelector('i');
                icon.classList.remove('fa-plus-circle');
                icon.classList.add('fa-minus-circle');
                btn.classList.add('active');
                return;
            }
            
            try {
                const lotes = JSON.parse(lotesData);
                
                const grupos = {};
                lotes.forEach(lote => {
                    let nf = null;
                    if (lote.lote) {
                        const match = lote.lote.match(/NF-(\d+)/);
                        nf = match ? 'NF ' + match[1] : lote.lote;
                    }
                    const chave = nf || 'sem_nf_' + lote.id;
                    
                    if (!grupos[chave]) {
                        grupos[chave] = {
                            nfExibicao: nf || lote.lote || '-',
                            temData: false,
                            loteComData: null,
                            loteSemData: null,
                            todos: []
                        };
                    }
                    
                    grupos[chave].todos.push(lote);
                    
                    if (lote.data_validade) {
                        grupos[chave].temData = true;
                        if (!grupos[chave].loteComData || 
                            new Date(lote.data_validade) < new Date(grupos[chave].loteComData.data_validade)) {
                            grupos[chave].loteComData = lote;
                        }
                    } else {
                        if (!grupos[chave].loteSemData) {
                            grupos[chave].loteSemData = lote;
                        }
                    }
                });
                
                let html = '';
                const hoje = new Date();
                hoje.setHours(0, 0, 0, 0);
                
                Object.values(grupos).forEach(grupo => {
                    const lote = grupo.loteComData || grupo.loteSemData;
                    if (!lote) return;
                    
                    let diasTexto = '-';
                    let statusClasse = 'status-sem';
                    let statusTexto = 'SEM VALIDADE';
                    
                    if (lote.data_validade) {
                        const validade = new Date(lote.data_validade + 'T00:00:00');
                        const diffTime = validade - hoje;
                        const diffDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24));
                        diasTexto = diffDays + ' dias';
                        
                        if (diffDays < 0) {
                            statusClasse = 'status-vencido';
                            statusTexto = 'VENCIDO';
                        } else if (diffDays <= 90) {
                            statusClasse = 'status-critico';
                            statusTexto = 'CRÍTICO';
                        } else if (diffDays <= 180) {
                            statusClasse = 'status-atencao';
                            statusTexto = 'ATENÇÃO';
                        } else {
                            statusClasse = 'status-ok';
                            statusTexto = 'OK';
                        }
                    }
                    
                    html += `<tr>
                        <td>${grupo.nfExibicao}</td>
                        <td>${lote.referencia || '-'}</td>
                        <td style="text-align: center; color: var(--dourado-claro); font-weight: 500;">${parseInt(lote.quantidade_atual).toLocaleString('pt-BR')}</td>
                        <td style="text-align: center;">${lote.data_validade ? new Date(lote.data_validade).toLocaleDateString('pt-BR') : '-'}</td>
                        <td style="text-align: center;">${diasTexto}</td>
                        <td style="text-align: center;"><span class="status-badge ${statusClasse}" style="padding: 4px 12px;">${statusTexto}</span></td>
                        <td style="text-align: center;">${lote.data_criacao ? new Date(lote.data_criacao).toLocaleDateString('pt-BR') : '-'}</td>
                    </tr>`;
                });
                
                lotesBody.innerHTML = html;
                detailsRow.classList.add('show');
                const icon = btn.querySelector('i');
                icon.classList.remove('fa-plus-circle');
                icon.classList.add('fa-minus-circle');
                btn.classList.add('active');
                
            } catch (e) {
                console.error('Erro ao carregar lotes:', e);
                lotesBody.innerHTML = '<tr><td colspan="7" style="text-align: center; color: var(--vermelho-alerta); padding: 20px;">Erro ao carregar os lotes.</td></tr>';
                detailsRow.classList.add('show');
            }
        }
        
        function exportarCSV() {
            let csv = 'Código,Nome,Estoque Físico,Validade Próxima,Dias,Total Lotes,Soma Lotes,Nº Lote,Status,Última Atualização\n';
            
            const linhas = document.querySelectorAll('.table-luxe tbody .produto-row');
            linhas.forEach(linha => {
                const colunas = linha.querySelectorAll('td');
                const codigo = colunas[2].textContent.trim();
                const nome = colunas[3].textContent.trim();
                const estoque = colunas[4].textContent.trim().split('\n')[0].replace(/\./g, '');
                const validade = colunas[5].textContent.split('\n')[0].trim();
                const dias = colunas[6].textContent.trim();
                const totalLotes = colunas[7].textContent.trim();
                const qtdLotes = colunas[8].textContent.trim();
                const numLote = colunas[9].textContent.trim();
                const status = colunas[10].textContent.trim();
                const data = colunas[11].textContent.trim();
                
                csv += `"${codigo}","${nome}","${estoque}","${validade}","${dias}","${totalLotes}","${qtdLotes}","${numLote}","${status}","${data}"\n`;
            });
            
            const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement('a');
            const url = URL.createObjectURL(blob);
            link.setAttribute('href', url);
            link.setAttribute('download', `validitypro_${new Date().toISOString().slice(0,10)}.csv`);
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }
        
        function gerarRelatorioCompleto() {
            const relatorioWindow = window.open('', '_blank');
            let html = `
                <!DOCTYPE html>
                <html lang="pt-BR">
                <head>
                    <meta charset="UTF-8">
                    <title>Relatório Completo - ValidityPro</title>
                    <style>
                        body { font-family: Arial, sans-serif; margin: 20px; background: #1a1a1a; color: #f0f0f0; }
                        h1 { color: #D4AF37; }
                        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
                        th, td { border: 1px solid #454545; padding: 8px; text-align: left; }
                        th { background-color: #353535; color: #D4AF37; }
                        .status-vencido { color: #ef4444; }
                        .status-critico { color: #ef4444; }
                        .status-atencao { color: #f59e0b; }
                        .status-ok { color: #10b981; }
                        .status-sem { color: #888888; }
                    </style>
                </head>
                <body>
                    <h1>Relatório Completo - ValidityPro</h1>
                    <p>Data do relatório: ${new Date().toLocaleDateString('pt-BR')}</p>
                    <p>Modo de visualização: <?php echo $ver_modo; ?></p>
                    <p>Total de produtos: <?php echo $total_registros; ?></p>
                    <table>
                        <thead>
                            <tr>
                                <th>Código</th>
                                <th>Nome</th>
                                <th>Estoque</th>
                                <th>Validade</th>
                                <th>Dias</th>
                                <th>Total Lotes</th>
                                <th>Soma Lotes</th>
                                <th>Nº Lote</th>
                                <th>Status</th>
                                <th>Atualização</th>
                            </tr>
                        </thead>
                        <tbody>`;
            
            const linhas = document.querySelectorAll('.table-luxe tbody .produto-row');
            linhas.forEach(linha => {
                const colunas = linha.querySelectorAll('td');
                html += `<tr>
                    <td>${colunas[2].textContent.trim()}</td>
                    <td>${colunas[3].textContent.trim()}</td>
                    <td>${colunas[4].textContent.trim().split('\n')[0]}</td>
                    <td>${colunas[5].textContent.split('\n')[0].trim()}</td>
                    <td>${colunas[6].textContent.trim()}</td>
                    <td>${colunas[7].textContent.trim()}</td>
                    <td>${colunas[8].textContent.trim()}</td>
                    <td>${colunas[9].textContent.trim()}</td>
                    <td>${colunas[10].textContent.trim()}</td>
                    <td>${colunas[11].textContent.trim()}</td>
                </tr>`;
            });
            
            html += `</tbody>
                    </table>
                    <script>
                        window.onload = function() { window.print(); }
                    <\/script>
                </body>
                </html>`;
            
            relatorioWindow.document.write(html);
            relatorioWindow.document.close();
        }
        
        document.addEventListener('DOMContentLoaded', function() {
            document.body.style.opacity = '0';
            document.body.style.transition = 'opacity 0.5s ease';
            setTimeout(function() { document.body.style.opacity = '1'; }, 100);
        });
    </script>
    
    <?php
    $stmt->close();
    $conn->close();
    ?>
</body>
</html>