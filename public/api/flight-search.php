<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';

use SevillaMatrix\Database;
use SevillaMatrix\FlightRepository;
use SevillaMatrix\Response;

try {
    $query = trim((string)($_GET['q'] ?? ''));
    $limit = (int)($_GET['limit'] ?? 25);
    if (mb_strlen($query) < 2) {
        Response::json(['error' => 'Escribe al menos 2 caracteres.'], 422);
    }
    $flights = (new FlightRepository(Database::connection()))->searchFlights($query, $limit);
    Response::json([
        'ok' => true,
        'query' => $query,
        'count' => count($flights),
        'flights' => $flights,
    ]);
} catch (Throwable $error) {
    Response::json(['error' => $error->getMessage()], 500);
}
