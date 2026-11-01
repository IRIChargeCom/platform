<?php
file_put_contents(__DIR__ . '/events_EXECUTION.log', '---'.date('Y-m-d H:i:s')."--- \n", FILE_APPEND);
file_put_contents(__DIR__ . '/events_EXECUTION.log', "1: events.php execution started.\n", FILE_APPEND);

// api/events.php
header("Content-Type: application/json; charset=UTF-8");
file_put_contents(__DIR__ . '/events_EXECUTION.log', "2: Header sent.\n", FILE_APPEND);

require_once __DIR__ . '/../config/config.php';
file_put_contents(__DIR__ . '/events_EXECUTION.log', "3: Loaded config.php.\n", FILE_APPEND);

require_once __DIR__ . '/../config/Database.php';
file_put_contents(__DIR__ . '/events_EXECUTION.log', "4: Loaded Database.php.\n", FILE_APPEND);

require_once __DIR__ . '/../repositories/EventRepository.php';
file_put_contents(__DIR__ . '/events_EXECUTION.log', "5: Loaded EventRepository.php.\n", FILE_APPEND);

require_once __DIR__ . '/../services/EventService.php';
file_put_contents(__DIR__ . '/events_EXECUTION.log', "6: Loaded EventService.php.\n", FILE_APPEND);

require_once __DIR__ . '/auth_check.php';
file_put_contents(__DIR__ . '/events_EXECUTION.log', "7: Loaded auth_check.php.\n", FILE_APPEND);

// Authenticate: This endpoint is for the local agent only.
check_api_key([LOCAL_AGENT_API_KEY]);
file_put_contents(__DIR__ . '/events_EXECUTION.log', "8: API Key check passed.\n", FILE_APPEND);


try {
    file_put_contents(__DIR__ . '/events_EXECUTION.log', "9: Entering try block.\n", FILE_APPEND);
    $database = new Database();
    $db = $database->getConnection();
    file_put_contents(__DIR__ . '/events_EXECUTION.log', "10: Database connection successful.\n", FILE_APPEND);

    $eventService = new EventService($db);
    file_put_contents(__DIR__ . '/events_EXECUTION.log', "11: EventService instantiated.\n", FILE_APPEND);
    
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'POST') {
        file_put_contents(__DIR__ . '/events_EXECUTION.log', "12: Method is POST.\n", FILE_APPEND);
        $data = json_decode(file_get_contents("php://input"));
        
        if (empty($data) || !is_array($data)) {
            file_put_contents(__DIR__ . '/events_EXECUTION.log', "ERROR: Invalid JSON or not an array.\n", FILE_APPEND);
            http_response_code(400);
            echo json_encode(["message" => "Invalid input data. An array of events is expected."]);
            exit();
        }
        file_put_contents(__DIR__ . '/events_EXECUTION.log', "13: JSON decoded successfully. Batch size: " . count($data) . "\n", FILE_APPEND);

        $results = [];

        foreach ($data as $event) {
            $eventId = isset($event->SourceLogId) ? (int)$event->SourceLogId : 'UNKNOWN';
            file_put_contents(__DIR__ . '/events_EXECUTION.log', "14: Processing event ID $eventId.\n", FILE_APPEND);
            
            try {
                $eventService->processEvent($event);
                $results[] = [
                    'id' => $eventId,
                    'status' => 'success'
                ];
                file_put_contents(__DIR__ . '/events_EXECUTION.log', "   -> Success: Event ID $eventId.\n", FILE_APPEND);
            } catch (Exception $e) {
                $results[] = [
                    'id' => $eventId,
                    'status' => 'failed',
                    'error' => $e->getMessage()
                ];
                file_put_contents(__DIR__ . '/events_EXECUTION.log', "   -> Failed: Event ID $eventId. Error: " . $e->getMessage() . "\n", FILE_APPEND);
                file_put_contents(__DIR__ . '/events_EXECUTION.log', "      Payload Data: " . json_encode($event) . "\n", FILE_APPEND);
            }
        }

        file_put_contents(__DIR__ . '/events_EXECUTION.log', "15: All events in batch processed.\n", FILE_APPEND);
        http_response_code(200);
        echo json_encode([
            "message" => "Batch processed", 
            "results" => $results
        ]);
    }

} catch (Exception $e) {
    file_put_contents(__DIR__ . '/events_EXECUTION.log', "FATAL CATCH: " . $e->getMessage() . "\n", FILE_APPEND);
    http_response_code(500);
    echo json_encode(["message" => "Server Error: " . $e->getMessage()]);
}
?>