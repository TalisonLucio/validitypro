<?php
session_start();

// Se veio do tutorial (parâmetro tutorial=1)
$mostrar_tutorial_import = isset($_GET['tutorial']) && $_GET['tutorial'] == 1;

if (!isset($_SESSION['usuario_id'])) {
    header("Location: login.php");
    exit();
}

include('config/database.php');
include('detectar_tipo_planilha.php');

$usuario_id = $_SESSION['usuario_id'];

// Mensagens de erro/sucesso
if (isset($_SESSION['erro'])) {
    echo '<div style="background: #ff4444; color: white; padding: 15px; margin: 20px; border-radius: 5px;">';
    echo '<strong>Erro:</strong> ' . $_SESSION['erro'];
    echo '</div>';
    unset($_SESSION['erro']);
}
if (isset($_SESSION['sucesso'])) {
    echo '<div style="background: #44ff44; color: black; padding: 15px; margin: 20px; border-radius: 5px;">';
    echo '<strong>Sucesso:</strong> ' . $_SESSION['sucesso'];
    echo '</div>';
    unset($_SESSION['sucesso']);
}

// Estatísticas
$sql_estoque = "SELECT COUNT(*) as total FROM estoque_atual WHERE usuario_id = ? AND total_fisico > 0";
$stmt_estoque = $conn->prepare($sql_estoque);
$stmt_estoque->bind_param("i", $usuario_id);
$stmt_estoque->execute();
$result_estoque = $stmt_estoque->get_result();
$row_estoque = $result_estoque->fetch_assoc();
$total_estoque = $row_estoque['total'];

$sql_validade = "SELECT COUNT(DISTINCT codigo_material) as total FROM validade_produtos WHERE usuario_id = ? AND status = 'ativo' AND quantidade_atual > 0";
$stmt_validade = $conn->prepare($sql_validade);
$stmt_validade->bind_param("i", $usuario_id);
$stmt_validade->execute();
$result_validade = $stmt_validade->get_result();
$row_validade = $result_validade->fetch_assoc();
$total_validade = $row_validade['total'];

$sql_cruzados = "SELECT COUNT(DISTINCT e.codigo_material) as total FROM estoque_atual e INNER JOIN validade_produtos v ON e.codigo_material = v.codigo_material WHERE e.usuario_id = ? AND v.usuario_id = ? AND e.total_fisico > 0 AND v.status = 'ativo' AND v.quantidade_atual > 0";
$stmt_cruzados = $conn->prepare($sql_cruzados);
$stmt_cruzados->bind_param("ii", $usuario_id, $usuario_id);
$stmt_cruzados->execute();
$result_cruzados = $stmt_cruzados->get_result();
$row_cruzados = $result_cruzados->fetch_assoc();
$total_cruzados = $row_cruzados['total'];

$sql_lotes_ativos = "SELECT COUNT(*) as total FROM validade_produtos WHERE usuario_id = ? AND status = 'ativo' AND quantidade_atual > 0";
$stmt_lotes_ativos = $conn->prepare($sql_lotes_ativos);
$stmt_lotes_ativos->bind_param("i", $usuario_id);
$stmt_lotes_ativos->execute();
$result_lotes_ativos = $stmt_lotes_ativos->get_result();
$row_lotes_ativos = $result_lotes_ativos->fetch_assoc();
$total_lotes_ativos = $row_lotes_ativos['total'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ValidityPro | Importar Planilhas</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* ESTILOS ORIGINAIS – MANTIDOS */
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
            --azul-info: #06b6d4;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', 'Helvetica Neue', Arial, sans-serif; }
        body { background: linear-gradient(135deg, var(--preto-escuro) 0%, var(--preto-medio) 100%); color: var(--branco-gelo); min-height: 100vh; line-height: 1.6; padding: 0; background-attachment: fixed; }
        .luxe-container { max-width: 1400px; margin: 0 auto; padding: 0 20px; }
        .luxe-header { background: linear-gradient(to right, var(--preto-luxo), var(--preto-medio)); border-bottom: 1px solid var(--dourado); box-shadow: 0 4px 30px rgba(212,175,55,0.1); padding: 15px 0; position: sticky; top: 0; z-index: 1000; backdrop-filter: blur(10px); }
        .header-content { display: flex; justify-content: space-between; align-items: center; }
        .logo-brand { display: flex; align-items: center; gap: 20px; }
        .logo-img { width: 70px; height: 70px; border-radius: 50%; object-fit: cover; border: 2px solid var(--dourado); box-shadow: 0 0 20px rgba(212,175,55,0.3); transition: transform 0.3s ease; }
        .logo-img:hover { transform: scale(1.05); }
        .brand-text h1 { font-size: 28px; font-weight: 300; letter-spacing: 2px; color: var(--dourado); text-transform: uppercase; margin-bottom: 5px; }
        .brand-text p { font-size: 14px; color: var(--cinza-suave); letter-spacing: 1px; font-weight: 300; }
        .user-actions { display: flex; align-items: center; gap: 25px; }
        .user-info { text-align: right; border-right: 1px solid var(--cinza-claro); padding-right: 25px; }
        .user-info p { font-size: 14px; color: var(--cinza-suave); margin-bottom: 5px; }
        .user-info strong { color: var(--dourado); font-weight: 500; font-size: 16px; }
        .btn-luxe { display: inline-flex; align-items: center; gap: 10px; background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro)); color: var(--dourado); padding: 12px 25px; text-decoration: none; border-radius: 8px; border: 1px solid var(--cinza-claro); font-weight: 500; letter-spacing: 0.5px; transition: all 0.3s ease; box-shadow: 0 4px 15px rgba(0,0,0,0.3); position: relative; overflow: hidden; cursor: pointer; }
        .btn-luxe:before { content: ''; position: absolute; top: 0; left: -100%; width: 100%; height: 100%; background: linear-gradient(90deg, transparent, rgba(212,175,55,0.1), transparent); transition: left 0.6s; }
        .btn-luxe:hover:before { left: 100%; }
        .btn-luxe:hover { background: linear-gradient(145deg, var(--cinza-escuro), var(--preto-medio)); border-color: var(--dourado); box-shadow: 0 6px 25px rgba(212,175,55,0.2); transform: translateY(-2px); }
        .btn-luxe.primary { background: linear-gradient(145deg, var(--dourado-escuro), var(--dourado)); color: var(--preto-luxo); border-color: var(--dourado); }
        .btn-luxe.warning { background: linear-gradient(145deg, #78350f, #451a03); border-color: #f59e0b; color: #fcd34d; }
        .btn-luxe.info { background: linear-gradient(145deg, #0e7490, #164e63); border-color: var(--azul-info); color: #67e8f9; }
        .btn-luxe.nf { background: linear-gradient(145deg, #374151, #1f2937); border-color: #94a3b8; color: #e2e8f0; }
        .btn-luxe.secondary { background: linear-gradient(145deg, var(--cinza-escuro), var(--cinza-medio)); border-color: var(--cinza-suave); color: var(--branco-gelo); }
        .action-panel { background: linear-gradient(to bottom, rgba(26,26,26,0.9), rgba(17,17,17,0.95)); border: 1px solid var(--cinza-claro); border-radius: 12px; padding: 30px; margin: 30px 0; box-shadow: 0 10px 40px rgba(0,0,0,0.4); backdrop-filter: blur(10px); }
        .action-title { display: flex; align-items: center; gap: 15px; margin-bottom: 30px; padding-bottom: 20px; border-bottom: 1px solid var(--cinza-medio); }
        .action-title i { color: var(--dourado); font-size: 28px; }
        .action-title h2 { font-size: 24px; font-weight: 400; color: var(--branco-gelo); letter-spacing: 1px; }
        .action-buttons { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stats-grid-luxe { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin: 30px 0; }
        .stat-card-luxe { background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro)); padding: 20px; border-radius: 10px; border: 1px solid var(--cinza-claro); text-align: center; transition: all 0.3s ease; position: relative; overflow: hidden; box-shadow: 0 8px 30px rgba(0,0,0,0.3); }
        .stat-card-luxe:before { content: ''; position: absolute; top: 0; left: 0; width: 100%; height: 4px; background: var(--dourado); }
        .stat-card-luxe.warning:before { background: var(--laranja-alerta); }
        .stat-card-luxe.info:before { background: var(--azul-info); }
        .stat-card-luxe.success:before { background: var(--verde-sucesso); }
        .stat-card-luxe.nf:before { background: #94a3b8; }
        .stat-card-luxe h3 { color: var(--cinza-suave); font-size: 14px; font-weight: 400; margin-bottom: 10px; letter-spacing: 1px; text-transform: uppercase; }
        .stat-card-luxe .stat-number { font-size: 32px; font-weight: 300; color: var(--dourado); margin: 10px 0; text-shadow: 0 2px 10px rgba(212,175,55,0.3); }
        .stat-card-luxe p { color: var(--cinza-suave); font-size: 12px; font-weight: 300; }
        .tabs-luxe { display: flex; margin: 30px 0; border-bottom: 2px solid var(--cinza-claro); gap: 5px; }
        .tab-luxe { padding: 15px 30px; background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro)); color: var(--cinza-suave); border: 1px solid var(--cinza-claro); border-bottom: none; border-radius: 8px 8px 0 0; cursor: pointer; font-weight: 500; letter-spacing: 0.5px; transition: all 0.3s ease; display: flex; align-items: center; gap: 10px; }
        .tab-luxe:hover { background: linear-gradient(145deg, var(--cinza-escuro), var(--preto-medio)); color: var(--dourado); }
        .tab-luxe.active { background: linear-gradient(145deg, var(--dourado-escuro), var(--dourado)); color: var(--preto-luxo); border-color: var(--dourado); position: relative; top: 2px; }
        .tab-content-luxe { display: none; background: linear-gradient(145deg, rgba(26,26,26,0.9), rgba(17,17,17,0.95)); border: 1px solid var(--cinza-claro); border-radius: 0 8px 8px 8px; padding: 40px; margin-top: -2px; box-shadow: 0 10px 40px rgba(0,0,0,0.3); }
        .tab-content-luxe.active { display: block; animation: fadeIn 0.5s ease; }
        .upload-area-luxe { border: 2px dashed var(--dourado); padding: 50px 30px; text-align: center; margin: 30px 0; border-radius: 12px; background: rgba(212,175,55,0.05); transition: all 0.3s ease; }
        .upload-area-luxe:hover { background: rgba(212,175,55,0.1); border-color: var(--dourado-claro); }
        .upload-area-luxe h3 { color: var(--dourado); font-size: 22px; font-weight: 400; margin-bottom: 15px; display: flex; align-items: center; justify-content: center; gap: 15px; }
        .upload-area-luxe p { color: var(--cinza-suave); font-size: 16px; margin-bottom: 30px; }
        .instructions-luxe { background: linear-gradient(145deg, rgba(6,182,212,0.1), rgba(6,182,212,0.05)); padding: 25px; border-radius: 10px; margin: 25px 0; border-left: 4px solid var(--azul-info); }
        .instructions-luxe.nf { background: linear-gradient(145deg, rgba(148,163,184,0.1), rgba(148,163,184,0.05)); border-left: 4px solid #94a3b8; }
        .instructions-luxe h3 { color: var(--azul-info); font-size: 18px; font-weight: 500; margin-bottom: 15px; display: flex; align-items: center; gap: 10px; }
        .instructions-luxe.nf h3 { color: #94a3b8; }
        .instructions-luxe ul { list-style: none; padding-left: 10px; }
        .instructions-luxe li { color: var(--branco-gelo); margin-bottom: 10px; padding-left: 25px; position: relative; }
        .instructions-luxe li:before { content: '✓'; position: absolute; left: 0; color: var(--azul-info); font-weight: bold; }
        .instructions-luxe.nf li:before { color: #94a3b8; }
        .input-luxe { width: 100%; max-width: 400px; padding: 15px 20px; background: rgba(255,255,255,0.05); border: 1px solid var(--cinza-medio); border-radius: 8px; color: var(--branco-gelo); font-size: 16px; transition: all 0.3s ease; outline: none; margin: 20px auto; display: block; }
        .input-luxe:focus { border-color: var(--dourado); box-shadow: 0 0 0 3px rgba(212,175,55,0.2); background: rgba(255,255,255,0.08); }
        .file-info-luxe { background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro)); padding: 20px; border-radius: 8px; margin: 20px auto; max-width: 100%; border: 1px solid var(--cinza-claro); display: none; text-align: left; overflow-x: auto; }
        .file-info-luxe p { color: var(--cinza-suave); margin-bottom: 8px; font-size: 14px; }
        .file-info-luxe strong { color: var(--dourado); font-weight: 500; }
        .file-list-item { border-bottom: 1px solid var(--cinza-medio); padding: 8px 0; display: flex; justify-content: space-between; align-items: center; }
        .file-list-item:last-child { border-bottom: none; }
        .file-badge { background: var(--dourado); color: var(--preto-luxo); padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: bold; }
        .loading-luxe { display: none; text-align: center; margin: 40px 0; padding: 30px; background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro)); border-radius: 12px; border: 1px solid var(--cinza-claro); }
        .spinner-luxe { width: 60px; height: 60px; border: 4px solid rgba(212,175,55,0.1); border-top: 4px solid var(--dourado); border-radius: 50%; animation: spin 1s linear infinite; margin: 0 auto 20px; }
        .luxe-footer { background: linear-gradient(to right, var(--preto-luxo), var(--preto-medio)); border-top: 1px solid var(--cinza-claro); padding: 30px 0; margin-top: 50px; text-align: center; }
        .luxe-footer p { color: var(--cinza-suave); font-size: 14px; font-weight: 300; letter-spacing: 0.5px; margin-bottom: 10px; }
        .luxe-footer strong { color: var(--dourado); font-weight: 400; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        @media (max-width: 768px) {
            .luxe-container { padding: 0 15px; }
            .header-content { flex-direction: column; gap: 20px; }
            .user-actions { width: 100%; justify-content: center; }
            .tabs-luxe { flex-direction: column; }
            .tab-luxe { border-radius: 8px; margin-bottom: 5px; }
            .tab-content-luxe { border-radius: 8px; padding: 25px; }
            .upload-area-luxe { padding: 30px 20px; }
        }
        /* ESTILO ADICIONAL PARA O SELECT DE NF (não será mais usado, mas mantido por segurança) */
        .nf-select-wrapper {
            margin-bottom: 30px;
            text-align: left;
            max-width: 500px;
            margin-left: auto;
            margin-right: auto;
        }
        .nf-select-wrapper label {
            display: block;
            color: var(--dourado);
            margin-bottom: 10px;
            font-size: 16px;
            font-weight: 500;
        }
        .nf-select-luxe {
            width: 100%;
            padding: 12px 20px;
            background: rgba(255,255,255,0.05);
            border: 1px solid var(--cinza-medio);
            border-radius: 8px;
            color: var(--branco-gelo);
            font-size: 16px;
            outline: none;
            transition: all 0.3s ease;
        }
        .nf-select-luxe:focus {
            border-color: var(--dourado);
            box-shadow: 0 0 0 3px rgba(212,175,55,0.2);
        }
        .nf-select-luxe option {
            background: var(--preto-medio);
            color: var(--branco-gelo);
        }

        /* Estilos para o tutorial no importar.php (mantido) */
        .tutorial-overlay-import {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.8);
            backdrop-filter: blur(5px);
            z-index: 20000;
            display: none;
            align-items: center;
            justify-content: center;
            animation: fadeIn 0.3s;
        }
        .tutorial-card-import {
            background: linear-gradient(145deg, var(--preto-medio), var(--cinza-escuro));
            border: 2px solid var(--dourado);
            border-radius: 20px;
            padding: 30px;
            max-width: 600px;
            width: 90%;
            text-align: center;
            box-shadow: 0 20px 60px rgba(212, 175, 55, 0.3);
        }
        .tutorial-gif {
            max-width: 100%;
            border-radius: 10px;
            border: 2px solid var(--dourado);
            margin-bottom: 20px;
        }
        .tutorial-skip-import {
            position: fixed;
            bottom: 20px;
            right: 20px;
            background: var(--cinza-escuro);
            border: 1px solid var(--cinza-claro);
            color: var(--cinza-suave);
            padding: 10px 20px;
            border-radius: 30px;
            text-decoration: none;
            z-index: 20001;
            font-size: 14px;
        }
        .tutorial-skip-import:hover {
            border-color: var(--dourado);
            color: var(--dourado);
        }
        .tutorial-highlight-tab {
            position: relative;
            z-index: 20001 !important;
            box-shadow: 0 0 0 4px var(--dourado), 0 0 20px rgba(212, 175, 55, 0.8) !important;
            border-radius: 8px;
        }
    </style>
</head>
<body>
    <?php if ($mostrar_tutorial_import): ?>
    <!-- Tutorial interativo por abas (mantido) -->
    <div id="tutorialImportOverlay" class="tutorial-overlay-import" style="display: flex;">
        <div class="tutorial-card-import">
            <div id="tutorialGifContainer">
                <img id="tutorialGif" src="" alt="Tutorial" class="tutorial-gif">
            </div>
            <div id="tutorialTextoImport" style="margin-bottom: 20px; color: var(--branco-gelo);"></div>
            <div style="display: flex; gap: 10px; justify-content: center;">
                <button id="tutorialAnteriorImport" class="btn-luxe secondary" style="display: none;">Anterior</button>
                <button id="tutorialProximoImport" class="btn-luxe" style="display: none;">Próximo <i class="fas fa-chevron-right"></i></button>
            </div>
        </div>
    </div>

    <a href="importar.php" id="tutorialSkipImport" class="tutorial-skip-import">
        <i class="fas fa-times"></i> Pular tutorial
    </a>

    <script>
    (function() {
        // Definição dos passos do tutorial (mantido igual)
        const steps = [
            {
                tab: 'estoque',
                text: 'Na aba "Estoque (SGI)", você importa o relatório de estoque do sistema SGI. O arquivo deve conter Código, Descrição e Quantidade. Veja o GIF abaixo.',
                gif: 'tutorial_estoque.gif',
                element: '.tab-luxe[onclick="openTab(\'estoque\')"]'
            },
            {
                tab: 'validade',
                text: 'Na aba "Validade (Comptar)", importe as planilhas de validade. O formato esperado é separado por ponto e vírgula. Você pode incluir uma coluna "NF" para especificar a nota fiscal correspondente. Se não incluir, o sistema tentará encontrar automaticamente a NF com base no código do produto.',
                gif: 'tutorial_validade.gif',
                element: '.tab-luxe[onclick="openTab(\'validade\')"]'
            },
            {
                tab: 'nf',
                text: 'Na aba "Nota Fiscal (NF)", faça upload dos arquivos CSV contendo as notas fiscais. O sistema extrai automaticamente os números das NF e associa aos produtos.',
                gif: 'tutorial_nf.gif',
                element: '.tab-luxe[onclick="openTab(\'nf\')"]'
            },
            {
                tab: 'cruzamento',
                text: 'Na aba "Cruzar Dados", você visualiza estatísticas do cruzamento entre estoque e validade, e pode acessar relatórios.',
                gif: 'tutorial_cruzamento.gif',
                element: '.tab-luxe[onclick="openTab(\'cruzamento\')"]',
                isLast: true
            }
        ];

        let currentStep = 0;
        let synth = window.speechSynthesis;
        let utterance = null;

        const overlay = document.getElementById('tutorialImportOverlay');
        const gifImg = document.getElementById('tutorialGif');
        const textoDiv = document.getElementById('tutorialTextoImport');
        const anteriorBtn = document.getElementById('tutorialAnteriorImport');
        const proximoBtn = document.getElementById('tutorialProximoImport');
        const skipLink = document.getElementById('tutorialSkipImport');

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
            utterance.rate = 1.2;
            utterance.pitch = 1.0;
            synth.speak(utterance);
        }

        function removeHighlight() {
            document.querySelectorAll('.tutorial-highlight-tab').forEach(el => el.classList.remove('tutorial-highlight-tab'));
        }

        function openTabByName(tabName) {
            const tabElement = document.querySelector(`.tab-luxe[onclick="openTab('${tabName}')"]`);
            if (tabElement) {
                tabElement.click();
            }
        }

        function showStep(index) {
            if (index >= steps.length) {
                overlay.style.display = 'none';
                if (synth.speaking) synth.cancel();
                window.location.href = 'index.php?tutorial_concluido=1';
                return;
            }

            currentStep = index;
            const step = steps[index];
            removeHighlight();

            openTabByName(step.tab);

            textoDiv.innerHTML = step.text;
            gifImg.src = step.gif;

            const tabElement = document.querySelector(step.element);
            if (tabElement) {
                tabElement.classList.add('tutorial-highlight-tab');
                tabElement.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }

            speak(step.text);

            anteriorBtn.style.display = index > 0 ? 'inline-flex' : 'none';
            if (step.isLast) {
                proximoBtn.style.display = 'inline-flex';
                proximoBtn.innerHTML = 'Finalizar <i class="fas fa-check"></i>';
                proximoBtn.onclick = function() {
                    window.location.href = 'index.php?tutorial_concluido=1';
                };
            } else {
                proximoBtn.style.display = 'inline-flex';
                proximoBtn.innerHTML = 'Próximo <i class="fas fa-chevron-right"></i>';
                proximoBtn.onclick = function() {
                    showStep(currentStep + 1);
                };
            }

            if (!step.isLast && tabElement) {
                const clickHandler = function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    tabElement.removeEventListener('click', clickHandler);
                    showStep(currentStep + 1);
                };
                tabElement.addEventListener('click', clickHandler, { once: true });
            }
        }

        anteriorBtn.addEventListener('click', function() {
            if (currentStep > 0) {
                showStep(currentStep - 1);
            }
        });

        window.addEventListener('load', function() {
            showStep(0);
        });

        skipLink.addEventListener('click', function(e) {
            e.preventDefault();
            if (synth.speaking) synth.cancel();
            window.location.href = 'importar.php';
        });

        window.addEventListener('beforeunload', function() {
            if (synth.speaking) synth.cancel();
        });
    })();
    </script>
    <?php endif; ?>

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
                    <div class="user-info">
                        <p>Bem-vindo,</p>
                        <strong><?php echo htmlspecialchars($_SESSION['usuario_login']); ?></strong>
                    </div>
                    <a href="logout.php" class="btn-luxe secondary">
                        <i class="fas fa-sign-out-alt"></i>
                        Sair
                    </a>
                </div>
            </div>
        </div>
    </header>
    
    <main class="luxe-container">
        <div class="action-panel">
            <div class="action-title">
                <i class="fas fa-file-import"></i>
                <h2>Importar Planilhas</h2>
            </div>
            
            <div class="action-buttons">
                <a href="index.php" class="btn-luxe secondary">
                    <i class="fas fa-arrow-left"></i>
                    Voltar para Estoque
                </a>
                <!-- Botões removidos conforme solicitado -->
            </div>
            
            <div class="tabs-luxe">
                <div class="tab-luxe active" onclick="openTab('estoque')">
                    <i class="fas fa-boxes"></i>
                    Estoque (SGI)
                </div>
                <div class="tab-luxe" onclick="openTab('validade')">
                    <i class="fas fa-calendar-alt"></i>
                    Validade (Comptar)
                </div>
                <div class="tab-luxe" onclick="openTab('nf')">
                    <i class="fas fa-file-invoice"></i>
                    Nota Fiscal (NF)
                </div>
                <div class="tab-luxe" onclick="openTab('cruzamento')">
                    <i class="fas fa-sync-alt"></i>
                    Cruzar Dados
                </div>
            </div>
            
            <!-- ABA 1: ESTOQUE (mantida igual) -->
            <div id="estoque" class="tab-content-luxe active">
                <div class="instructions-luxe">
                    <h3><i class="fas fa-info-circle"></i> Instruções para Importação do Estoque (SGI)</h3>
                    <ul>
                        <li>Exporte o relatório de estoque do sistema SGI em formato CSV ou XLSX</li>
                        <li>Certifique-se que o arquivo contenha as colunas: Código, Descrição, Quantidade</li>
                        <li>O sistema irá processar automaticamente os dados</li>
                        <li>Apenas produtos com quantidade maior que zero serão importados</li>
                        <li>Esta operação substituirá os dados anteriores de estoque</li>
                        <li><strong>Suporte a apenas 1 arquivo por vez.</strong></li>
                    </ul>
                </div>
                
                <div class="upload-area-luxe">
                    <h3><i class="fas fa-file-import"></i> Selecione o arquivo de estoque</h3>
                    <p>Arraste ou clique para selecionar arquivo CSV ou XLSX do sistema SGI</p>
                    
                    <form action="importar_action.php" method="POST" enctype="multipart/form-data" id="uploadFormEstoque">
                        <input type="hidden" name="tipo_importacao" value="estoque">
                        <input type="file" 
                               name="arquivo" 
                               id="arquivoEstoque" 
                               accept=".csv,.xlsx,.xls" 
                               required 
                               class="input-luxe"
                               onchange="handleFileSelectEstoque(event)">
                        
                        <div id="fileInfoEstoque" class="file-info-luxe">
                            <p><strong>Arquivo selecionado:</strong> <span id="fileNameEstoque"></span></p>
                            <p><strong>Tamanho:</strong> <span id="fileSizeEstoque"></span></p>
                            <p><strong>Tipo:</strong> <span id="fileTypeEstoque"></span></p>
                        </div>
                        
                        <div style="display: flex; gap: 15px; justify-content: center; margin-top: 30px;">
                            <button type="submit" class="btn-luxe primary" id="submitBtnEstoque">
                                <i class="fas fa-upload"></i>
                                Importar Estoque
                            </button>
                            <button type="button" onclick="location.href='index.php'" class="btn-luxe secondary">
                                <i class="fas fa-times"></i>
                                Cancelar
                            </button>
                        </div>
                    </form>
                </div>
                
                <div class="instructions-luxe" style="margin-top: 30px; background: linear-gradient(145deg, rgba(245,158,11,0.1), rgba(245,158,11,0.05)); border-left: 4px solid var(--laranja-alerta);">
                    <h3 style="color: var(--laranja-alerta);"><i class="fas fa-exclamation-triangle"></i> Possíveis Problemas e Soluções</h3>
                    <ul>
                        <li><strong>Arquivo não carrega?</strong> Verifique se é CSV ou XLSX válido</li>
                        <li><strong>Erro de colunas?</strong> O arquivo deve conter: Código, Descrição e Quantidade</li>
                        <li><strong>Caracteres especiais?</strong> Salve o arquivo com codificação UTF-8</li>
                        <li><strong>Limite de tamanho?</strong> Arquivos até 50MB são permitidos</li>
                    </ul>
                </div>
            </div>
            
            <!-- ABA 2: VALIDADE (NOVA VERSÃO SEM SELECT DE NF) -->
            <div id="validade" class="tab-content-luxe">
                <div class="instructions-luxe">
                    <h3><i class="fas fa-calendar-alt"></i> Importar Planilhas de Validade</h3>
                    <p>Formato esperado (separado por ponto e vírgula):</p>
                    <ul>
                        <li><strong>Código</strong> do material – <strong>obrigatório</strong></li>
                        <li><strong>Descrição</strong> (opcional)</li>
                        <li><strong>Data de contagem</strong> (DD/MM/AAAA) – opcional</li>
                        <li><strong>Tipo</strong> (ex: DATA DE VALIDADE) – opcional</li>
                        <li><strong>Referência</strong> (ex: jun/26) – <strong>obrigatório</strong></li>
                        <li><strong>Localizações</strong> (opcional)</li>
                        <li><strong>Quantidade</strong> – <strong>obrigatório</strong></li>
                        <li><strong>NF</strong> (opcional) – se preenchido, será usado para vincular à NF específica. Se não, o sistema tentará encontrar automaticamente a NF correspondente baseada no código do produto.</li>
                    </ul>
                    <p><strong>Exemplo:</strong> 53013;PULSE BALM...;14/10/2025;DATA DE VALIDADE;jun/26;26;2;392174</p>
                    <p style="margin-top: 15px; color: var(--dourado);">
                        <i class="fas fa-info-circle"></i> <strong>Vinculação automática:</strong> Se houver apenas uma NF ativa para um determinado código, o sistema a usará automaticamente. Se houver múltiplas, você deve especificar a NF na coluna "NF" da planilha.
                    </p>
                </div>
                
                <div class="upload-area-luxe">
                    <h3><i class="fas fa-file-import"></i> Selecione os arquivos de validade</h3>
                    <p>Arraste ou clique para selecionar múltiplos arquivos CSV (separados por ponto e vírgula)</p>
                    
                    <form action="processar_validade.php" method="POST" enctype="multipart/form-data" id="uploadFormValidade">
                        <input type="file"
                               name="arquivos_validade[]"
                               id="arquivoValidade"
                               accept=".csv"
                               required
                               multiple
                               class="input-luxe"
                               onchange="handleMultipleFilesSelect(event, 'Validade')">

                        <div id="fileInfoValidade" class="file-info-luxe">
                            <p><strong><span id="fileCountValidade">0</span> arquivo(s) selecionado(s):</strong></p>
                            <div id="fileListValidade"></div>
                            <p style="margin-top: 10px;"><i class="fas fa-exclamation-triangle" style="color: var(--laranja-alerta);"></i> Cada arquivo deve ter no máximo 50MB.</p>
                        </div>

                        <div style="display: flex; gap: 15px; justify-content: center; margin-top: 30px;">
                            <button type="submit" class="btn-luxe warning" id="submitBtnValidade">
                                <i class="fas fa-calendar-check"></i>
                                Importar Validades
                            </button>
                            <button type="button" onclick="location.href='index.php'" class="btn-luxe secondary">
                                <i class="fas fa-times"></i>
                                Cancelar
                            </button>
                        </div>
                    </form>
                </div>
                
                <div class="instructions-luxe">
                    <h3><i class="fas fa-lightbulb"></i> Como funciona?</h3>
                    <ul>
                        <li>O sistema associa automaticamente a NF com base no código do produto.</li>
                        <li>Se houver apenas uma NF para aquele código, ela será usada.</li>
                        <li>Se houver múltiplas, você deve informar na planilha qual NF usar (coluna "NF").</li>
                        <li>A referência (ex: jun/26) é convertida para a data de validade (último dia do mês).</li>
                        <li>Lotes com a mesma NF, produto e referência têm suas quantidades somadas.</li>
                    </ul>
                </div>
            </div>
            
            <!-- ABA 3: NOTA FISCAL (NF) – mantida igual -->
            <div id="nf" class="tab-content-luxe">
                <div class="instructions-luxe nf">
                    <h3><i class="fas fa-file-invoice"></i> Instruções para Importação de Nota Fiscal</h3>
                    <ul>
                        <li>Exporte a planilha de Nota Fiscal no formato CSV</li>
                        <li>Certifique-se que contenha linhas com "NF-e:" ou "NFe:" seguido do número da nota</li>
                        <li>Os produtos devem estar organizados com as colunas: Seq., Código, Descrição, Qtd.</li>
                        <li>O sistema irá associar cada produto ao número da NF correspondente</li>
                        <li>Os produtos serão registrados como lotes separados por NF</li>
                        <li>O número da NF aparecerá como "Nº Lote" na página principal</li>
                        <li style="color: var(--dourado);"><strong>Novo:</strong> Agora você pode enviar até 10 arquivos CSV por vez (cada até 50MB).</li>
                    </ul>
                </div>
                
                <div class="upload-area-luxe" style="border-color: #94a3b8; background: rgba(148, 163, 184, 0.05);">
                    <h3 style="color: #94a3b8;"><i class="fas fa-file-invoice"></i> Selecione as planilhas de Nota Fiscal (CSV)</h3>
                    <p>Arraste ou clique para selecionar múltiplos arquivos CSV com as NFs</p>
                    
                    <form action="processar_nf.php" method="POST" enctype="multipart/form-data" id="uploadFormNF">
                        <input type="file" 
                               name="arquivos_nf[]" 
                               id="arquivoNF" 
                               accept=".csv" 
                               required 
                               multiple 
                               class="input-luxe"
                               onchange="handleMultipleFilesSelect(event, 'NF')">
                        
                        <div id="fileInfoNF" class="file-info-luxe">
                            <p><strong><span id="fileCountNF">0</span> arquivo(s) selecionado(s):</strong></p>
                            <div id="fileListNF"></div>
                            <p style="margin-top: 10px;"><i class="fas fa-exclamation-triangle" style="color: var(--laranja-alerta);"></i> Cada arquivo deve ter no máximo 50MB e extensão .csv.</p>
                        </div>
                        
                        <div style="display: flex; gap: 15px; justify-content: center; margin-top: 30px;">
                            <button type="submit" class="btn-luxe nf" id="submitBtnNF">
                                <i class="fas fa-upload"></i>
                                Importar Notas Fiscais
                            </button>
                            <button type="button" onclick="location.href='index.php'" class="btn-luxe secondary">
                                <i class="fas fa-times"></i>
                                Cancelar
                            </button>
                        </div>
                    </form>
                </div>
                
                <div class="instructions-luxe nf">
                    <h3><i class="fas fa-info-circle"></i> Exemplo de estrutura do arquivo:</h3>
                    <pre style="background: rgba(0,0,0,0.3); padding: 15px; border-radius: 5px; overflow-x: auto; color: #94a3b8;">
NF-e: 372455

Seq.,Código,Descrição,Qtd.,Unidade,Total
1,86175,ESTJ HER CODE TOUCH NAT/25,5,102.89,514.43
2,86179,ESTJ ARBO NAT/25,5,66.67,333.35

NF-e: 372978

Seq.,Código,Descrição,Qtd.,Unidade,Total
1,85398,NIINA SCRT PLT SOMBRAS SHINE 5 4g,5,16.04,80.20
                    </pre>
                </div>
            </div>
            
            <!-- ABA 4: CRUZAR DADOS – alterado link do relatório -->
            <div id="cruzamento" class="tab-content-luxe">
                <div class="instructions-luxe">
                    <h3><i class="fas fa-sync-alt"></i> Cruzar Dados de Estoque e Validade</h3>
                    <p>Após importar as duas planilhas, você pode cruzar os dados para visualizar:</p>
                    <ul>
                        <li>Quantidade em estoque × Data de validade</li>
                        <li>Produtos próximos do vencimento</li>
                        <li>Produtos vencidos</li>
                        <li>Produtos sem informação de validade</li>
                    </ul>
                </div>
                
                <div class="stats-grid-luxe">
                    <div class="stat-card-luxe">
                        <h3><i class="fas fa-boxes"></i> Produtos em Estoque</h3>
                        <div class="stat-number"><?php echo $total_estoque; ?></div>
                        <p>Quantidade > 0</p>
                    </div>
                    <div class="stat-card-luxe info">
                        <h3><i class="fas fa-calendar-check"></i> Com Validade</h3>
                        <div class="stat-number"><?php echo $total_validade; ?></div>
                        <p>Produtos com lote ativo</p>
                    </div>
                    <div class="stat-card-luxe success">
                        <h3><i class="fas fa-check-circle"></i> Cruzados</h3>
                        <div class="stat-number"><?php echo $total_cruzados; ?></div>
                        <p>Com ambas informações</p>
                    </div>
                    <div class="stat-card-luxe warning">
                        <h3><i class="fas fa-exclamation-circle"></i> Sem Validade</h3>
                        <div class="stat-number"><?php echo max(0, $total_estoque - $total_cruzados); ?></div>
                        <p>Necessitam atenção</p>
                    </div>
                    <div class="stat-card-luxe">
                        <h3><i class="fas fa-layer-group"></i> Lotes Ativos</h3>
                        <div class="stat-number"><?php echo $total_lotes_ativos; ?></div>
                        <p>Total de lotes</p>
                    </div>
                </div>
                
                <div style="text-align: center; margin: 40px 0;">
                    <div style="display: flex; flex-wrap: wrap; gap: 15px; justify-content: center;">
                        <a href="index.php?ver=com_validade" class="btn-luxe info">
                            <i class="fas fa-eye"></i>
                            Ver Produtos com Validade
                        </a>
                        <a href="index.php?ver=vencendo" class="btn-luxe warning">
                            <i class="fas fa-exclamation-triangle"></i>
                            Ver Próximos do Vencimento
                        </a>
                        <a href="index.php?ver=vencidos" class="btn-luxe secondary">
                            <i class="fas fa-skull-crossbones"></i>
                            Ver Vencidos
                        </a>
                        <a href="relatorio_completo.php?ver=<?php echo urlencode($ver_modo); ?>" class="btn-luxe" target="_blank">
                            <i class="fas fa-file-pdf"></i>
                            Gerar Relatório
                        </a>
                    </div>
                </div>
            </div>
            
            <!-- LOADING -->
            <div id="loading" class="loading-luxe">
                <div class="spinner-luxe"></div>
                <h3 style="color: var(--dourado); margin-bottom: 10px;">Processando Importação</h3>
                <p style="color: var(--cinza-suave);">Por favor, aguarde enquanto os dados são importados.</p>
                <p style="color: var(--cinza-suave); font-size: 14px; margin-top: 10px;">
                    Esta operação pode levar alguns minutos dependendo do tamanho dos arquivos.
                </p>
            </div>
        </div>
    </main>
    
    <footer class="luxe-footer">
        <div class="luxe-container">
            <p><strong>ValidityPro</strong> &copy; <?php echo date('Y'); ?> - Sistema desenvolvido por <strong>Talison Lucio</strong></p>
            <p>Módulo de Importação | Sistema Inteligente de Controle de Validade</p>
        </div>
    </footer>
    
    <script>
        // Sistema de abas
        function openTab(tabName) {
            const tabs = document.querySelectorAll('.tab-content-luxe');
            tabs.forEach(tab => tab.classList.remove('active'));
            const tabButtons = document.querySelectorAll('.tab-luxe');
            tabButtons.forEach(tab => tab.classList.remove('active'));
            document.getElementById(tabName).classList.add('active');
            event.currentTarget.classList.add('active');
        }
        
        // --- FUNÇÃO PARA ESTOQUE (1 arquivo) ---
        function handleFileSelectEstoque(e) {
            const file = e.target.files[0];
            if (file) {
                document.getElementById('fileNameEstoque').textContent = file.name;
                document.getElementById('fileSizeEstoque').textContent = formatFileSize(file.size);
                const ext = file.name.split('.').pop().toLowerCase();
                document.getElementById('fileTypeEstoque').textContent = ext.toUpperCase();
                document.getElementById('fileInfoEstoque').style.display = 'block';
                
                if (!['csv', 'xlsx', 'xls'].includes(ext)) {
                    alert(`⚠️ ERRO: Apenas arquivos CSV, XLSX ou XLS são permitidos!\nArquivo: ${file.name}`);
                    e.target.value = '';
                    document.getElementById('fileInfoEstoque').style.display = 'none';
                }
                if (file.size > 50 * 1024 * 1024) {
                    alert(`⚠️ ERRO: O arquivo excede 50MB!\nTamanho: ${formatFileSize(file.size)}`);
                    e.target.value = '';
                    document.getElementById('fileInfoEstoque').style.display = 'none';
                }
            }
        }
        
        // --- FUNÇÃO PARA MÚLTIPLOS ARQUIVOS (Validade e NF) ---
        function handleMultipleFilesSelect(e, tipo) {
            const files = e.target.files;
            const fileInfoDiv = document.getElementById(`fileInfo${tipo}`);
            const fileListDiv = document.getElementById(`fileList${tipo}`);
            const fileCountSpan = document.getElementById(`fileCount${tipo}`);
            
            if (!files || files.length === 0) {
                fileInfoDiv.style.display = 'none';
                return;
            }
            
            if (files.length > 10) {
                alert(`⚠️ Você selecionou ${files.length} arquivos. O máximo permitido é 10.`);
                e.target.value = '';
                fileInfoDiv.style.display = 'none';
                return;
            }
            
            let validExtensions = (tipo === 'NF') ? ['csv'] : ['csv', 'txt'];
            let errors = [];
            
            for (let i = 0; i < files.length; i++) {
                const file = files[i];
                const ext = file.name.split('.').pop().toLowerCase();
                if (!validExtensions.includes(ext)) {
                    errors.push(`Arquivo ${i+1}: ${file.name} - Extensão .${ext} não permitida.`);
                }
                if (file.size > 50 * 1024 * 1024) {
                    errors.push(`Arquivo ${i+1}: ${file.name} - Tamanho ${formatFileSize(file.size)} excede 50MB.`);
                }
            }
            
            if (errors.length > 0) {
                alert(`⚠️ Erros nos arquivos selecionados:\n\n${errors.join('\n')}`);
                e.target.value = '';
                fileInfoDiv.style.display = 'none';
                return;
            }
            
            fileCountSpan.textContent = files.length;
            let html = '';
            for (let i = 0; i < files.length; i++) {
                const file = files[i];
                html += `<div class="file-list-item">`;
                html += `<span><strong>${i+1}.</strong> ${file.name}</span>`;
                html += `<span class="file-badge">${formatFileSize(file.size)}</span>`;
                html += `</div>`;
            }
            fileListDiv.innerHTML = html;
            fileInfoDiv.style.display = 'block';
        }
        
        function formatFileSize(bytes) {
            if (bytes === 0) return '0 Bytes';
            const k = 1024;
            const sizes = ['Bytes', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
        }
        
        // Eventos de submit
        if (document.getElementById('uploadFormEstoque')) {
            document.getElementById('uploadFormEstoque').addEventListener('submit', function(e) {
                document.getElementById('loading').style.display = 'block';
                document.getElementById('submitBtnEstoque').disabled = true;
            });
        }
        
        if (document.getElementById('uploadFormValidade')) {
            document.getElementById('uploadFormValidade').addEventListener('submit', function(e) {
                const arquivoInput = document.getElementById('arquivoValidade');
                if (!arquivoInput.files.length) {
                    e.preventDefault();
                    alert('Por favor, selecione pelo menos um arquivo.');
                    return false;
                }
                document.getElementById('loading').style.display = 'block';
                document.getElementById('submitBtnValidade').disabled = true;
            });
        }
        
        if (document.getElementById('uploadFormNF')) {
            document.getElementById('uploadFormNF').addEventListener('submit', function(e) {
                const arquivoInput = document.getElementById('arquivoNF');
                if (!arquivoInput.files.length) {
                    e.preventDefault();
                    alert('Por favor, selecione pelo menos um arquivo.');
                    return false;
                }
                document.getElementById('loading').style.display = 'block';
                document.getElementById('submitBtnNF').disabled = true;
            });
        }
        
        // Drag and drop
        const uploadAreas = document.querySelectorAll('.upload-area-luxe');
        uploadAreas.forEach(area => {
            area.addEventListener('dragover', function(e) {
                e.preventDefault();
                this.style.borderColor = 'var(--dourado-claro)';
                this.style.background = 'rgba(212,175,55,0.15)';
            });
            area.addEventListener('dragleave', function(e) {
                e.preventDefault();
                this.style.borderColor = 'var(--dourado)';
                this.style.background = 'rgba(212,175,55,0.05)';
            });
            area.addEventListener('drop', function(e) {
                e.preventDefault();
                this.style.borderColor = 'var(--dourado)';
                this.style.background = 'rgba(212,175,55,0.05)';
                const files = e.dataTransfer.files;
                if (files.length > 0) {
                    const input = this.querySelector('input[type="file"]');
                    input.files = files;
                    const event = new Event('change');
                    input.dispatchEvent(event);
                }
            });
        });
        
        document.addEventListener('DOMContentLoaded', function() {
            document.body.style.opacity = '0';
            document.body.style.transition = 'opacity 0.5s ease';
            setTimeout(function() { document.body.style.opacity = '1'; }, 100);
        });
    </script>
    
    <?php
    $stmt_estoque->close();
    $stmt_validade->close();
    $stmt_cruzados->close();
    $stmt_lotes_ativos->close();
    $conn->close();
    ?>
    
</body>
</html>