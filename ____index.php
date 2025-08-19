<?php
/**
 * Gerador de Relatório de Aluno em HTML
 * * Este script busca os dados de notas do Moodle e gera uma página HTML
 * formatada para se assemelhar à imagem fornecida, incluindo o cálculo
 * da média ponderada.
 *
 * Versão atualizada para buscar o "Peso" de um campo personalizado do curso.
 */

// Habilita a exibição de todos os erros para depuração
error_reporting(E_ALL);
ini_set('display_errors', 1);

// --- CLASSE DE SERVIÇO DO MOODLE ---
class SimpleMoodleGradeService {
    private $token;
    private $domain;
    private $timeout;
    
    public function __construct($token, $domain, $timeout = 30) {
        if (empty($token) || empty($domain)) {
            throw new Exception('Token e domínio são obrigatórios');
        }
        $this->token = $token;
        $this->domain = rtrim($domain, '/');
        $this->timeout = $timeout;
    }
    
    private function callAPI($function, $params = []) {
        $url = $this->domain . '/webservice/rest/server.php' .
               '?wstoken=' . $this->token .
               '&moodlewsrestformat=json' .
               '&wsfunction=' . $function;
        
        $ch = curl_init();
        if ($ch === false) {
            throw new Exception('Falha ao inicializar o cURL');
        }
        
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        
        if ($curlError) throw new Exception('Erro de cURL: ' . $curlError);
        if ($httpCode !== 200) throw new Exception('Erro de HTTP: ' . $httpCode);
        if ($response === false) throw new Exception('Resposta vazia da API');
        
        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception('Erro ao decodificar JSON: ' . json_last_error_msg());
        }
        
        if (isset($data['exception'])) {
            throw new Exception('Erro da API Moodle: ' . ($data['message'] ?? 'Erro desconhecido'));
        }
        
        return $data;
    }
    
    public function getCategories() {
        return $this->callAPI('core_course_get_categories');
    }
    
    public function getCourses() {
        // Esta função deve retornar os campos personalizados.
        // A função padrão core_course_get_courses geralmente já faz isso.
        return $this->callAPI('core_course_get_courses');
    }
    
    public function getUserGrades($userid, $courseid) {
        return $this->callAPI('gradereport_user_get_grade_items', ['userid' => $userid, 'courseid' => $courseid]);
    }
    
    public function generateReport($userid, $categoryid) {
        try {
            $categories = $this->getCategories();
            $categoryName = 'Categoria Desconhecida';
            foreach ($categories as $cat) {
                if ($cat['id'] == $categoryid) {
                    $categoryName = $cat['name'];
                    break;
                }
            }
            
            $allCourses = $this->getCourses();
            $coursesInCategory = [];
            foreach ($allCourses as $course) {
                if (isset($course['categoryid']) && $course['categoryid'] == $categoryid) {
                    $coursesInCategory[] = $course;
                }
            }
            
            $result = [
                'id_categoria' => $categoryid,
                'nome_categoria' => $categoryName,
                'aluno' => '',
                'matricula' => '',
                'cursos' => []
            ];
            
            foreach ($coursesInCategory as $course) {
                try {
                    $grades = $this->getUserGrades($userid, $course['id']);
                    if (isset($grades['usergrades'][0])) {
                        $userGrade = $grades['usergrades'][0];
                        $gradeItems = $userGrade['gradeitems'] ?? [];

                        if (empty($result['aluno'])) {
                            $result['aluno'] = $userGrade['userfullname'] ?? '';
                            $result['matricula'] = $userGrade['useridnumber'] ?? '';
                        }
                        
                        foreach ($gradeItems as $item) {
                            if (($item['itemtype'] ?? '') === 'course' && isset($item['graderaw'])) {
                                
                                // --- LÓGICA PARA BUSCAR O PESO DO CAMPO PERSONALIZADO ---
                                $peso = 0; // Define um peso padrão como 0
                                if (isset($course['customfields']) && is_array($course['customfields'])) {
                                    foreach ($course['customfields'] as $field) {
                                        // Procura pelo campo personalizado com o nome breve
                                        $shortname = strtolower($field['shortname'] ?? '');
                                        // CORRIGIDO: Adicionado 'id_customfield_peso' à verificação
                                        if ($shortname == 'peso' || $shortname == 'id_peso' || $shortname == 'idpeso' || $shortname == 'id_customfield_peso') {
                                            if (isset($field['value']) && is_numeric($field['value'])) {
                                                $peso = (int)$field['value'];
                                            }
                                            break; // Para o loop assim que encontrar o campo
                                        }
                                    }
                                }

                                $result['cursos'][] = [
                                    'materia' => $course['fullname'],
                                    'nota_final' => $item['graderaw'],
                                    'peso' => $peso, // Usa o peso encontrado ou o padrão 0
                                ];
                                break;
                            }
                        }
                    }
                } catch (Exception $e) {
                    continue;
                }
            }
            return $result;
        } catch (Exception $e) {
            throw new Exception('Falha ao gerar o relatório: ' . $e->getMessage());
        }
    }
}

// --- CONFIGURAÇÃO E EXECUÇÃO ---
$config = [
    'token' => '', // Seu token de API
    'domain' => '', // Seu domínio do Moodle
    'userid' => 0,                               // ID do usuário
    'categoryid' => 0                               // ID da categoria (turma)
];

try {
    $service = new SimpleMoodleGradeService($config['token'], $config['domain']);
    $reportData = $service->generateReport($config['userid'], $config['categoryid']);

    // --- CÁLCULO DA MÉDIA PONDERADA ---
    $totalNotasPonderadas = 0;
    $totalPesos = 0;

    if (!empty($reportData['cursos'])) {
        foreach ($reportData['cursos'] as $curso) {
            if (is_numeric($curso['nota_final']) && is_numeric($curso['peso'])) {
                $totalNotasPonderadas += $curso['nota_final'] * $curso['peso'];
                $totalPesos += $curso['peso'];
            }
        }
    }
    
    $mediaPonderada = ($totalPesos > 0) ? ($totalNotasPonderadas / $totalPesos) : 0;

} catch (Exception $e) {
    // Se ocorrer um erro, exibe uma página de erro simples
    header("Content-Type: text/html; charset=utf-8");
    die("<h1>Erro ao Gerar Relatório</h1><p>Ocorreu um problema ao buscar os dados do Moodle.</p><p><strong>Detalhes:</strong> " . $e->getMessage() . "</p>");
}

// --- GERAÇÃO DO HTML ---
header("Content-Type: text/html; charset=utf-8");
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Relatório do Aluno</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 20px;
            background-color: #f4f4f4;
            display: flex;
            justify-content: center;
        }
        .container {
            width: 100%;
            max-width: 800px;
            background-color: #fff;
            padding: 30px;
            box-shadow: 0 0 10px rgba(0,0,0,0.1);
        }
        h2 {
            text-align: center;
            margin-bottom: 30px;
            font-size: 24px;
        }
        .info-aluno p {
            font-size: 16px;
            line-height: 1.6;
            margin: 5px 0;
        }
        .info-aluno {
            margin-bottom: 30px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 30px;
        }
        th, td {
            border: 1px solid #ddd;
            padding: 12px;
            text-align: left;
        }
        thead {
            background-color: #f2f2f2;
            font-weight: bold;
        }
        td:nth-child(2), td:nth-child(3) {
            text-align: center;
        }
        th:nth-child(2), th:nth-child(3) {
            text-align: center;
        }
        .media-final {
            font-size: 18px;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <div class="container">
        <h2>Relatório do Aluno</h2>
        
        <div class="info-aluno">
            <p><strong>Matrícula:</strong> <?php echo htmlspecialchars($reportData['matricula']); ?></p>
            <p><strong>Nome:</strong> <?php echo htmlspecialchars($reportData['aluno']); ?></p>
            <p><strong>Turma:</strong> <?php echo htmlspecialchars($reportData['nome_categoria']); ?></p>
        </div>

        <table>
            <thead>
                <tr>
                    <th>Matéria</th>
                    <th>Nota</th>
                    <th>Peso</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['cursos'])): ?>
                    <?php foreach ($reportData['cursos'] as $curso): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($curso['materia']); ?></td>
                            <td><?php echo number_format($curso['nota_final'], 1, ',', '.'); ?></td>
                            <td><?php echo htmlspecialchars($curso['peso']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="3" style="text-align:center;">Nenhuma disciplina encontrada.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="media-final">
            Média Ponderada: <?php echo number_format($mediaPonderada, 1, ',', '.'); ?>
        </div>
    </div>
</body>
</html>

