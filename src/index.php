<?php
$rootCompartmentId = getenv("ROOT_COMPARTMENT_ID"); 

if (isset($_GET['action']) && $_GET['action'] === 'cached'){
    header('Content-Type: application/json');
    $content = file_get_contents('storage/cached.html');

    if ($content == false) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Cannot load cached awr report"]);
        exit;
    }

    echo json_encode([
        "status" => "success",
        "report_html" => $content
    ]);
    exit;
}

// ==========================================
// ROTA 1: Buscar Lista de Compartimentos
// ==========================================
if (isset($_GET['action']) && $_GET['action'] === 'get_compartments') {
    header('Content-Type: application/json');
    try {
        $safeRootId = escapeshellarg($rootCompartmentId);
        $compCmd = "oci iam compartment list --compartment-id {$safeRootId} --compartment-id-in-subtree true --lifecycle-state ACTIVE 2>&1";
        $compOutput = json_decode(shell_exec($compCmd), true);

        if (!isset($compOutput['data'])) {
            throw new Exception("Falha ao recuperar compartimentos do OCI.");
        }

        $compartments = [['id' => $rootCompartmentId, 'name' => 'Root Tenancy / Base']];
        foreach ($compOutput['data'] as $item) {
            $compartments[] = ['id' => $item['id'], 'name' => $item['name']];
        }

        echo json_encode(["status" => "success", "compartments" => $compartments]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

// ==========================================
// ROTA 2: Buscar Bancos de Dados por Compartimento
// ==========================================
if (isset($_GET['action']) && $_GET['action'] === 'get_databases') {
    header('Content-Type: application/json');
    $compartmentId = $_GET['compartment_id'] ?? '';

    if (empty($compartmentId)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Compartment ID é obrigatório."]);
        exit;
    }

    try {
        $safeCompartmentId = escapeshellarg($compartmentId);
        $dbCmd = "oci database-management managed-database list --compartment-id {$safeCompartmentId} 2>&1";
        $dbOutput = json_decode(shell_exec($dbCmd), true);

        $databases = [];
        if (isset($dbOutput['data']['items'])) {
            foreach ($dbOutput['data']['items'] as $item) {
                $databases[] = [
                    'id' => $item['id'], 
                    'name' => $item['name']
                ];
            }
        }

        echo json_encode(["status" => "success", "databases" => $databases]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

// ==========================================
// ROTA 3: Gerar Relatório AWR Completo
// ==========================================
if (isset($_GET['action']) && $_GET['action'] === 'generate_report') {
    header('Content-Type: application/json');

    $managedDatabaseId = $_GET['managed_db_id'] ?? ''; 
    $timeStart         = $_GET['time_start'] ?? ''; 
    $timeEnd           = $_GET['time_end'] ?? '';   

    if (empty($managedDatabaseId) || empty($timeStart) || empty($timeEnd)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Parâmetros ausentes ou inválidos."]);
        exit;
    }

    try {
        $safeManagedDbId = escapeshellarg($managedDatabaseId);

        // Tratamento estrito de data para evitar crashes no parser Python do OCI CLI
        $dateStartObj = new DateTime($timeStart);
        $dateEndObj   = new DateTime($timeEnd);
        $ociTimeStart = $dateStartObj->format('Y-m-d\TH:i:s\Z');
        $ociTimeEnd   = $dateEndObj->format('Y-m-d\TH:i:s\Z');

        $safeTimeStart = escapeshellarg($ociTimeStart);
        $safeTimeEnd   = escapeshellarg($ociTimeEnd);

        // Descobrir ID interno do AWR obrigatório para o relatório
        $awrLookupCmd = "oci database-management managed-database list-awr-dbs --managed-database-id {$safeManagedDbId} 2>&1";
        $awrLookupOutput = json_decode(shell_exec($awrLookupCmd), true);
        $awrDbId = $awrLookupOutput['data']['items'][0]['awr-db-id'] ?? $awrLookupOutput['data']['items'][0]['awrDbId'] ?? null;

        if (!$awrDbId) {
            throw new Exception("Não foi possível mapear o ID interno do AWR.");
        }

        $safeAwrDbId = escapeshellarg($awrDbId);

        // Montar e executar o comando get-awr-db-report
        $reportCmd = "oci database-management managed-database get-awr-db-report " .
                     "--managed-database-id {$safeManagedDbId} " .
                     "--awr-db-id {$safeAwrDbId} " . 
                     "--time-greater-than-or-equal-to {$safeTimeStart} " .
                     "--time-less-than-or-equal-to {$safeTimeEnd} " .
                     "--report-format HTML 2>&1";

        $reportOutput = json_decode(shell_exec($reportCmd), true);

        if (!isset($reportOutput['data']['content'])) {
            $details = $reportOutput['message'] ?? json_encode($reportOutput);
            throw new Exception("Erro no motor Oracle: " . $details);
        }

        file_put_contents("storage/cached.html", $reportOutput['data']['content']);

        echo json_encode([
            "status" => "success",
            "report_html" => $reportOutput['data']['content']
        ]);
        exit;

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OCI AWR Report Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50 min-h-screen font-sans">

    <div class="max-w-6xl mx-auto p-6">
        <header class="mb-8 border-b border-gray-200 pb-4">
            <h1 class="text-3xl font-bold text-gray-800">Operações de Banco OCI</h1>
            <p class="text-gray-500 text-sm mt-1">Extração direta de relatórios de performance AWR por faixa de tempo.</p>
        </header>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
            
            <div class="space-y-6">
                <div class="bg-white p-6 rounded-lg shadow-sm border border-gray-100 h-fit">
                    <h2 class="text-lg font-semibold text-gray-700 mb-4">Parâmetros do Relatório</h2>
                    
                    <form id="awrForm" class="space-y-4">
                        <div>
                            <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Compartimento</label>
                            <select id="compartment_id" required disabled
                                class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-100 focus:outline-none focus:ring-2 focus:ring-blue-500 text-sm disabled:opacity-60">
                                <option value="">Carregando compartimentos...</option>
                            </select>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Banco de Dados</label>
                            <select id="managed_db_id" required disabled
                                class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-100 focus:outline-none focus:ring-2 focus:ring-blue-500 text-sm disabled:opacity-60">
                                <option value="">Selecione um compartimento primeiro</option>
                            </select>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Início (UTC)</label>
                            <input type="datetime-local" id="time_start" required
                                class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500 text-sm">
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Fim (UTC)</label>
                            <input type="datetime-local" id="time_end" required
                                class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500 text-sm">
                        </div>

                        <div class="pt-2">
                            <button type="submit" id="submitBtn" disabled
                                class="w-full bg-blue-600 hover:bg-blue-700 text-white font-medium py-2.5 px-4 rounded-md transition text-sm text-center disabled:opacity-50 font-semibold">
                                Gerar Relatório AWR
                            </button>
                        </div>
                    </form>

                    <div id="statusAlert" class="mt-4 hidden p-3 rounded-md text-sm border"></div>
                </div>
            </div>

            <div class="lg:col-span-2 flex flex-col h-[82vh]" id="reportContainer">
                <div class="bg-white rounded-lg shadow-sm border border-gray-100 flex flex-col h-full overflow-hidden">
                    <div class="bg-gray-100 px-4 py-3 border-b border-gray-200 flex justify-between items-center">
                        <h3 class="text-sm font-semibold text-gray-700">Visualização do Relatório</h3>
                        <div class="flex items-center space-x-2">
                            <button id="fullscreenBtn" disabled
                                class="bg-gray-600 hover:bg-gray-700 text-white text-xs font-medium py-1.5 px-3 rounded disabled:opacity-50 transition flex items-center space-x-1">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V4h4m12 4V4h-4M4 16v4h4m12-4v4h-4"></path></svg>
                                <span id="fullscreenText">Expandir Tela</span>
                            </button>
                            <button id="downloadBtn" disabled 
                                class="bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-medium py-1.5 px-3 rounded disabled:opacity-50 transition">
                                Baixar HTML
                            </button>
                        </div>
                    </div>
                    <div class="flex-1 bg-gray-50 relative">
                        <div id="placeholderText" class="absolute inset-0 flex flex-col items-center justify-center text-gray-400 p-4 text-center">
                            <svg class="w-12 h-12 mb-2 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                            <p class="text-sm">Defina o período desejado e clique em "Gerar Relatório AWR".</p>
                        </div>
                        <iframe id="reportFrame" class="w-full h-full hidden border-none bg-white"></iframe>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <script>
        const now = new Date();
        const yesterday = new Date(now.getTime() - (24 * 60 * 60 * 1000));
        document.getElementById('time_end').value = now.toISOString().slice(0, 16);
        document.getElementById('time_start').value = yesterday.toISOString().slice(0, 16);
        
        let cachedReportHtml = "";
        const compDropdown = document.getElementById('compartment_id');
        const dbDropdown = document.getElementById('managed_db_id');
        const submitBtn = document.getElementById('submitBtn');
        const alertBox = document.getElementById('statusAlert');
        
        const reportContainer = document.getElementById('reportContainer');
        const fullscreenBtn = document.getElementById('fullscreenBtn');
        const fullscreenText = document.getElementById('fullscreenText');
        const downloadBtn = document.getElementById('downloadBtn');
        const reportFrame = document.getElementById('reportFrame');
        const placeholder = document.getElementById('placeholderText');
        
        const queryString = window.location.search;
        const urlParams = new URLSearchParams(queryString);
        const cached = urlParams.get('cached');
        
        if (cached == "true"){
            (async () => {try {
                const response = await fetch(`index.php?action=cached`);
                const result = await response.json();

                if (response.ok && result.status === 'success') {
                    cachedReportHtml = result.report_html;
                    const doc = reportFrame.contentWindow.document;
                    doc.open(); doc.write(cachedReportHtml); doc.close();

                    placeholder.classList.add('hidden');
                    reportFrame.classList.remove('hidden');
                    downloadBtn.disabled = false;
                    fullscreenBtn.disabled = false; 

                    alertBox.textContent = "Relatório AWR gerado com sucesso.";
                    alertBox.className = "mt-4 p-3 rounded-md text-sm bg-emerald-50 text-emerald-800 border-emerald-200";
                } else {
                    throw new Error(result.message);
                }
            } catch (err) {
                placeholder.classList.remove('hidden');
                reportFrame.classList.add('hidden');
                downloadBtn.disabled = true;
                fullscreenBtn.disabled = true;
                alertBox.textContent = err.message;
                alertBox.className = "mt-4 p-3 rounded-md text-sm bg-rose-50 text-rose-800 border-rose-200";
            } finally {
                submitBtn.disabled = false;
                submitBtn.innerHTML = "Gerar Relatório AWR";
            }})()
        }
        // Buscar compartimentos ao carregar
        document.addEventListener('DOMContentLoaded', async () => {
            try {
                const response = await fetch('index.php?action=get_compartments');
                const result = await response.json();
                if (response.ok && result.status === 'success') {
                    compDropdown.innerHTML = '<option value="">-- Escolha um Compartimento --</option>';
                    result.compartments.forEach(comp => {
                        const option = document.createElement('option');
                        option.value = comp.id;
                        option.textContent = comp.name;
                        compDropdown.appendChild(option);
                    });
                    compDropdown.disabled = false;
                    compDropdown.classList.remove('bg-gray-100');
                }
            } catch (err) {
                alertBox.textContent = `Erro de Configuração: ${err.message}`;
                alertBox.className = "mt-4 p-3 rounded-md text-sm bg-rose-50 text-rose-800 border-rose-200";
            }
        });

        // Buscar bancos dinamicamente ao mudar de compartimento
        compDropdown.addEventListener('change', async function() {
            const compId = this.value;
            dbDropdown.disabled = true;
            dbDropdown.classList.add('bg-gray-100');
            dbDropdown.innerHTML = '<option value="">Carregando bancos...</option>';
            submitBtn.disabled = true;

            if (!compId) return;

            try {
                const response = await fetch(`index.php?action=get_databases&compartment_id=${encodeURIComponent(compId)}`);
                const result = await response.json();
                if (response.ok && result.status === 'success') {
                    if (result.databases.length === 0) {
                        dbDropdown.innerHTML = '<option value="">Nenhum banco gerenciado encontrado</option>';
                    } else {
                        dbDropdown.innerHTML = '<option value="">-- Escolha o Banco de Dados --</option>';
                        result.databases.forEach(db => {
                            const option = document.createElement('option');
                            option.value = db.id;
                            option.textContent = db.name;
                            dbDropdown.appendChild(option);
                        });
                        dbDropdown.disabled = false;
                        dbDropdown.classList.remove('bg-gray-100');
                        submitBtn.disabled = false;
                    }
                }
            } catch (err) {
                dbDropdown.innerHTML = '<option value="">Erro ao carregar bancos</option>';
            }
        });

        // Evento de submissão do formulário para gerar o relatório
        document.getElementById('awrForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            console.log(dbDropdown.textContent)
            const managedDbId = dbDropdown.value;
            const rawStart = document.getElementById('time_start').value;
            const rawEnd = document.getElementById('time_end').value;

            submitBtn.disabled = true;
            submitBtn.innerHTML = `Gerando no OCI...`;
            alertBox.className = "mt-4 hidden p-3 rounded-md text-sm";

            try {
                const response = await fetch(`index.php?action=generate_report&managed_db_id=${encodeURIComponent(managedDbId)}&time_start=${encodeURIComponent(rawStart)}&time_end=${encodeURIComponent(rawEnd)}`);
                const result = await response.json();

                if (response.ok && result.status === 'success') {
                    cachedReportHtml = result.report_html;
                    const doc = reportFrame.contentWindow.document;
                    doc.open(); doc.write(cachedReportHtml); doc.close();

                    placeholder.classList.add('hidden');
                    reportFrame.classList.remove('hidden');
                    downloadBtn.disabled = false;
                    fullscreenBtn.disabled = false; 

                    alertBox.textContent = "Relatório AWR gerado com sucesso.";
                    alertBox.className = "mt-4 p-3 rounded-md text-sm bg-emerald-50 text-emerald-800 border-emerald-200";
                } else {
                    throw new Error(result.message);
                }
            } catch (err) {
                placeholder.classList.remove('hidden');
                reportFrame.classList.add('hidden');
                downloadBtn.disabled = true;
                fullscreenBtn.disabled = true;
                alertBox.textContent = err.message;
                alertBox.className = "mt-4 p-3 rounded-md text-sm bg-rose-50 text-rose-800 border-rose-200";
            } finally {
                submitBtn.disabled = false;
                submitBtn.innerHTML = "Gerar Relatório AWR";
            }
        });

        // Controle de Tela Cheia
        fullscreenBtn.addEventListener('click', function() {
            if (!document.fullscreenElement) {
                reportContainer.requestFullscreen().catch(err => {
                    alert(`Erro ao ativar modo tela cheia: ${err.message}`);
                });
            } else {
                document.exitFullscreen();
            }
        });

        document.addEventListener('fullscreenchange', () => {
            if (document.fullscreenElement) {
                fullscreenText.textContent = "Recolher Tela";
                reportContainer.classList.add('p-4', 'bg-gray-900');
            } else {
                fullscreenText.textContent = "Expandir Tela";
                reportContainer.classList.remove('p-4', 'bg-gray-900');
            }
        });

        document.getElementById('downloadBtn').addEventListener('click', function() {
            if(!cachedReportHtml) return;
            const blob = new Blob([cachedReportHtml], { type: 'text/html' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = `awr-report-${dbDropdown.options[dbDropdown.selectedIndex].text}.html`;
            link.click();
        });
    </script>
</body>
</html>