<?php
declare(strict_types=1);

namespace SevillaMatrix;

use PDO;
use SevillaMatrix\Sync\FlightFeederService;
use SevillaMatrix\Sync\FlightStatsParser;

final class FlightRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public const NIGHT_FROM_HOUR = 22;
    public const EVENING_FROM_HOUR = 18;

    public function board(string $date): array
    {
        $day = new \DateTimeImmutable($date);
        $rows = $this->boardRows(
            $day->modify('-1 day')->format('Y-m-d'),
            $day->modify('+1 day')->format('Y-m-d')
        );
        $this->attachFlightStatsSnapshots($rows);
        $this->attachAeroApiSnapshots($rows);
        $this->attachFeeders($rows);
        $rows = (new MatrixEngine())->decorate($rows, $this->arrivalDeviationProfile());
        $rows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => OperationalDay::contains(
                (string)($row['scheduled_arrival'] ?? ''),
                $date
            )
        ));
        if (!$rows) return [];
        foreach ($rows as &$row) {
            if (is_string($row['prediction_features'] ?? null)) {
                $decoded = json_decode($row['prediction_features'], true);
                $row['prediction_features'] = is_array($decoded) ? $decoded : null;
            }
            $row['prediction_correct'] = $row['prediction_correct'] === null
                ? null : (int)$row['prediction_correct'];
            $row['prediction_exact'] = $row['prediction_exact'] === null
                ? null : (int)$row['prediction_exact'];
        }
        unset($row);
        $this->attachBeltAverages($rows, $date);
        $this->attachBeltEvents($rows);
        $this->attachBeltAttention($rows);
        $this->attachTelemetryTrails($rows);
        $this->attachFlightAwareSnapshots($rows);
        return $rows;
    }

    public function cachedBoard(string $date): array
    {
        $ttl = $date === OperationalDay::current() ? 20 : 180;
        $path = PROJECT_ROOT . '/storage/cache/board-' . $date . '.json';
        $cached = $this->jsonCacheGet($path, $ttl);
        if ($cached !== null) return $cached;
        $rows = $this->board($date);
        $this->jsonCachePut($path, $rows);
        return $rows;
    }

    /**
     * Busca vuelos por código, origen o IATA en cualquier fecha (incluye finalizados).
     *
     * @return list<array<string,mixed>>
     */
    public function searchFlights(string $query, int $limit = 25): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $normalized = strtoupper(preg_replace('/\s+/', '', $query) ?? '');
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $query) . '%';
        $codeLike = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $normalized) . '%';
        $stmt = $this->pdo->prepare(
            "SELECT f.id, f.flight_date, f.physical_flight, f.origin_iata, f.origin_name,
                    f.scheduled_arrival, f.status, f.hall, f.belt, f.baggage_state,
                    f.actual_arrival, f.eta, f.is_canary
             FROM flights f
             WHERE f.physical_flight LIKE :code_flight
                OR REPLACE(UPPER(f.physical_flight), ' ', '') LIKE :code_compact_flight
                OR f.origin_iata LIKE :code_iata
                OR f.origin_name LIKE :name
                OR EXISTS (
                    SELECT 1 FROM flight_codes cs
                    WHERE cs.flight_id = f.id
                      AND (cs.flight_code LIKE :code_alias
                           OR REPLACE(UPPER(cs.flight_code), ' ', '') LIKE :code_compact_alias)
                )
             ORDER BY f.scheduled_arrival DESC
             LIMIT {$limit}"
        );
        $stmt->execute([
            'code_flight' => $codeLike,
            'code_compact_flight' => $codeLike,
            'code_iata' => $codeLike,
            'name' => $like,
            'code_alias' => $codeLike,
            'code_compact_alias' => $codeLike,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['is_canary'] = (int)($row['is_canary'] ?? 0);
            $row['finished'] = preg_match(
                '/final|cancel|aterriz|landed|bor|entrega|completed/i',
                (string)(($row['status'] ?? '') . ' ' . ($row['baggage_state'] ?? ''))
            ) === 1 || !empty($row['actual_arrival']);
        }
        unset($row);
        return $rows;
    }

    public static function forgetSnapshotCaches(): void
    {
        foreach (['board-*.json', 'canary-week-*.json', 'canary-week-v2-*.json', 'canary-week-v3-*.json'] as $pattern) {
            foreach (glob(PROJECT_ROOT . '/storage/cache/' . $pattern) ?: [] as $file) {
                @unlink($file);
            }
        }
    }

    /**
     * Llegadas nocturnas de varios días operativos (por defecto 22:00–01:59), con
     * coincidencia calculada sobre toda la jornada para poder comparar
     * cuál es la mejor noche de la semana. El contexto incluye desde las 18:00
     * para que el cliente pueda cambiar la hora de inicio en Ajustes.
     *
     * @return array{from:string,night_from_hour:int,days:list<array<string,mixed>>,flights:list<array<string,mixed>>,context:list<array<string,mixed>>}
     */
    public function nightWeek(string $fromDate, int $days = 7, int $nightFromHour = self::NIGHT_FROM_HOUR): array
    {
        $days = max(1, min(14, $days));
        $nightFromHour = max(self::EVENING_FROM_HOUR, min(23, $nightFromHour));
        $from = new \DateTimeImmutable($fromDate);
        $dates = [];
        for ($i = 0; $i < $days; $i++) {
            $dates[] = $from->modify("+{$i} day")->format('Y-m-d');
        }
        $rows = $this->boardRows(
            $from->modify('-1 day')->format('Y-m-d'),
            $from->modify('+' . ($days + 1) . ' day')->format('Y-m-d')
        );
        $this->attachFlightStatsSnapshots($rows);
        $this->attachAeroApiSnapshots($rows);
        $this->attachFeeders($rows);
        $rows = (new MatrixEngine())->decorate($rows, $this->arrivalDeviationProfile());
        $inRange = array_flip($dates);
        $summary = [];
        foreach ($dates as $date) {
            $summary[$date] = ['date' => $date, 'count' => 0, 'perfecto' => 0, 'muy_bueno' => 0, 'parcial' => 0];
        }
        $night = [];
        $context = [];
        foreach ($rows as $row) {
            $scheduled = (string)($row['scheduled_arrival'] ?? '');
            if ($scheduled === '') continue;
            $day = OperationalDay::current(new \DateTimeImmutable($scheduled));
            if (!isset($inRange[$day])) continue;
            $arrival = (string)($row['expected_arrival'] ?? $row['effective_arrival'] ?? $scheduled);
            if (!$this->isEveningArrival($arrival)) continue;
            $card = $this->nightCard($row, $day);
            $context[] = $card;
            if (!$this->isNightArrival($arrival, $nightFromHour)) continue;
            $night[] = $card;
            $summary[$day]['count']++;
            $rating = (string)($card['belt_coincidence']['rating'] ?? 'bajo');
            if (isset($summary[$day][$rating])) $summary[$day][$rating]++;
        }
        usort($night, [$this, 'nightRank']);
        return [
            'from' => $fromDate,
            'night_from_hour' => $nightFromHour,
            'days' => array_values($summary),
            'flights' => $night,
            'context' => $context,
        ];
    }

    private function boardRows(string $fromDate, string $toDate): array
    {
        $sql = <<<'SQL'
SELECT
    f.*,
    CASE
      WHEN latest_aena.actual_arrival IS NOT NULL THEN latest_aena.actual_arrival
      WHEN latest_aena.eta IS NOT NULL AND TIMESTAMPDIFF(MINUTE, latest_aena.eta, f.scheduled_arrival) <> 0 THEN latest_aena.eta
      WHEN latest_other_time.actual_arrival IS NOT NULL THEN latest_other_time.actual_arrival
      WHEN latest_other_time.eta IS NOT NULL AND TIMESTAMPDIFF(MINUTE, latest_other_time.eta, f.scheduled_arrival) <> 0 THEN latest_other_time.eta
      WHEN latest_other_time.eta IS NOT NULL THEN latest_other_time.eta
      WHEN latest_aena.eta IS NOT NULL THEN latest_aena.eta
      ELSE f.scheduled_arrival
    END AS effective_arrival,
    COALESCE(latest_aena.observed_at, latest_other.observed_at) AS observed_at,
    CASE WHEN latest_aena.id IS NOT NULL THEN 'aena' ELSE latest_other.source END AS source,
    CASE WHEN latest_aena.id IS NOT NULL THEN latest_aena.status ELSE latest_other.status END AS status,
    CASE
      WHEN latest_aena.eta IS NOT NULL AND TIMESTAMPDIFF(MINUTE, latest_aena.eta, f.scheduled_arrival) <> 0 THEN latest_aena.eta
      WHEN latest_other_time.eta IS NOT NULL THEN latest_other_time.eta
      ELSE COALESCE(latest_aena.eta, latest_other.eta)
    END AS eta,
    latest_aena.eta AS aena_published_eta,
    COALESCE(latest_aena.actual_departure, latest_other.actual_departure) AS actual_departure,
    COALESCE(latest_aena.actual_arrival, latest_other.actual_arrival) AS actual_arrival,
    CASE WHEN latest_aena.id IS NOT NULL THEN latest_aena.hall ELSE latest_other.hall END AS hall,
    CASE WHEN latest_aena.id IS NOT NULL THEN latest_aena.belt ELSE latest_other.belt END AS belt,
    latest_aena.belt AS aena_belt,
    latest_aena.hall AS aena_hall,
    COALESCE(latest_aena.gate, latest_other.gate) AS gate,
    COALESCE(latest_aena.stand, latest_other.stand) AS stand,
    CASE WHEN latest_aena.id IS NOT NULL THEN latest_aena.baggage_state ELSE latest_other.baggage_state END AS baggage_state,
    COALESCE(latest_aena.occupancy_level, latest_other.occupancy_level, 'no_verificable') AS occupancy_level,
    COALESCE(latest_other_time.source, latest_other.source) AS secondary_eta_source,
    COALESCE(latest_other_time.eta, latest_other.eta) AS secondary_eta,
    COALESCE(latest_other_time.actual_arrival, latest_other.actual_arrival) AS secondary_actual_arrival,
    COALESCE(latest_other_time.actual_departure, latest_other.actual_departure) AS secondary_actual_departure,
    latest_other.status AS secondary_status,
    latest_telemetry.source AS telemetry_source,
    latest_telemetry.observed_at AS telemetry_observed_at,
    latest_telemetry.status AS telemetry_status,
    latest_telemetry.latitude,
    latest_telemetry.longitude,
    latest_telemetry.altitude_m,
    latest_telemetry.ground_speed_ms,
    latest_telemetry.track_deg,
    latest_telemetry.vertical_rate_ms,
    latest_secondary_belt.source AS secondary_belt_source,
    latest_secondary_belt.observed_at AS secondary_belt_at,
    latest_secondary_belt.hall AS secondary_hall,
    latest_secondary_belt.belt AS secondary_belt,
    aena_state.last_seen_at AS authoritative_seen_at,
    CONCAT_WS(' / ', f.physical_flight, NULLIF(codes.codes, '')) AS codes,
    COALESCE(changes.aena_belt_changes, 0) AS aena_belt_changes,
    COALESCE(changes.aeroapi_belt_changes, 0) AS aeroapi_belt_changes,
    (COALESCE(changes.aena_belt_changes, 0) + COALESCE(changes.aeroapi_belt_changes, 0)) AS belt_changes,
    CASE WHEN latest_aena.id IS NOT NULL
         THEN first_aena_belt.observed_at ELSE first_other_belt.observed_at
    END AS first_belt_at,
    CASE WHEN latest_aena.id IS NOT NULL
         THEN first_aena_belt.belt ELSE first_other_belt.belt
    END AS first_belt,
    CASE WHEN latest_aena.id IS NOT NULL
         THEN first_aena_belt.hall ELSE first_other_belt.hall
    END AS first_hall,
    TIMESTAMPDIFF(
        MINUTE,
        CASE WHEN latest_aena.id IS NOT NULL
             THEN first_aena_belt.observed_at ELSE first_other_belt.observed_at
        END,
        f.scheduled_arrival
    ) AS first_belt_lead_minutes,
    latest_prediction.predicted_at,
    latest_prediction.predicted_hall,
    latest_prediction.predicted_belt,
    latest_prediction.score AS prediction_score,
    latest_prediction.confidence AS prediction_confidence,
    latest_prediction.features AS prediction_features,
    CASE WHEN latest_prediction.id IS NULL OR latest_aena.belt IS NULL THEN NULL
         WHEN CAST(latest_prediction.predicted_belt AS CHAR)=CAST(latest_aena.belt AS CHAR) THEN 1
         ELSE 0 END AS prediction_exact,
    CASE WHEN latest_prediction.id IS NULL OR latest_aena.belt IS NULL THEN NULL
         WHEN (CAST(RIGHT(TRIM(latest_prediction.predicted_belt),1) AS UNSIGNED) BETWEEN 1 AND 6
               AND CAST(RIGHT(TRIM(latest_aena.belt),1) AS UNSIGNED) BETWEEN 1 AND 6)
           OR (CAST(RIGHT(TRIM(latest_prediction.predicted_belt),1) AS UNSIGNED) BETWEEN 7 AND 8
               AND CAST(RIGHT(TRIM(latest_aena.belt),1) AS UNSIGNED) BETWEEN 7 AND 8)
         THEN 1 ELSE 0 END AS prediction_correct
FROM flights f
LEFT JOIN observations latest_aena ON latest_aena.id = (
    SELECT o.id FROM observations o
    WHERE o.flight_id = f.id AND o.source = 'aena'
    ORDER BY o.observed_at DESC, o.id DESC
    LIMIT 1
)
LEFT JOIN observations latest_other ON latest_other.id = (
    SELECT o.id FROM observations o
    WHERE o.flight_id = f.id AND o.source <> 'aena'
    ORDER BY o.observed_at DESC, o.id DESC
    LIMIT 1
)
LEFT JOIN observations latest_other_time ON latest_other_time.id = (
    SELECT o.id FROM observations o
    WHERE o.flight_id = f.id AND o.source <> 'aena'
      AND (o.actual_arrival IS NOT NULL OR o.eta IS NOT NULL)
    ORDER BY o.observed_at DESC, o.id DESC
    LIMIT 1
)
LEFT JOIN observations latest_telemetry ON latest_telemetry.id = (
    SELECT o.id FROM observations o
    WHERE o.flight_id = f.id AND o.source IN ('opensky','airlabs')
      AND o.latitude IS NOT NULL AND o.longitude IS NOT NULL
    ORDER BY o.observed_at DESC, CASE WHEN o.source='opensky' THEN 0 ELSE 1 END, o.id DESC
    LIMIT 1
)
LEFT JOIN observations latest_secondary_belt ON latest_secondary_belt.id = (
    SELECT o.id FROM observations o
    WHERE o.flight_id = f.id AND o.source <> 'aena'
      AND o.belt IS NOT NULL AND o.belt <> ''
    ORDER BY CASE o.source
               WHEN 'aeroapi' THEN 0
               WHEN 'flightstats' THEN 1
               WHEN 'airlabs' THEN 2
               ELSE 3 END,
             o.observed_at DESC, o.id DESC
    LIMIT 1
)
LEFT JOIN (
    SELECT flight_id, MAX(last_seen_at) AS last_seen_at
    FROM flight_source_state
    WHERE provider = 'aena'
    GROUP BY flight_id
) aena_state ON aena_state.flight_id = f.id
LEFT JOIN observations first_aena_belt ON first_aena_belt.id = (
    SELECT o.id FROM observations o
    WHERE o.flight_id = f.id AND o.source = 'aena'
      AND o.belt IS NOT NULL AND o.belt <> ''
    ORDER BY o.observed_at, o.id
    LIMIT 1
)
LEFT JOIN observations first_other_belt ON first_other_belt.id = (
    SELECT o.id FROM observations o
    WHERE o.flight_id = f.id AND o.source <> 'aena'
      AND o.belt IS NOT NULL AND o.belt <> ''
    ORDER BY o.observed_at, o.id
    LIMIT 1
)
LEFT JOIN (
    SELECT flight_id, GROUP_CONCAT(flight_code ORDER BY flight_code SEPARATOR ' / ') AS codes
    FROM flight_codes GROUP BY flight_id
) codes ON codes.flight_id = f.id
LEFT JOIN (
    SELECT flight_id,
           SUM(CASE WHEN source = 'aena' AND event_type = 'belt_changed' THEN 1 ELSE 0 END) AS aena_belt_changes,
           SUM(CASE WHEN source = 'aeroapi' AND event_type = 'belt_changed' THEN 1 ELSE 0 END) AS aeroapi_belt_changes,
           SUM(CASE WHEN source NOT IN ('aena','aeroapi') AND event_type = 'belt_changed' THEN 1 ELSE 0 END) AS other_belt_changes
    FROM flight_events
    GROUP BY flight_id
) changes ON changes.flight_id = f.id
LEFT JOIN predictions latest_prediction ON latest_prediction.id = (
    SELECT p.id FROM predictions p
    WHERE p.flight_id=f.id
    ORDER BY p.predicted_at,p.id
    LIMIT 1
)
WHERE f.flight_date BETWEEN :context_from AND :context_to
ORDER BY effective_arrival, f.physical_flight
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['context_from' => $fromDate, 'context_to' => $toDate]);
        $rows = $stmt->fetchAll();
        $this->suppressCodeshareDuplicates($rows);
        return $rows;
    }

    /** @param array<string,mixed> $row */
    private function nightCard(array $row, string $day): array
    {
        $coincidence = $row['belt_coincidence'] ?? null;
        if (is_array($coincidence)) {
            unset($coincidence['window_flights']);
        }
        return [
            'id' => (int)($row['id'] ?? 0),
            'operational_date' => $day,
            'physical_flight' => (string)($row['physical_flight'] ?? ''),
            'codes' => (string)($row['codes'] ?? ''),
            'origin_iata' => (string)($row['origin_iata'] ?? ''),
            'origin_name' => (string)($row['origin_name'] ?? ''),
            'scheduled_arrival' => (string)($row['scheduled_arrival'] ?? ''),
            'effective_arrival' => (string)($row['effective_arrival'] ?? ''),
            'expected_arrival' => (string)($row['expected_arrival'] ?? $row['effective_arrival'] ?? ''),
            'expected_arrival_basis' => (string)($row['expected_arrival_basis'] ?? 'programada'),
            'expected_deviation_minutes' => $row['expected_deviation_minutes'] ?? null,
            'expected_deviation_samples' => (int)($row['expected_deviation_samples'] ?? 0),
            'actual_arrival' => $row['actual_arrival'] ?? null,
            'eta' => $row['eta'] ?? null,
            'deviation_minutes' => $row['deviation_minutes'] ?? null,
            'secondary_eta' => $row['secondary_eta'] ?? null,
            'secondary_eta_source' => $row['secondary_eta_source'] ?? null,
            'flightstats' => $this->publicFlightStats($row['flightstats'] ?? null),
            'feeder' => $row['feeder'] ?? null,
            'timing_source' => $row['timing_source'] ?? null,
            'delay_reason' => $row['delay_reason'] ?? null,
            'aircraft_registration' => $row['aircraft_registration'] ?? null,
            'hall' => $row['hall'] ?? null,
            'belt' => $row['belt'] ?? null,
            'source' => $row['source'] ?? null,
            'secondary_belt' => $row['secondary_belt'] ?? null,
            'secondary_hall' => $row['secondary_hall'] ?? null,
            'predicted_belt' => $row['predicted_belt'] ?? null,
            'predicted_hall' => $row['predicted_hall'] ?? null,
            'prediction_score' => $row['prediction_score'] ?? null,
            'prediction_confidence' => $row['prediction_confidence'] ?? null,
            'is_canary' => (int)($row['is_canary'] ?? 0),
            'indicator' => (string)($row['indicator'] ?? ''),
            'belt_attention' => $row['belt_attention'] ?? null,
            'belt_attention_reason' => $row['belt_attention_reason'] ?? null,
            'belt_coincidence' => $coincidence,
        ];
    }

    /** @param array<string,mixed> $a @param array<string,mixed> $b */
    private function nightRank(array $a, array $b): int
    {
        $order = ['perfecto' => 4, 'muy_bueno' => 3, 'parcial' => 2, 'bajo' => 1];
        $score = ((int)($b['belt_coincidence']['score_10'] ?? $b['belt_coincidence']['score'] ?? 0))
            <=> ((int)($a['belt_coincidence']['score_10'] ?? $a['belt_coincidence']['score'] ?? 0));
        if ($score !== 0) return $score;
        $rating = ($order[$b['belt_coincidence']['rating'] ?? 'bajo'] ?? 0) <=> ($order[$a['belt_coincidence']['rating'] ?? 'bajo'] ?? 0);
        if ($rating !== 0) return $rating;
        return strcmp((string)$a['expected_arrival'], (string)$b['expected_arrival']);
    }

    private function isNightArrival(string $dateTime, int $fromHour = self::NIGHT_FROM_HOUR): bool
    {
        $hour = $this->arrivalHour($dateTime);
        return $hour >= $fromHour || $hour < OperationalDay::CUTOFF_HOUR;
    }

    private function isEveningArrival(string $dateTime): bool
    {
        $hour = $this->arrivalHour($dateTime);
        return $hour >= self::EVENING_FROM_HOUR || $hour < OperationalDay::CUTOFF_HOUR;
    }

    private function arrivalHour(string $dateTime): int
    {
        if ($dateTime === '') return -1;
        return (int)(new \DateTimeImmutable($dateTime))->format('G');
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function suppressCodeshareDuplicates(array &$rows): void
    {
        $operators = [];
        foreach ($rows as $row) {
            $physical = strtoupper((string)($row['physical_flight'] ?? ''));
            if (preg_match('/^(?:VLG|IBS|ANE)/', $physical)) {
                $operators[$physical][] = $row;
            }
        }
        if ($operators === []) return;

        $rows = array_values(array_filter($rows, static function (array $row) use ($operators): bool {
            $physical = strtoupper((string)($row['physical_flight'] ?? ''));
            if (!str_starts_with($physical, 'IBE')) return true;
            $codes = preg_split('/\s*\/\s*/', strtoupper((string)($row['codes'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $arrival = strtotime((string)($row['scheduled_arrival'] ?? ''));
            foreach ($codes as $code) {
                foreach ($operators[$code] ?? [] as $canonical) {
                    if ((string)($canonical['origin_iata'] ?? '') !== (string)($row['origin_iata'] ?? '')) continue;
                    $canonicalArrival = strtotime((string)($canonical['scheduled_arrival'] ?? ''));
                    if ($arrival !== false && $canonicalArrival !== false && abs($arrival - $canonicalArrival) <= 10800) {
                        return false;
                    }
                }
            }
            return true;
        }));
    }

    /**
     * Resumen ligero de los vuelos canarios de varios días operativos.
     *
     * @return array<string,mixed>
     */
    public function canaryWeek(string $fromDate, int $days = 7): array
    {
        $days = max(1, min(14, $days));
        $cachePath = PROJECT_ROOT . '/storage/cache/canary-week-v3-' . $fromDate . '-' . $days . '.json';
        $cached = $this->jsonCacheGet($cachePath, 60);
        if ($cached !== null) return $cached + ['cache' => 'file'];
        $from = OperationalDay::window($fromDate)['from'];
        $to = (new \DateTimeImmutable($from))->modify("+{$days} day")->format('Y-m-d H:i:s');
        $prediction = $this->tableExists('predictions')
            ? '(SELECT p.predicted_belt FROM predictions p WHERE p.flight_id=f.id ORDER BY p.predicted_at,p.id LIMIT 1)'
            : 'NULL';
        $stmt = $this->pdo->prepare(
            "SELECT f.id,f.flight_date,f.physical_flight,f.origin_iata,f.origin_name,f.scheduled_arrival,
                    (SELECT GROUP_CONCAT(c.flight_code ORDER BY c.flight_code SEPARATOR ' / ')
                     FROM flight_codes c WHERE c.flight_id=f.id) AS codes,
                    (SELECT o.belt FROM observations o
                     WHERE o.flight_id=f.id AND o.source='aena' AND o.belt IS NOT NULL AND o.belt<>''
                     ORDER BY o.observed_at DESC,o.id DESC LIMIT 1) AS official_belt,
                    (SELECT COALESCE(o.actual_arrival,o.eta) FROM observations o
                     WHERE o.flight_id=f.id AND o.source='aena'
                     ORDER BY o.observed_at DESC,o.id DESC LIMIT 1) AS aena_arrival,
                    {$prediction} AS predicted_belt
             FROM flights f
             WHERE f.is_canary=1 AND f.scheduled_arrival>=:from AND f.scheduled_arrival<:to
             ORDER BY f.scheduled_arrival,f.physical_flight"
        );
        $stmt->execute(['from' => $from, 'to' => $to]);
        $rows = $stmt->fetchAll();
        $this->suppressCodeshareDuplicates($rows);

        $summary = [];
        $cursor = new \DateTimeImmutable($fromDate);
        for ($i = 0; $i < $days; $i++) {
            $date = $cursor->modify("+{$i} day")->format('Y-m-d');
            $summary[$date] = ['date' => $date, 'count' => 0, 'red_official' => 0, 'red_predicted' => 0, 'origins' => []];
        }
        $origins = [];
        $flights = [];
        foreach ($rows as $row) {
            $day = OperationalDay::current(new \DateTimeImmutable((string)$row['scheduled_arrival']));
            if (!isset($summary[$day])) continue;
            $iata = (string)$row['origin_iata'];
            $official = $this->beltNumber($row['official_belt'] ?? null);
            $predicted = $this->beltNumber($row['predicted_belt'] ?? null);
            $summary[$day]['count']++;
            $summary[$day]['origins'][$iata] = ($summary[$day]['origins'][$iata] ?? 0) + 1;
            if ($official !== null && $official >= 7) $summary[$day]['red_official']++;
            elseif ($official === null && $predicted !== null && $predicted >= 7) $summary[$day]['red_predicted']++;
            $origins[$iata] ??= ['iata' => $iata, 'name' => (string)$row['origin_name'], 'count' => 0];
            $origins[$iata]['count']++;
            $flights[] = [
                'id' => (int)$row['id'],
                'operational_date' => $day,
                'physical_flight' => (string)$row['physical_flight'],
                'origin_iata' => $iata,
                'origin_name' => (string)$row['origin_name'],
                'scheduled_arrival' => (string)$row['scheduled_arrival'],
                'effective_arrival' => (string)($row['aena_arrival'] ?: $row['scheduled_arrival']),
                'official_belt' => $official,
                'predicted_belt' => $predicted,
            ];
        }
        usort($origins, static fn(array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['name'], $b['name']));
        $this->attachCanaryOccupancy($flights, $fromDate, $days);

        $payload = [
            'from' => $fromDate,
            'days' => array_values($summary),
            'origins' => $origins,
            'flights' => $flights,
        ];
        $this->jsonCachePut($cachePath, $payload);
        return $payload + ['cache' => 'fresh'];
    }

    /**
     * Mediana del adelanto/retraso real (llegada real − programada) de los
     * últimos 60 días, por vuelo físico, origen y franja de tres horas.
     *
     * @return array{global:?array{median:int,samples:int},flights:array<string,array{median:int,samples:int}>,origins:array<string,array{median:int,samples:int}>,hours:array<int,array{median:int,samples:int}>}
     */
    public function arrivalDeviationProfile(): array
    {
        $empty = ['global' => null, 'flights' => [], 'origins' => [], 'hours' => []];
        $cacheFile = PROJECT_ROOT . '/storage/cache/arrival-deviation.json';
        if (is_file($cacheFile) && filemtime($cacheFile) > time() - 3600) {
            $cached = json_decode((string)file_get_contents($cacheFile), true);
            if (is_array($cached) && array_key_exists('origins', $cached)) return $cached + $empty;
        }

        try {
            $stmt = $this->pdo->query(
                "SELECT f.physical_flight,f.origin_iata,HOUR(f.scheduled_arrival) AS scheduled_hour,
                 TIMESTAMPDIFF(MINUTE,f.scheduled_arrival,(
                    SELECT o.actual_arrival FROM observations o
                    WHERE o.flight_id=f.id AND o.actual_arrival IS NOT NULL
                    ORDER BY o.source='aena' DESC,o.observed_at DESC,o.id DESC LIMIT 1
                 )) AS deviation
                 FROM flights f
                 WHERE f.scheduled_arrival BETWEEN DATE_SUB(NOW(),INTERVAL 60 DAY) AND NOW()"
            );
            $rows = $stmt ? $stmt->fetchAll() : [];
        } catch (\Throwable $error) {
            error_log('arrivalDeviationProfile: ' . $error->getMessage());
            return $empty;
        }

        $all = $flights = $origins = $hours = [];
        foreach ($rows as $row) {
            if ($row['deviation'] === null) continue;
            $deviation = (int)$row['deviation'];
            if (abs($deviation) > 360) continue;
            $all[] = $deviation;
            $flights[strtoupper((string)$row['physical_flight'])][] = $deviation;
            $origins[strtoupper((string)$row['origin_iata'])][] = $deviation;
            $hours[intdiv((int)$row['scheduled_hour'], 3) * 3][] = $deviation;
        }
        $summarise = static function (array $groups): array {
            $result = [];
            foreach ($groups as $key => $values) {
                sort($values);
                $count = count($values);
                $middle = intdiv($count, 2);
                $median = $count % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
                $result[$key] = ['median' => (int)round($median), 'samples' => $count];
            }
            return $result;
        };
        $profile = [
            'global' => $all ? $summarise(['all' => $all])['all'] : null,
            'flights' => $summarise($flights),
            'origins' => $summarise($origins),
            'hours' => $summarise($hours),
        ];
        if (is_dir(dirname($cacheFile)) && is_writable(dirname($cacheFile))) {
            @file_put_contents($cacheFile, json_encode($profile), LOCK_EX);
        }
        return $profile;
    }

    public function predictionSummary(?string $beforeDate = null): array
    {
        return (new PredictionEngine($this->pdo))->summary($beforeDate);
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function attachBeltAverages(array &$rows, string $date): void
    {
        $physicalFlights = array_values(array_unique(array_filter(array_column($rows, 'physical_flight'))));
        $origins = array_values(array_unique(array_filter(array_column($rows, 'origin_iata'))));
        $conditions = [];
        $params = ['history_date' => $date];

        if ($physicalFlights) {
            $names = [];
            foreach ($physicalFlights as $index => $code) {
                $name = 'physical_' . $index;
                $names[] = ':' . $name;
                $params[$name] = $code;
            }
            $conditions[] = 'hf.physical_flight IN (' . implode(',', $names) . ')';
        }
        if ($origins) {
            $names = [];
            foreach ($origins as $index => $origin) {
                $name = 'origin_' . $index;
                $names[] = ':' . $name;
                $params[$name] = $origin;
            }
            $conditions[] = 'hf.origin_iata IN (' . implode(',', $names) . ')';
        }
        if (!$conditions) return;

        $stmt = $this->pdo->prepare(
            'SELECT hf.id,hf.physical_flight,hf.origin_iata,
             TIMESTAMPDIFF(MINUTE, MIN(o.observed_at), hf.scheduled_arrival) AS lead_minutes,
             (SELECT final_o.belt FROM observations final_o
              WHERE final_o.flight_id=hf.id AND final_o.source=\'aena\'
              AND final_o.belt IS NOT NULL AND final_o.belt<>\'\'
              ORDER BY final_o.observed_at DESC,final_o.id DESC LIMIT 1) AS final_belt
             FROM flights hf
             INNER JOIN observations o ON o.flight_id=hf.id
             WHERE hf.flight_date<:history_date AND o.source=\'aena\'
             AND o.belt IS NOT NULL AND o.belt<>\'\'
             AND (' . implode(' OR ', $conditions) . ')
             GROUP BY hf.id,hf.physical_flight,hf.origin_iata,hf.scheduled_arrival'
        );
        $stmt->execute($params);

        $byPhysical = [];
        $byOrigin = [];
        $beltsByPhysical = [];
        $beltsByOrigin = [];
        foreach ($stmt->fetchAll() as $history) {
            $lead = (int)$history['lead_minutes'];
            if ($lead >= -720 && $lead <= 10080) {
                $byPhysical[$history['physical_flight']][] = $lead;
                $byOrigin[$history['origin_iata']][] = $lead;
            }
            $belt = $this->beltNumber($history['final_belt'] ?? null);
            if ($belt !== null) {
                $beltsByPhysical[$history['physical_flight']][] = $belt;
                $beltsByOrigin[$history['origin_iata']][] = $belt;
            }
        }

        foreach ($rows as &$row) {
            $flightSamples = $byPhysical[$row['physical_flight']] ?? [];
            $originSamples = $byOrigin[$row['origin_iata']] ?? [];
            $row['belt_lead_flight_average_minutes'] = $flightSamples
                ? (int)round(array_sum($flightSamples) / count($flightSamples)) : null;
            $row['belt_lead_flight_samples'] = count($flightSamples);
            $row['belt_lead_origin_average_minutes'] = $originSamples
                ? (int)round(array_sum($originSamples) / count($originSamples)) : null;
            $row['belt_lead_origin_samples'] = count($originSamples);
            $row['belt_distribution_flight'] = $this->beltDistribution(
                $beltsByPhysical[$row['physical_flight']] ?? []
            );
            $row['belt_distribution_origin'] = $this->beltDistribution(
                $beltsByOrigin[$row['origin_iata']] ?? []
            );
        }
        unset($row);
    }

    private function beltNumber(mixed $value): ?int
    {
        if ($value === null || $value === '') return null;
        if (!preg_match('/(?:^|\\D)([1-8])$/', trim((string)$value), $match)) return null;
        return (int)$match[1];
    }

    /** @param array<int,int> $observations @return array<string,mixed> */
    private function beltDistribution(array $observations): array
    {
        $samples = count($observations);
        $counts = array_fill(1, 8, 0);
        foreach ($observations as $belt) {
            if (isset($counts[$belt])) $counts[$belt]++;
        }
        $belts = [];
        foreach ($counts as $belt => $count) {
            $belts[] = [
                'belt' => $belt,
                'count' => $count,
                'percentage' => $samples ? round(($count / $samples) * 100, 1) : 0.0,
            ];
        }
        $redCount = $counts[7] + $counts[8];
        $redRate = $samples ? round(($redCount / $samples) * 100, 1) : 0.0;
        $classification = $samples < 5 ? 'historico_insuficiente'
            : ($redRate >= 70 ? 'caliente_fuerte' : ($redRate > 50 ? 'caliente_confirmado' : 'sin_propension_roja'));
        return [
            'samples' => $samples,
            'belts' => $belts,
            'red_count' => $redCount,
            'red_percentage' => $redRate,
            'classification' => $classification,
        ];
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function attachBeltEvents(array &$rows): void
    {
        $ids = array_map('intval', array_column($rows, 'id'));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $analysisAvailable = $this->tableExists('belt_change_analyses');
        $analysisSelect = $analysisAvailable
            ? ',a.reason_code AS analysis_reason_code,a.reason_label AS analysis_reason_label,
               a.reason_detail AS analysis_reason_detail,a.confidence AS analysis_confidence,
               a.official_reason AS analysis_official_reason,a.evidence AS analysis_evidence,
               a.analyzed_at AS analysis_analyzed_at'
            : '';
        $analysisJoin = $analysisAvailable
            ? " LEFT JOIN belt_change_analyses a ON a.id=(
                  SELECT ba.id FROM belt_change_analyses ba
                  WHERE ba.flight_event_id=e.id ORDER BY ba.analyzed_at DESC,ba.id DESC LIMIT 1
                )"
            : '';
        $stmt = $this->pdo->prepare(
            "SELECT e.id,e.flight_id,e.source,e.event_type,e.before_value,e.after_value,e.reason_code,
             e.reason_detail,e.confidence,e.evidence,e.detected_at{$analysisSelect}
             FROM flight_events e{$analysisJoin}
             WHERE e.flight_id IN ($placeholders)
             AND e.source IN ('aena','aeroapi')
             AND e.event_type IN ('belt_assigned','belt_changed','belt_removed')
             ORDER BY e.detected_at,e.id"
        );
        $stmt->execute($ids);
        $eventsByFlight = [];
        foreach ($stmt->fetchAll() as $event) {
            if (is_string($event['evidence'] ?? null)) {
                $decoded = json_decode($event['evidence'], true);
                $event['evidence'] = is_array($decoded) ? $decoded : null;
            }
            if (is_string($event['analysis_evidence'] ?? null)) {
                $decoded = json_decode($event['analysis_evidence'], true);
                $event['analysis_evidence'] = is_array($decoded) ? $decoded : null;
            }
            if (isset($event['analysis_official_reason'])) {
                $event['analysis_official_reason'] = (int)$event['analysis_official_reason'];
            }
            $eventsByFlight[(int)$event['flight_id']][] = $event;
        }
        foreach ($rows as &$row) {
            $row['belt_events'] = $eventsByFlight[(int)$row['id']] ?? [];
        }
        unset($row);
    }

    /** @param list<array<string,mixed>> $flights */
    private function attachCanaryOccupancy(array &$flights, string $fromDate, int $days): void
    {
        if ($flights === []) return;
        $from = (new \DateTimeImmutable($fromDate))->modify('-1 day')->format('Y-m-d');
        $to = (new \DateTimeImmutable($fromDate))->modify('+' . ($days + 1) . ' day')->format('Y-m-d');
        $rows = $this->boardRows($from, $to);
        $this->attachFlightStatsSnapshots($rows);
        $this->attachAeroApiSnapshots($rows);
        $this->attachFeeders($rows);
        $rows = (new MatrixEngine())->decorate(
            $rows,
            $this->arrivalDeviationProfile(),
            [],
            'canary'
        );
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int)($row['id'] ?? 0)] = $row;
        }
        foreach ($flights as &$flight) {
            $row = $byId[(int)$flight['id']] ?? null;
            if (!is_array($row)) continue;
            $coincidence = $row['belt_coincidence'] ?? null;
            if (is_array($coincidence)) unset($coincidence['window_flights']);
            $flight['belt_coincidence'] = $coincidence;
            $flight['expected_arrival'] = (string)($row['expected_arrival'] ?? $row['effective_arrival'] ?? $flight['effective_arrival']);
            $flight['effective_arrival'] = (string)($row['effective_arrival'] ?? $flight['effective_arrival']);
            $flight['eta'] = $row['eta'] ?? $flight['eta'] ?? null;
            $flight['deviation_minutes'] = $row['deviation_minutes'] ?? null;
            $flight['flightstats'] = $this->publicFlightStats($row['flightstats'] ?? null);
            $flight['feeder'] = $row['feeder'] ?? null;
            $flight['aircraft_registration'] = $row['aircraft_registration'] ?? $flight['aircraft_registration'] ?? null;
            $flight['timing_source'] = $row['timing_source'] ?? $flight['timing_source'] ?? null;
            $flight['delay_reason'] = $row['delay_reason'] ?? $flight['delay_reason'] ?? null;
            $flight['belt'] = $row['belt'] ?? null;
            $flight['hall'] = $row['hall'] ?? null;
            $flight['source'] = $row['source'] ?? null;
            $flight['predicted_hall'] = $row['predicted_hall'] ?? null;
            $predicted = $this->beltNumber($row['predicted_belt'] ?? $flight['predicted_belt'] ?? null);
            if ($predicted !== null) $flight['predicted_belt'] = $predicted;
            $official = $this->beltNumber($row['belt'] ?? $flight['official_belt'] ?? null);
            if ($official !== null) $flight['official_belt'] = $official;
        }
        unset($flight);
    }

    /** @return array<string,mixed>|null */
    private function jsonCacheGet(string $path, int $ttl): ?array
    {
        if ($ttl < 1 || !is_file($path) || filemtime($path) <= time() - $ttl) return null;
        $data = json_decode((string)file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    /** @param array<string,mixed>|list<array<string,mixed>> $data */
    private function jsonCachePut(string $path, array $data): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) return;
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) return;
        $tmp = $path . '.tmp';
        if (file_put_contents($tmp, $encoded, LOCK_EX) === false) return;
        @rename($tmp, $path);
    }

    private function tableExists(string $table): bool
    {
        if (!preg_match('/^[a-z0-9_]+$/i', $table)) return false;
        try {
            return (bool)$this->pdo->query('SHOW TABLES LIKE ' . $this->pdo->quote($table))->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function attachBeltAttention(array &$rows): void
    {
        $now = time();
        foreach ($rows as &$row) {
            $row['belt_attention'] = null;
            $row['belt_attention_reason'] = null;
            $dual = BeltDualSource::evaluate($row);
            $row['belt_dual'] = $dual;
            $status = strtolower((string)(($row['status'] ?? '') . ' ' . ($row['baggage_state'] ?? '')));
            if (preg_match('/final|cancel|equipaje entregado|entrega finalizada|completed/', $status)) continue;

            // Cualquier cambio o divergencia Aena↔FA → avisar YA (análisis manual).
            if ($dual['attention'] !== null) {
                $row['belt_attention'] = $dual['attention'];
                $row['belt_attention_reason'] = $dual['attention_reason'];
                continue;
            }
            if ((int)($row['belt_changes'] ?? 0) > 0
                || (int)($row['aena_belt_changes'] ?? 0) > 0
                || (int)($row['aeroapi_belt_changes'] ?? 0) > 0) {
                $row['belt_attention'] = 'critical';
                $aenaCh = (int)($row['aena_belt_changes'] ?? 0);
                $faCh = (int)($row['aeroapi_belt_changes'] ?? 0);
                $bits = [];
                if ($aenaCh > 0) $bits[] = "Aena ×{$aenaCh}";
                if ($faCh > 0) $bits[] = "FlightAware ×{$faCh}";
                $row['belt_attention_reason'] = 'Cambio de cinta (' . implode(' · ', $bits ?: ['fuente'])
                    . '): notificar vigilados y análisis manual. No esperar acuerdo.';
                continue;
            }
            if (($row['secondary_belt_state'] ?? null) === 'candidate' && !empty($row['secondary_belt'])) {
                $sourceRaw = strtolower((string)($row['secondary_belt_source'] ?? ''));
                $source = $sourceRaw === 'aeroapi'
                    ? 'FlightAware AeroAPI'
                    : strtoupper((string)($row['secondary_belt_source'] ?? 'API'));
                $row['belt_attention'] = $sourceRaw === 'aeroapi' ? 'critical' : 'important';
                $row['belt_attention_reason'] = $source . ' cinta '
                    . trim((string)(($row['secondary_hall'] ?? '') !== '' ? $row['secondary_hall'] . '/' : '') . $row['secondary_belt'])
                    . ' distinta de Aena: reconsultar ambas YA · análisis manual.';
                continue;
            }
            $officialBelt = ($row['source'] ?? null) === 'aena' && !empty($row['belt']);
            if ($officialBelt) continue;
            if (!empty($row['actual_arrival']) || preg_match('/aterr|landed|tierra|entrega/', $status)) {
                $row['belt_attention'] = 'critical';
                $row['belt_attention_reason'] = 'El vuelo ya está en tierra y Aena todavía no confirma cinta.';
                continue;
            }
            $lead = $row['belt_lead_flight_average_minutes'] ?? $row['belt_lead_origin_average_minutes'] ?? null;
            $scheduled = strtotime((string)($row['scheduled_arrival'] ?? ''));
            if ($lead !== null && $scheduled !== false && $now >= $scheduled - ((int)$lead * 60)) {
                $row['belt_attention'] = 'important';
                $row['belt_attention_reason'] = 'La cinta sigue pendiente después del momento medio histórico de publicación.';
            }
        }
        unset($row);
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function attachTelemetryTrails(array &$rows): void
    {
        $ids = array_map('intval', array_column($rows, 'id'));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT flight_id,source,observed_at,latitude,longitude,altitude_m,ground_speed_ms,track_deg
             FROM observations
             WHERE flight_id IN ($placeholders) AND source IN ('opensky','airlabs')
             AND latitude IS NOT NULL AND longitude IS NOT NULL
             AND observed_at>=DATE_SUB(NOW(),INTERVAL 6 HOUR)
             ORDER BY flight_id,observed_at,id"
        );
        $stmt->execute($ids);
        $trails = [];
        foreach ($stmt->fetchAll() as $point) {
            $flightId = (int)$point['flight_id'];
            $trails[$flightId][] = $point;
            if (count($trails[$flightId]) > 20) array_shift($trails[$flightId]);
        }
        foreach ($rows as &$row) {
            $row['telemetry_trail'] = $trails[(int)$row['id']] ?? [];
        }
        unset($row);
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function attachFlightAwareSnapshots(array &$rows): void
    {
        foreach ($rows as &$row) $row['flightaware'] = null;
        unset($row);
        if (!$this->tableExists('flightaware_snapshots')) return;
        $ids = array_map('intval', array_column($rows, 'id'));
        if ($ids === []) return;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT s.* FROM flightaware_snapshots s
             WHERE s.flight_id IN ($placeholders)
               AND s.id=(SELECT s2.id FROM flightaware_snapshots s2
                         WHERE s2.flight_id=s.flight_id ORDER BY s2.observed_at DESC,s2.id DESC LIMIT 1)"
        );
        $stmt->execute($ids);
        $indexed = [];
        foreach ($stmt->fetchAll() as $snapshot) $indexed[(int)$snapshot['flight_id']] = $snapshot;
        foreach ($rows as &$row) {
            $row['flightaware'] = $indexed[(int)$row['id']] ?? null;
            if (empty($row['aircraft_type']) && !empty($row['flightaware']['aircraft_type'])) {
                $row['aircraft_type'] = $row['flightaware']['aircraft_type'];
            }
        }
        unset($row);
    }

    public function flightAwareSnapshot(int $flightId): ?array
    {
        if (!$this->tableExists('flightaware_snapshots')) return null;
        $stmt = $this->pdo->prepare(
            'SELECT id,flight_id,observed_at,public_url,status_text,aircraft_type,altitude_ft,
                    speed_mph,distance_mi,duration_text,departure_text,arrival_text
             FROM flightaware_snapshots WHERE flight_id=? ORDER BY observed_at DESC,id DESC LIMIT 1'
        );
        $stmt->execute([$flightId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed>|null $snapshot @return array<string,mixed>|null */
    private function publicFlightStats(mixed $snapshot): ?array
    {
        if (!is_array($snapshot) || $snapshot === []) return null;
        return [
            'observed_at' => $snapshot['observed_at'] ?? null,
            'public_url' => $snapshot['public_url'] ?? null,
            'status_text' => $snapshot['status_text'] ?? null,
            'delay_minutes' => isset($snapshot['delay_minutes']) && $snapshot['delay_minutes'] !== null
                ? (int)$snapshot['delay_minutes'] : null,
            'eta' => $snapshot['eta'] ?? null,
            'actual_departure' => $snapshot['actual_departure'] ?? null,
            'actual_arrival' => $snapshot['actual_arrival'] ?? null,
            'departure_text' => $snapshot['departure_text'] ?? null,
            'arrival_text' => $snapshot['arrival_text'] ?? null,
            'phase' => $snapshot['phase'] ?? null,
        ];
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function attachFeeders(array &$rows): void
    {
        (new FlightFeederService($this->pdo))->attach($rows);
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function attachFlightStatsSnapshots(array &$rows): void
    {
        foreach ($rows as &$row) $row['flightstats'] = null;
        unset($row);
        if (!$this->tableExists('flightstats_snapshots')) return;
        $ids = array_map('intval', array_column($rows, 'id'));
        if ($ids === []) return;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT s.id,s.flight_id,s.observed_at,s.public_url,s.iata_carrier,s.iata_number,s.status_text,
                    s.delay_minutes,s.eta,s.actual_departure,s.actual_arrival,s.departure_text,s.arrival_text,s.phase
             FROM flightstats_snapshots s
             WHERE s.flight_id IN ($placeholders)
             ORDER BY s.flight_id, s.observed_at DESC, s.id DESC"
        );
        $stmt->execute($ids);
        $scheduledById = [];
        foreach ($rows as $row) {
            $scheduledById[(int)$row['id']] = (string)($row['scheduled_arrival'] ?? '');
        }
        $indexed = [];
        foreach ($stmt->fetchAll() as $snapshot) {
            $id = (int)$snapshot['flight_id'];
            if (isset($indexed[$id])) continue;
            if (FlightStatsParser::isPlaceholder($snapshot, $scheduledById[$id] ?? '')) continue;
            $indexed[$id] = $snapshot;
        }
        foreach ($rows as &$row) {
            $row['flightstats'] = $indexed[(int)$row['id']] ?? null;
        }
        unset($row);
    }

    public function flightStatsSnapshot(int $flightId): ?array
    {
        if (!$this->tableExists('flightstats_snapshots')) return null;
        $stmt = $this->pdo->prepare(
            'SELECT s.id,s.flight_id,s.observed_at,s.public_url,s.iata_carrier,s.iata_number,s.status_text,s.delay_minutes,
                    s.eta,s.actual_departure,s.actual_arrival,s.departure_text,s.arrival_text,s.phase,
                    f.scheduled_arrival
             FROM flightstats_snapshots s
             INNER JOIN flights f ON f.id=s.flight_id
             WHERE s.flight_id=?
             ORDER BY s.observed_at DESC,s.id DESC
             LIMIT 8'
        );
        $stmt->execute([$flightId]);
        $chosen = null;
        foreach ($stmt->fetchAll() as $row) {
            $scheduled = (string)($row['scheduled_arrival'] ?? '');
            unset($row['scheduled_arrival']);
            if ($chosen === null) $chosen = $row;
            if (!FlightStatsParser::isPlaceholder($row, $scheduled)) return $row;
        }
        return is_array($chosen) ? $chosen : null;
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function attachAeroApiSnapshots(array &$rows): void
    {
        foreach ($rows as &$row) $row['aeroapi'] = null;
        unset($row);
        if (!$this->tableExists('aeroapi_snapshots')) return;
        $ids = array_map('intval', array_column($rows, 'id'));
        if ($ids === []) return;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT s.id,s.flight_id,s.observed_at,s.public_url,s.fa_flight_id,s.ident_iata,s.ident_icao,s.status_text,
                    s.delay_minutes,s.eta,s.actual_departure,s.actual_arrival,s.gate,s.belt,s.registration,
                    s.aircraft_type,s.phase,s.progress_percent
             FROM aeroapi_snapshots s
             WHERE s.flight_id IN ($placeholders)
             ORDER BY s.flight_id, s.observed_at DESC, s.id DESC"
        );
        $stmt->execute($ids);
        $indexed = [];
        foreach ($stmt->fetchAll() as $snapshot) {
            $id = (int)$snapshot['flight_id'];
            if (isset($indexed[$id])) continue;
            $indexed[$id] = $snapshot;
        }
        foreach ($rows as &$row) {
            $row['aeroapi'] = $indexed[(int)$row['id']] ?? null;
            if (empty($row['aircraft_registration']) && !empty($row['aeroapi']['registration'])) {
                $row['aircraft_registration'] = $row['aeroapi']['registration'];
            }
            if (empty($row['aircraft_type']) && !empty($row['aeroapi']['aircraft_type'])) {
                $row['aircraft_type'] = $row['aeroapi']['aircraft_type'];
            }
        }
        unset($row);
    }

    public function aeroApiSnapshot(int $flightId): ?array
    {
        if (!$this->tableExists('aeroapi_snapshots')) return null;
        $stmt = $this->pdo->prepare(
            'SELECT id,flight_id,observed_at,public_url,fa_flight_id,ident_iata,ident_icao,status_text,delay_minutes,
                    eta,actual_departure,actual_arrival,gate,belt,registration,aircraft_type,phase,progress_percent
             FROM aeroapi_snapshots WHERE flight_id=? ORDER BY observed_at DESC,id DESC LIMIT 1'
        );
        $stmt->execute([$flightId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function history(int $flightId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, source, observed_at, status, eta, actual_departure, actual_arrival,
                    hall, belt, gate, stand, baggage_state, latitude, longitude,
                    altitude_m, ground_speed_ms, track_deg, vertical_rate_ms, occupancy_level
             FROM observations WHERE flight_id = ? ORDER BY observed_at, id'
        );
        $stmt->execute([$flightId]);
        return $stmt->fetchAll();
    }

    public function upsertFlight(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO flights
             (flight_date, physical_flight, origin_iata, origin_name, scheduled_arrival,
              traffic_class, border_control, is_canary, aircraft_registration, aircraft_icao24,
              aircraft_type, capacity)
             VALUES (:flight_date, :physical_flight, :origin_iata, :origin_name, :scheduled_arrival,
              :traffic_class, :border_control, :is_canary, :aircraft_registration, :aircraft_icao24,
              :aircraft_type, :capacity)
             ON DUPLICATE KEY UPDATE
              id=LAST_INSERT_ID(id), origin_name=VALUES(origin_name),
              scheduled_arrival=VALUES(scheduled_arrival), traffic_class=VALUES(traffic_class),
              border_control=VALUES(border_control), is_canary=VALUES(is_canary),
              aircraft_registration=COALESCE(VALUES(aircraft_registration), aircraft_registration),
              aircraft_icao24=COALESCE(VALUES(aircraft_icao24), aircraft_icao24),
              aircraft_type=COALESCE(VALUES(aircraft_type), aircraft_type),
              capacity=COALESCE(VALUES(capacity), capacity)'
        );
        $stmt->execute($data);
        return (int)$this->pdo->lastInsertId();
    }

    public function addObservation(int $flightId, array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO observations
             (flight_id, source, observed_at, status, eta, actual_departure, actual_arrival,
              hall, belt, gate, stand, baggage_state, occupancy_level, raw_data)
             VALUES (:flight_id, :source, :observed_at, :status, :eta, :actual_departure, :actual_arrival,
              :hall, :belt, :gate, :stand, :baggage_state, :occupancy_level, :raw_data)'
        );
        $stmt->execute([
            'flight_id' => $flightId,
            'source' => $data['source'],
            'observed_at' => $data['observed_at'],
            'status' => $data['status'] ?: null,
            'eta' => $data['eta'] ?: null,
            'actual_departure' => $data['actual_departure'] ?: null,
            'actual_arrival' => $data['actual_arrival'] ?: null,
            'hall' => $data['hall'] ?: null,
            'belt' => $data['belt'] ?: null,
            'gate' => $data['gate'] ?: null,
            'stand' => $data['stand'] ?: null,
            'baggage_state' => $data['baggage_state'] ?: null,
            'occupancy_level' => $data['occupancy_level'] ?: 'no_verificable',
            'raw_data' => $data['raw_data'] ?? null,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function trackedAircraft(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, physical_flight, aircraft_icao24 FROM flights
             WHERE flight_date BETWEEN CURRENT_DATE() AND DATE_ADD(CURRENT_DATE(), INTERVAL 1 DAY)
             AND aircraft_icao24 IS NOT NULL"
        );
        return $stmt->fetchAll();
    }
}
