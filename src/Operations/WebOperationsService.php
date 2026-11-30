<?php
declare(strict_types=1);

namespace SevillaMatrix\Operations;

use PDO;
use RuntimeException;
use SevillaMatrix\Api\AirLabsClient;
use SevillaMatrix\Api\AviationWeatherClient;
use SevillaMatrix\Api\OpenSkyClient;
use SevillaMatrix\Env;
use SevillaMatrix\Notifications\WebPushService;
use SevillaMatrix\Sync\AeroApiIngestService;
use SevillaMatrix\Sync\AeroApiQuotaService;
use SevillaMatrix\Sync\FlightReconciliationService;
use SevillaMatrix\Sync\FlightStatsIngestService;
use Throwable;

final class WebOperationsService
{
    private const ACTIONS = ['aena', 'airlabs', 'airlabs_watched', 'opensky', 'weather', 'flightstats', 'aeroapi', 'push', 'all'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        $requiredTables = [
            'flights', 'observations', 'weather_observations', 'fetch_runs',
            'sync_runs', 'flight_source_state', 'flight_events',
            'push_subscriptions', 'flight_watches', 'push_outbox',
            'flight_focus_requests',
        ];
        $existing = [];
        $stmt = $this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $existing[(string)$table] = true;
        }

        $latestRuns = [];
        if (isset($existing['sync_runs'])) {
            $latestRuns = $this->pdo->query(
                'SELECT id, provider, mode, started_at, finished_at, status, records_received,
                        observations_created, events_created, error_message
                 FROM sync_runs ORDER BY id DESC LIMIT 8'
            )->fetchAll();
        }
        $latestFetchRuns = [];
        if (isset($existing['fetch_runs'])) {
            $latestFetchRuns = $this->pdo->query(
                'SELECT id, provider, started_at, finished_at, ok, records_count, error_message
                 FROM fetch_runs ORDER BY id DESC LIMIT 12'
            )->fetchAll();
        }

        $providerHealth = $this->providerHealth($existing);

        return [
            'ok' => true,
            'server_time' => date('Y-m-d H:i:s'),
            'php_version' => PHP_VERSION,
            'extensions' => [
                'pdo_mysql' => extension_loaded('pdo_mysql'),
                'curl' => extension_loaded('curl'),
                'json' => extension_loaded('json'),
            ],
            'providers' => [
                'aena' => $this->configured('AENA_INGEST_TOKEN'),
                'airlabs' => $this->airLabsKeys() !== [],
                'airlabs_keys' => count($this->airLabsKeys()),
                'opensky' => $this->configured('OPENSKY_CLIENT_ID') && $this->configured('OPENSKY_CLIENT_SECRET'),
                'aviationweather' => true,
                'aeroapi' => (new AeroApiIngestService($this->pdo))->configured(),
            ],

            'storage' => [
                'cache_writable' => is_dir(PROJECT_ROOT . '/storage/cache') && is_writable(PROJECT_ROOT . '/storage/cache'),
                'logs_writable' => is_dir(PROJECT_ROOT . '/storage/logs') && is_writable(PROJECT_ROOT . '/storage/logs'),
            ],
            'tables' => array_map(
                static fn(string $table): array => ['name' => $table, 'ready' => isset($existing[$table])],
                $requiredTables
            ),
            'latest_runs' => $latestRuns,
            'latest_fetch_runs' => $latestFetchRuns,
            'provider_health' => $providerHealth,
            'aeroapi_quota' => (new AeroApiIngestService($this->pdo))->quota()->status(),
            'limits' => ['airlabs_max' => 50, 'opensky_max' => 25],
        ];
    }

    /** @param array<string,bool> $existing @return list<array<string,mixed>> */
    private function providerHealth(array $existing): array
    {
        $definitions = [
            'aena' => [
                'label' => 'Aena oficial',
                'configured' => strlen(trim((string)Env::get('AENA_INGEST_TOKEN', ''))) >= 24,
                'cadence_minutes' => 15,
                'stale_minutes' => 45,
                'request_factor' => 1,
            ],
            'airlabs' => [
                'label' => 'AirLabs',
                'configured' => $this->airLabsKeys() !== [],
                'cadence_minutes' => $this->envMinutes('AIRLABS_CADENCE_MINUTES', 60),
                'stale_minutes' => $this->envMinutes('AIRLABS_STALE_MINUTES', 150),
                'request_factor' => 2,
            ],
            'opensky' => [
                'label' => 'OpenSky ADS-B',
                'configured' => $this->configured('OPENSKY_CLIENT_ID') && $this->configured('OPENSKY_CLIENT_SECRET'),
                'cadence_minutes' => $this->envMinutes('OPENSKY_CADENCE_MINUTES', 5),
                'stale_minutes' => $this->envMinutes('OPENSKY_STALE_MINUTES', 20),
                'request_factor' => 1,
            ],
            'aviationweather' => [
                'label' => 'Meteorología LEZL',
                'configured' => true,
                'cadence_minutes' => $this->envMinutes('WEATHER_CADENCE_MINUTES', 10),
                'stale_minutes' => $this->envMinutes('WEATHER_STALE_MINUTES', 35),
                'request_factor' => 1,
            ],
            'flightstats' => [
                'label' => 'FlightStats Canarias',
                'configured' => true,
                'cadence_minutes' => 5,
                'stale_minutes' => 20,
                'request_factor' => 1,
            ],
            'aeroapi' => [
                'label' => 'FlightAware AeroAPI',
                'configured' => (new AeroApiIngestService($this->pdo))->configured(),
                'cadence_minutes' => $this->envMinutes('AEROAPI_CADENCE_MINUTES', 5),
                'stale_minutes' => $this->envMinutes('AEROAPI_STALE_MINUTES', 20),
                'request_factor' => 1,
            ],
        ];

        $stats = [];
        if (isset($existing['fetch_runs'])) {
            $rows = $this->pdo->query(
                "SELECT provider,
                        COUNT(*) AS attempts_total,
                        SUM(started_at >= CURRENT_DATE()) AS attempts_today,
                        SUM(started_at >= DATE_FORMAT(CURRENT_DATE(), '%Y-%m-01')) AS attempts_month,
                        MAX(CASE WHEN ok=1 THEN finished_at END) AS last_success_at,
                        MAX(CASE WHEN ok=0 THEN finished_at END) AS last_failure_at,
                        UNIX_TIMESTAMP(MAX(CASE WHEN ok=1 THEN finished_at END)) AS last_success_ts,
                        UNIX_TIMESTAMP(MAX(CASE WHEN ok=0 THEN finished_at END)) AS last_failure_ts
                 FROM fetch_runs GROUP BY provider"
            )->fetchAll();
            foreach ($rows as $row) $stats[(string)$row['provider']] = $row;

            $latestRows = $this->pdo->query(
                'SELECT f.provider,f.started_at,f.finished_at,f.ok,f.records_count,f.error_message,
                        UNIX_TIMESTAMP(COALESCE(f.finished_at,f.started_at)) AS last_attempt_ts,
                        GREATEST(0,TIMESTAMPDIFF(MINUTE,COALESCE(f.finished_at,f.started_at),NOW())) AS last_age_minutes
                 FROM fetch_runs f
                 INNER JOIN (SELECT provider,MAX(id) AS id FROM fetch_runs GROUP BY provider) latest ON latest.id=f.id'
            )->fetchAll();
            foreach ($latestRows as $row) {
                $provider = (string)$row['provider'];
                $stats[$provider] = array_merge($stats[$provider] ?? [], [
                    'last_attempt_at' => $row['finished_at'] ?: $row['started_at'],
                    'last_attempt_ts' => (int)$row['last_attempt_ts'],
                    'last_age_minutes' => (int)$row['last_age_minutes'],
                    'last_ok' => (int)$row['ok'],
                    'last_records' => (int)$row['records_count'],
                    'last_error' => $row['error_message'],
                ]);
            }
        }

        $aenaModes = ['live' => null, 'week' => null];
        if (isset($existing['sync_runs'])) {
            $aggregate = $this->pdo->query(
                "SELECT COUNT(*) AS attempts_total,
                        SUM(started_at >= CURRENT_DATE()) AS attempts_today,
                        SUM(started_at >= DATE_FORMAT(CURRENT_DATE(), '%Y-%m-01')) AS attempts_month,
                        MAX(CASE WHEN status IN ('success','partial') THEN finished_at END) AS last_success_at,
                        MAX(CASE WHEN status='failed' THEN finished_at END) AS last_failure_at,
                        UNIX_TIMESTAMP(MAX(CASE WHEN status IN ('success','partial') THEN finished_at END)) AS last_success_ts,
                        UNIX_TIMESTAMP(MAX(CASE WHEN status='failed' THEN finished_at END)) AS last_failure_ts
                 FROM sync_runs WHERE provider='aena'"
            )->fetch() ?: [];
            $rows = $this->pdo->query(
                "SELECT started_at,finished_at,status,records_received,error_message,metadata,
                        UNIX_TIMESTAMP(COALESCE(finished_at,started_at)) AS attempt_ts,
                        GREATEST(0,TIMESTAMPDIFF(MINUTE,COALESCE(finished_at,started_at),NOW())) AS age_minutes
                 FROM sync_runs WHERE provider='aena' ORDER BY id DESC LIMIT 200"
            )->fetchAll();
            foreach ($rows as $row) {
                $metadata = json_decode((string)($row['metadata'] ?? ''), true);
                $collector = strtolower((string)($metadata['collector'] ?? ''));
                $mode = str_contains($collector, 'week') ? 'week' : 'live';
                if ($aenaModes[$mode] !== null) continue;
                $aenaModes[$mode] = [
                    'at' => $this->localDate((int)$row['attempt_ts']),
                    'at_ts' => (int)$row['attempt_ts'],
                    'age_minutes' => (int)$row['age_minutes'],
                    'status' => $row['status'],
                    'records' => (int)$row['records_received'],
                    'error' => $row['error_message'],
                ];
                if ($aenaModes['live'] !== null && $aenaModes['week'] !== null) break;
            }

            // Aena se concilia en sync_runs, no en fetch_runs. Para la salud en
            // directo prevalece la última captura live; un fallo semanal no debe
            // declarar caída la fuente que sigue llegando cada 15 minutos.
            if ($aenaModes['live'] !== null) {
                $live = $aenaModes['live'];
                $stats['aena'] = array_merge($aggregate, [
                    'last_attempt_at' => $live['at'],
                    'last_attempt_ts' => $live['at_ts'],
                    'last_age_minutes' => $live['age_minutes'],
                    'last_ok' => in_array($live['status'], ['success', 'partial'], true) ? 1 : 0,
                    'last_records' => $live['records'],
                    'last_error' => $live['error'],
                ]);
            } else {
                $stats['aena'] = $aggregate;
            }
        }

        $now = time();
        $result = [];
        foreach ($definitions as $provider => $definition) {
            $row = $stats[$provider] ?? [];
            $lastAttemptAt = $row['last_attempt_at'] ?? null;
            $lastTimestamp = !empty($row['last_attempt_ts']) ? (int)$row['last_attempt_ts'] : false;
            $ageMinutes = isset($row['last_age_minutes']) ? max(0, (int)$row['last_age_minutes']) : null;
            $latestOk = isset($row['last_ok']) ? (int)$row['last_ok'] === 1 : null;
            $lastError = trim((string)($row['last_error'] ?? ''));
            $rateLimited = preg_match('/(?:429|limit|quota|cuota|en pausa|reintentar)/i', $lastError) === 1;
            $status = 'unknown';
            if (!$definition['configured']) {
                $status = 'not_configured';
            } elseif ($rateLimited) {
                $status = 'paused';
            } elseif ($latestOk === false) {
                $status = 'error';
            } elseif ($ageMinutes === null) {
                $status = 'unknown';
            } elseif ($ageMinutes > $definition['stale_minutes']) {
                $status = 'stale';
            } else {
                $status = 'healthy';
            }

            $attemptsMonth = (int)($row['attempts_month'] ?? 0);
            $requestEstimate = $attemptsMonth * (int)$definition['request_factor'];
            $quotaNote = match ($provider) {
                'airlabs' => sprintf(
                    '≈%d consultas este mes; %d claves; ≈%d por clave. AirLabs no publica aquí el saldo exacto.',
                    $requestEstimate,
                    count($this->airLabsKeys()),
                    count($this->airLabsKeys()) > 0 ? (int)ceil($requestEstimate / count($this->airLabsKeys())) : 0
                ),
                'opensky' => sprintf('%d intentos locales este mes. El saldo exacto solo llega en la respuesta de OpenSky.', $attemptsMonth),
                'aena' => sprintf('%d capturas recibidas este mes.', $attemptsMonth),
                'aeroapi' => (string)((new AeroApiIngestService($this->pdo))->quota()->status()['message']
                    ?? sprintf('%d consultas registradas este mes.', $attemptsMonth)),
                default => sprintf('%d consultas registradas este mes.', $attemptsMonth),
            };
            $aeroQuota = null;
            if ($provider === 'aeroapi') {
                $aeroQuota = (new AeroApiIngestService($this->pdo))->quota()->status();
                if (!empty($aeroQuota['pace_message'])) {
                    $quotaNote .= ' · ' . $aeroQuota['pace_message'];
                }
            }

            $nextExpectedAt = $lastTimestamp
                ? date('Y-m-d H:i:s', $lastTimestamp + ((int)$definition['cadence_minutes'] * 60))
                : null;

            $item = [
                'provider' => $provider,
                'label' => $definition['label'],
                'configured' => (bool)$definition['configured'],
                'status' => $status,
                'last_attempt_at' => $lastTimestamp ? $this->localDate($lastTimestamp) : $lastAttemptAt,
                'last_success_at' => $this->localDate(isset($row['last_success_ts']) ? (int)$row['last_success_ts'] : null),
                'last_failure_at' => $this->localDate(isset($row['last_failure_ts']) ? (int)$row['last_failure_ts'] : null),
                'last_records' => (int)($row['last_records'] ?? 0),
                'last_error' => $lastError !== '' ? $lastError : null,
                'age_minutes' => $ageMinutes,
                'cadence_minutes' => (int)$definition['cadence_minutes'],
                'next_expected_at' => $nextExpectedAt,
                'attempts_today' => (int)($row['attempts_today'] ?? 0),
                'attempts_month' => $attemptsMonth,
                'estimated_upstream_requests_month' => $requestEstimate,
                'rate_limited' => $rateLimited || !empty($aeroQuota['exhausted']),
                'quota_note' => $quotaNote,
                'quota' => $aeroQuota,
                'pace_warning' => !empty($aeroQuota['pace_warning']),
                'pace_message' => $aeroQuota['pace_message'] ?? null,
                'pace_level' => $aeroQuota['pace']['level'] ?? null,
            ];
            if ($provider === 'aena') $item['modes'] = $aenaModes;
            $result[] = $item;
        }

        return $result;
    }

    private function localDate(?int $timestamp): ?string
    {
        return $timestamp && $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : null;
    }

    private function envMinutes(string $name, int $default): int
    {
        $value = filter_var(Env::get($name, (string)$default), FILTER_VALIDATE_INT);
        return $value === false ? $default : max(1, min(1440, (int)$value));
    }

    /** @return array<string,mixed> */
    public function run(string $action, int $limit = 10): array
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new RuntimeException('Proceso no permitido.');
        }

        return match ($action) {
            'aena' => $this->requestAenaSweep(),
            'airlabs' => $this->recordFetch('airlabs', fn(): array => $this->withLock('airlabs', fn(): array => $this->airLabs($this->clamp($limit, 1, 50)))),
            'airlabs_watched' => $this->recordFetch('airlabs_watched', fn(): array => $this->withLock('airlabs', fn(): array => $this->airLabs($this->clamp($limit, 1, 50), true))),
            'opensky' => $this->recordFetch('opensky', fn(): array => $this->withLock('opensky', fn(): array => $this->openSky($this->clamp($limit, 1, 25)))),
            'weather' => $this->recordFetch('aviationweather', fn(): array => $this->withLock('weather', fn(): array => $this->weather())),
            'flightstats' => $this->recordFetch('flightstats', fn(): array => $this->withLock('flightstats', fn(): array => $this->flightStats($this->clamp($limit, 1, 12)))),
            'aeroapi' => $this->recordFetch('aeroapi', fn(): array => $this->withLock('aeroapi', fn(): array => $this->aeroApi($this->clamp($limit, 1, 12)))),
            'push' => $this->dispatchPush(),
            'all' => $this->runAll($this->clamp($limit, 1, 10)),
        };
    }

    public static function aenaForcePath(): string
    {
        return PROJECT_ROOT . '/storage/cache/aena-force.json';
    }

    public static function aenaForcePending(int $maxAgeSeconds = 1200): bool
    {
        $path = self::aenaForcePath();
        if (!is_file($path)) return false;
        $data = json_decode((string)file_get_contents($path), true);
        $requested = (int)($data['requested_at'] ?? 0);
        return $requested > 0 && (time() - $requested) < $maxAgeSeconds;
    }

    public static function clearAenaForce(): void
    {
        $path = self::aenaForcePath();
        if (is_file($path)) @unlink($path);
    }

    /**
     * Estado de la última captura Aena y si hay una petición urgente pendiente.
     *
     * @return array<string,mixed>
     */
    public function aenaStatus(?int $flightId = null): array
    {
        $last = $this->pdo->query(
            "SELECT id,started_at,finished_at,ok,records_count,error_message
             FROM fetch_runs
             WHERE provider='aena' AND finished_at IS NOT NULL
             ORDER BY finished_at DESC,id DESC LIMIT 1"
        )->fetch();
        $lastOk = $this->pdo->query(
            "SELECT id,started_at,finished_at,records_count
             FROM fetch_runs
             WHERE provider='aena' AND ok=1 AND finished_at IS NOT NULL
             ORDER BY finished_at DESC,id DESC LIMIT 1"
        )->fetch();
        $forced = self::aenaForcePending();
        $finishedAt = is_array($lastOk) ? (string)($lastOk['finished_at'] ?? '') : '';
        $finishedTs = $finishedAt !== '' ? strtotime($finishedAt) : false;
        $ageSeconds = $finishedTs === false ? null : max(0, time() - $finishedTs);
        $out = [
            'ok' => true,
            'forced' => $forced,
            'last_aena_at' => $finishedAt !== '' ? $finishedAt : null,
            'last_aena_unix' => $finishedTs === false ? null : $finishedTs,
            'last_aena_age_seconds' => $ageSeconds,
            'last_aena_records' => is_array($lastOk) ? (int)($lastOk['records_count'] ?? 0) : 0,
            'last_run_ok' => is_array($last) ? ((int)($last['ok'] ?? 0) === 1) : null,
            'last_run_at' => is_array($last) ? ($last['finished_at'] ?? null) : null,
            'last_run_error' => is_array($last) && (int)($last['ok'] ?? 0) !== 1
                ? ($last['error_message'] ?? null) : null,
        ];
        if ($flightId !== null && $flightId > 0) {
            $belt = $this->pdo->prepare(
                "SELECT hall,belt,status,eta,actual_arrival,baggage_state,observed_at
                 FROM observations
                 WHERE flight_id=:id AND source='aena'
                 ORDER BY observed_at DESC,id DESC LIMIT 1"
            );
            $belt->execute(['id' => $flightId]);
            $row = $belt->fetch();
            $out['flight_id'] = $flightId;
            $out['aena_belt'] = is_array($row) && ($row['belt'] ?? '') !== ''
                ? trim((string)(($row['hall'] ?? '') !== '' ? $row['hall'] . '/' : '') . $row['belt'])
                : null;
            $out['aena_status'] = is_array($row) ? ($row['status'] ?? null) : null;
            $out['aena_observed_at'] = is_array($row) ? ($row['observed_at'] ?? null) : null;
            $out['aena_eta'] = is_array($row) ? ($row['actual_arrival'] ?: $row['eta'] ?: null) : null;
            $out['aena_baggage'] = is_array($row) ? ($row['baggage_state'] ?? null) : null;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public function requestAenaSweep(string $by = 'admin'): array
    {
        $path = self::aenaForcePath();
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('No se pudo marcar la captura Aena.');
        }
        $requestedAt = time();
        file_put_contents($path, json_encode([
            'requested_at' => $requestedAt,
            'requested_at_iso' => date('c', $requestedAt),
            'by' => $by,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);

        $before = $this->aenaStatus();

        // JSON Infovuelos en Plesk: directo (cinta) + historial (dosDias=no).
        // El historial ya no aporta programación futura larga; sí vuelos finalizados.
        try {
            $service = new \SevillaMatrix\Sync\AenaInfovuelosSyncService($this->pdo);
            $live = $service->syncLive($by);
            $schedule = null;
            $scheduleError = null;
            try {
                $schedule = $service->syncSchedule($by . '+schedule');
            } catch (Throwable $scheduleThrowable) {
                $scheduleError = substr($scheduleThrowable->getMessage(), 0, 300);
            }
            return array_merge($live, [
                'dispatched' => false,
                'requested_at' => $requestedAt,
                'requested_at_iso' => date('c', $requestedAt),
                'baseline_aena_unix' => $before['last_aena_unix'] ?? null,
                'local_json' => true,
                'schedule' => $schedule,
                'schedule_error' => $scheduleError,
                'status' => $this->aenaStatus(),
                'message' => trim(
                    (string)($live['message'] ?? 'Aena directo OK')
                    . ($schedule
                        ? ' · ' . (string)($schedule['message'] ?? 'programación OK')
                        : ($scheduleError ? ' · programación falló: ' . $scheduleError : ''))
                ),
            ]);
        } catch (Throwable $error) {
            $dispatch = $this->dispatchGithubWorkflow('aena-live.yml');
            if ($dispatch['ok']) {
                return [
                    'ok' => true,
                    'useful' => true,
                    'action' => 'aena',
                    'dispatched' => true,
                    'local_json' => false,
                    'local_error' => substr($error->getMessage(), 0, 300),
                    'requested_at' => $requestedAt,
                    'requested_at_iso' => date('c', $requestedAt),
                    'baseline_aena_unix' => $before['last_aena_unix'] ?? null,
                    'message' => 'JSON Infovuelos falló en Plesk; captura pedida a GitHub Actions. Esperando…',
                ];
            }
            return [
                'ok' => false,
                'useful' => false,
                'action' => 'aena',
                'dispatched' => false,
                'local_json' => false,
                'local_error' => substr($error->getMessage(), 0, 300),
                'requested_at' => $requestedAt,
                'requested_at_iso' => date('c', $requestedAt),
                'baseline_aena_unix' => $before['last_aena_unix'] ?? null,
                'message' => 'No se pudo reconfirmar Aena por JSON ni disparar GitHub: '
                    . substr($error->getMessage(), 0, 200)
                    . ($dispatch['error'] !== '' ? ' · ' . $dispatch['error'] : ''),
            ];
        }
    }

    /** @return array{ok:bool,error:string} */
    private function dispatchGithubWorkflow(string $workflow): array
    {
        $token = trim((string)Env::get('GITHUB_DISPATCH_TOKEN', Env::get('GH_TOKEN', '')));
        $repository = trim((string)Env::get('GITHUB_REPOSITORY', 'guchumu5/sevilla-flight-matrix'));
        $ref = trim((string)Env::get('GITHUB_DISPATCH_REF', 'main'));
        if ($token === '' || !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repository)) {
            return ['ok' => false, 'error' => 'añade GITHUB_DISPATCH_TOKEN (PAT con actions:write) en .env'];
        }
        $curl = curl_init('https://api.github.com/repos/' . $repository . '/actions/workflows/' . rawurlencode($workflow) . '/dispatches');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['ref' => $ref], JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
                'User-Agent: sevilla-flight-matrix',
                'X-GitHub-Api-Version: 2022-11-28',
            ],
        ]);
        $body = (string)curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($status === 204) return ['ok' => true, 'error' => ''];
        $decoded = json_decode($body, true);
        $detail = is_array($decoded) ? (string)($decoded['message'] ?? '') : '';
        return ['ok' => false, 'error' => trim($detail !== '' ? $detail : ($error !== '' ? $error : 'GitHub HTTP ' . $status))];
    }

    /** @return array<string,mixed> */
    private function dispatchPush(): array
    {
        $required = ['push_subscriptions', 'flight_watches', 'push_outbox'];
        $placeholders = implode(',', array_fill(0, count($required), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT table_name FROM information_schema.tables
             WHERE table_schema=DATABASE() AND table_name IN ({$placeholders})"
        );
        $stmt->execute($required);
        $existing = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $missing = array_values(array_diff($required, $existing));
        if ($missing !== []) {
            throw new RuntimeException(
                'Falta la actualización MySQL 20260929_005_push_watch. Tablas pendientes: ' . implode(', ', $missing)
            );
        }
        $result = (new WebPushService($this->pdo))->dispatch(100);
        return [
            'ok' => true,
            'useful' => ((int)$result['sent'] + (int)$result['failed']) > 0,
            'action' => 'push',
            'message' => sprintf(
                'Web Push procesó la cola: %d enviados, %d fallidos y %d pendientes.',
                (int)$result['sent'],
                (int)$result['failed'],
                (int)$result['queued']
            ),
            'result' => $result,
        ];
    }

    /** @return array<string,mixed> */
    private function airLabs(int $limit, bool $watchedOnly = false): array
    {
        $keys = $this->airLabsKeys();
        if ($keys === []) {
            throw new RuntimeException('No hay ninguna clave AirLabs configurada en .env.');
        }

        $prioritySql = $watchedOnly
            ? "AND (
                 f.is_canary=1
                 OR EXISTS (
                   SELECT 1 FROM flight_watches w
                   INNER JOIN push_subscriptions s ON s.id=w.subscription_id
                   WHERE w.flight_id=f.id AND w.enabled=1 AND s.active=1
                 )
               )"
            : '';
        $stmt = $this->pdo->prepare(
            "SELECT f.*,
                    GROUP_CONCAT(DISTINCT fc.flight_code ORDER BY fc.flight_code SEPARATOR ',') AS codeshares
             FROM flights f
             LEFT JOIN flight_codes fc ON fc.flight_id=f.id AND fc.flight_code<>f.physical_flight
             WHERE f.scheduled_arrival BETWEEN DATE_SUB(NOW(), INTERVAL 3 HOUR) AND DATE_ADD(NOW(), INTERVAL 10 HOUR)
             {$prioritySql}
             GROUP BY f.id
             ORDER BY CASE WHEN f.is_canary=1 THEN 0 ELSE 1 END, f.scheduled_arrival
             LIMIT 250"
        );
        $stmt->execute();
        $flights = $stmt->fetchAll();

        if ($flights === []) {
            return ['ok' => true, 'action' => 'airlabs', 'message' => 'No hay vuelos próximos para consultar.', 'requested' => 0, 'received' => 0, 'errors' => []];
        }

        $client = new AirLabsClient($keys, PROJECT_ROOT . '/storage/cache/airlabs-key-slot.txt');
        $scheduleRows = $client->arrivals('SVQ', 50);
        $liveRows = [];
        $liveError = null;
        try {
            $liveRows = $client->liveArrivals('SVQ', 50);
        } catch (Throwable $error) {
            // Los horarios siguen siendo aprovechables si el plan o la cuota no permiten /flights.
            $liveError = 'AirLabs en vivo: ' . $error->getMessage();
        }
        $records = [];
        $errors = $liveError ? [$liveError] : [];
        $matchedRows = [];
        foreach ($flights as $flight) {
            try {
                $codeshares = $flight['codeshares'] ? explode(',', (string)$flight['codeshares']) : [];
                $candidateCodes = array_values(array_unique(array_filter(array_map(
                    static fn(mixed $code): string => strtoupper(trim((string)$code)),
                    array_merge([(string)$flight['physical_flight']], $codeshares)
                ))));

                $scheduleData = $this->matchAirLabsSchedule($flight, $candidateCodes, $scheduleRows);
                $liveData = $this->matchAirLabsLive($flight, $candidateCodes, $liveRows);
                if (!$scheduleData && !$liveData) {
                    continue;
                }
                $data = $scheduleData ?? [];
                foreach (($liveData ?? []) as $field => $value) {
                    if ($value !== null && $value !== '') $data[$field] = $value;
                }
                $lookupCode = (string)($data['_matched_flight_code'] ?? $flight['physical_flight']);
                $rowKey = implode('|', [
                    (string)($data['flight_icao'] ?? $data['flight_iata'] ?? $lookupCode),
                    (string)($data['arr_time'] ?? ''),
                ]);
                if (isset($matchedRows[$rowKey])) continue;
                $matchedRows[$rowKey] = true;
                $destination = strtoupper(trim((string)($data['arr_iata'] ?? 'SVQ')));
                $origin = strtoupper(trim((string)($data['dep_iata'] ?? $flight['origin_iata'])));
                if ($destination !== 'SVQ' || $origin !== strtoupper((string)$flight['origin_iata'])) {
                    $errors[] = $flight['physical_flight'] . ': la respuesta corresponde a otra ruta';
                    continue;
                }
                $responseDate = substr(trim((string)($data['flight_date'] ?? '')), 0, 10);
                if ($responseDate !== '' && $responseDate !== (string)$flight['flight_date']) {
                    $errors[] = $flight['physical_flight'] . ': la respuesta corresponde a otra fecha';
                    continue;
                }

                $record = [
                    'source_key' => implode('|', [$flight['flight_date'], $flight['physical_flight'], $flight['origin_iata'], 'SVQ']),
                    'flight_date' => $flight['flight_date'],
                    'physical_flight' => $flight['physical_flight'],
                    'origin_iata' => $flight['origin_iata'],
                    'origin_name' => $flight['origin_name'],
                    'scheduled_arrival' => $flight['scheduled_arrival'],
                    'codeshares' => $codeshares,
                    'status' => $this->nullable($data['status'] ?? null),
                    'eta' => $this->providerDate($data['arr_estimated'] ?? $data['arr_estimated_utc'] ?? null),
                    'actual_departure' => $this->providerDate($data['dep_actual'] ?? $data['dep_actual_utc'] ?? null),
                    'actual_arrival' => $this->providerDate($data['arr_actual'] ?? $data['arr_actual_utc'] ?? null),
                    // Si ya hay cinta AeroAPI, no ensuciamos con propuesta AirLabs de cinta.
                    'hall' => $this->nullable($data['arr_terminal'] ?? null),
                    'belt' => $this->airlabsBeltIfUseful((int)$flight['id'], $this->nullable($data['arr_baggage'] ?? null)),
                    'gate' => $this->nullable($data['arr_gate'] ?? null),
                    'baggage_state' => null,
                    'occupancy_level' => 'no_verificable',
                    'confidence' => 'provisional',
                    'reason_code' => 'secondary_provider_update',
                    'reason_detail' => 'AirLabs actualizó horario o telemetría. La cinta/sala que indique es propuesta secundaria: la operativa la publica solo Aena.',
                    'raw_data' => [
                        'schedule' => $scheduleData,
                        'live' => $liveData,
                        '_matched_flight_code' => $lookupCode,
                        '_transport' => 'airport_schedule_and_live_batches',
                    ],
                ];
                foreach ([
                    'aircraft_registration' => $data['reg_number'] ?? null,
                    'aircraft_icao24' => $data['hex'] ?? null,
                    'aircraft_type' => $data['aircraft_icao'] ?? null,
                ] as $field => $value) {
                    if ($this->nullable($value) !== null) $record[$field] = $this->nullable($value);
                }
                if ($liveData) {
                    $latitude = $this->numeric($liveData['lat'] ?? null);
                    $longitude = $this->numeric($liveData['lng'] ?? null);
                    $altitude = $this->numeric($liveData['alt'] ?? null);
                    $speedKmh = $this->numeric($liveData['speed'] ?? null);
                    $track = $this->numeric($liveData['dir'] ?? null);
                    if ($latitude !== null && $longitude !== null) {
                        $record['latitude'] = $latitude;
                        $record['longitude'] = $longitude;
                    }
                    if ($altitude !== null) $record['altitude_m'] = $altitude;
                    if ($speedKmh !== null) $record['ground_speed_ms'] = $speedKmh / 3.6;
                    if ($track !== null) $record['track_deg'] = $track;
                }
                $records[] = $record;
            } catch (Throwable $error) {
                $errors[] = $flight['physical_flight'] . ': ' . $error->getMessage();
            }
        }

        $sync = null;
        $push = null;
        if ($records !== []) {
            $sync = (new FlightReconciliationService($this->pdo))->sync($records, [
                'provider' => 'airlabs',
                'mode' => 'delta',
                'observed_at' => date('Y-m-d H:i:s'),
                'complete' => false,
                'metadata' => [
                    'transport' => 'airport_schedule_and_live_batches',
                    'upstream_requests' => 2,
                    'schedule_rows' => count($scheduleRows),
                    'live_rows' => count($liveRows),
                    'candidate_flights' => count($flights),
                    'configured_keys' => count($keys),
                ],
            ]);
            try {
                $push = (new WebPushService($this->pdo))->dispatch(50);
            } catch (Throwable) {
                $push = null;
            }
        }

        return [
            'ok' => true,
            'useful' => $records !== [],
            'action' => 'airlabs',
            'message' => $records !== []
                ? sprintf('AirLabs hizo 2 consultas agrupadas, recibió %d horarios y %d vuelos en vivo, y concilió %d vuelos.', count($scheduleRows), count($liveRows), count($records))
                : sprintf('AirLabs hizo 2 consultas agrupadas y recibió %d horarios y %d vuelos en vivo, sin coincidencias válidas.', count($scheduleRows), count($liveRows)),
            'requested' => 2,
            'schedule_rows' => count($scheduleRows),
            'live_rows' => count($liveRows),
            'candidate_flights' => count($flights),
            'configured_keys' => count($keys),
            'received' => count($records),
            'errors' => $errors,
            'sync' => $sync,
            'push' => $push,
        ];
    }

    /**
     * @param array<string,mixed> $flight
     * @param list<string> $candidateCodes
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>|null
     */
    private function matchAirLabsSchedule(array $flight, array $candidateCodes, array $rows): ?array
    {
        $candidateCodes = array_map('strtoupper', $candidateCodes);
        $best = null;
        $bestDistance = PHP_INT_MAX;
        $scheduledTimestamp = strtotime((string)$flight['scheduled_arrival']) ?: 0;

        foreach ($rows as $row) {
            $destination = strtoupper(trim((string)($row['arr_iata'] ?? '')));
            $origin = strtoupper(trim((string)($row['dep_iata'] ?? '')));
            if ($destination !== 'SVQ' || ($origin !== '' && $origin !== strtoupper((string)$flight['origin_iata']))) continue;

            $rowCodes = array_values(array_unique(array_filter(array_map(
                static fn(mixed $value): string => strtoupper(trim((string)$value)),
                [
                    $row['flight_icao'] ?? null,
                    $row['flight_iata'] ?? null,
                    $row['cs_flight_icao'] ?? null,
                    $row['cs_flight_iata'] ?? null,
                ]
            ))));
            $matches = array_values(array_intersect($candidateCodes, $rowCodes));
            if ($matches === []) continue;

            $arrivalValue = (string)($row['arr_time'] ?? $row['arr_estimated'] ?? '');
            $arrivalDate = substr(trim($arrivalValue), 0, 10);
            if ($arrivalDate !== '' && $arrivalDate !== (string)$flight['flight_date']) continue;
            $arrivalTimestamp = strtotime($arrivalValue) ?: $scheduledTimestamp;
            $distance = abs($arrivalTimestamp - $scheduledTimestamp);
            if ($distance >= $bestDistance) continue;

            $bestDistance = $distance;
            $best = $row;
            $best['_matched_flight_code'] = $matches[0];
        }
        return $best;
    }

    /**
     * @param array<string,mixed> $flight
     * @param list<string> $candidateCodes
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>|null
     */
    private function matchAirLabsLive(array $flight, array $candidateCodes, array $rows): ?array
    {
        $candidateCodes = array_map(static fn(string $code): string => str_replace(' ', '', strtoupper($code)), $candidateCodes);
        $best = null;
        $bestUpdated = -1;
        foreach ($rows as $row) {
            $destination = strtoupper(trim((string)($row['arr_iata'] ?? '')));
            $origin = strtoupper(trim((string)($row['dep_iata'] ?? '')));
            if ($destination !== 'SVQ' || ($origin !== '' && $origin !== strtoupper((string)$flight['origin_iata']))) continue;

            $rowCodes = array_values(array_unique(array_filter(array_map(
                static fn(mixed $value): string => str_replace(' ', '', strtoupper(trim((string)$value))),
                [$row['flight_icao'] ?? null, $row['flight_iata'] ?? null]
            ))));
            $matches = array_values(array_intersect($candidateCodes, $rowCodes));
            if ($matches === []) continue;

            $updated = (int)($row['updated'] ?? 0);
            if ($best !== null && $updated < $bestUpdated) continue;
            $best = $row;
            $best['_matched_flight_code'] = $matches[0];
            $bestUpdated = $updated;
        }
        return $best;
    }

    /** @return array<string,mixed> */
    private function openSky(int $limit): array
    {
        $clientId = trim((string)Env::get('OPENSKY_CLIENT_ID', ''));
        $secret = trim((string)Env::get('OPENSKY_CLIENT_SECRET', ''));
        if ($clientId === '' || $secret === '') {
            throw new RuntimeException('Faltan OPENSKY_CLIENT_ID u OPENSKY_CLIENT_SECRET en .env.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT f.id, f.physical_flight, f.origin_iata, f.origin_name, f.flight_date, f.scheduled_arrival, f.aircraft_icao24, f.is_canary,
                    EXISTS (
                      SELECT 1 FROM flight_watches w
                      INNER JOIN push_subscriptions s ON s.id=w.subscription_id
                      WHERE w.flight_id=f.id AND w.enabled=1 AND s.active=1
                    ) AS watched
             FROM flights f
             WHERE f.scheduled_arrival BETWEEN DATE_SUB(NOW(), INTERVAL 3 HOUR) AND DATE_ADD(NOW(), INTERVAL 8 HOUR)
               AND f.aircraft_icao24 IS NOT NULL AND f.aircraft_icao24<>\'\'
             ORDER BY watched DESC, f.is_canary DESC, ABS(TIMESTAMPDIFF(MINUTE, NOW(), f.scheduled_arrival)) LIMIT :limit'
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        $flights = [];
        foreach ($rows as $flight) {
            $icao24 = strtolower(trim((string)$flight['aircraft_icao24']));
            if ($icao24 === '' || isset($flights[$icao24])) continue;
            $flights[$icao24] = $flight;
        }
        if ($flights === []) {
            return [
                'ok' => true,
                'action' => 'opensky',
                'message' => 'No hay matrículas próximas para consultar.',
                'requested' => 0,
                'updated' => 0,
                'errors' => [],
            ];
        }

        $client = new OpenSkyClient($clientId, $secret, PROJECT_ROOT . '/storage/cache/opensky-token.json');
        $batch = $client->states(array_keys($flights));
        $states = $batch['states'];
        $records = [];
        $errors = [];
        foreach ($flights as $icao24 => $flight) {
            $state = $states[$icao24] ?? null;
            if (!$state || trim((string)$flight['origin_iata']) === '') continue;
            $records[] = [
                'source_key' => implode('|', [
                    (string)$flight['flight_date'],
                    (string)$flight['physical_flight'],
                    (string)$flight['origin_iata'],
                    'SVQ',
                ]),
                'flight_date' => $flight['flight_date'],
                'physical_flight' => $flight['physical_flight'],
                'origin_iata' => $flight['origin_iata'],
                'origin_name' => $flight['origin_name'],
                'scheduled_arrival' => $flight['scheduled_arrival'],
                'status' => $state['on_ground'] ? 'En tierra' : 'En vuelo',
                'latitude' => $state['latitude'],
                'longitude' => $state['longitude'],
                'altitude_m' => $state['altitude_m'],
                'ground_speed_ms' => $state['ground_speed_ms'],
                'track_deg' => $state['track_deg'],
                'vertical_rate_ms' => $state['vertical_rate_ms'],
                'raw_data' => $state['raw'] ?? $state,
                'confidence' => 'provisional',
            ];
        }

        $updated = 0;
        $sync = null;
        if ($records !== []) {
            try {
                $sync = (new FlightReconciliationService($this->pdo))->sync($records, [
                    'provider' => 'opensky',
                    'mode' => 'delta',
                    'observed_at' => date('Y-m-d H:i:s'),
                    'complete' => false,
                ]);
                $updated = (int)($sync['observations_created'] ?? count($records));
            } catch (Throwable $error) {
                $errors[] = $error->getMessage();
            }
        }

        $push = null;
        if ($updated > 0 || $records !== []) {
            try {
                $push = (new WebPushService($this->pdo))->dispatch(50);
            } catch (Throwable) {
                $push = null;
            }
        }

        return [
            'ok' => true,
            'action' => 'opensky',
            'message' => sprintf('OpenSky hizo 1 consulta agrupada para %d matrículas y guardó %d posiciones.', count($flights), $updated),
            'requested' => count($flights),
            'upstream_requests' => 1,
            'updated' => $updated,
            'rate_limit' => $batch['rate_limit'],
            'errors' => $errors,
            'sync' => $sync,
            'push' => $push,
        ];
    }

    /** @return array<string,mixed> */
    private function flightStats(int $limit): array
    {
        $service = new FlightStatsIngestService($this->pdo);
        $result = $service->captureDue($limit, true);
        $received = (int)($result['saved'] ?? 0) + (int)($result['unchanged'] ?? 0);
        $errors = is_array($result['errors'] ?? null) ? $result['errors'] : [];
        return [
            'ok' => true,
            'action' => 'flightstats',
            'useful' => (int)($result['saved'] ?? 0) > 0,
            'message' => empty($result['configured'])
                ? (string)($result['message'] ?? 'FlightStats pendiente de actualización MySQL.')
                : sprintf(
                    'FlightStats leyó %d vuelos Canarias/vigilados (%d nuevos, %d iguales).',
                    $received,
                    (int)($result['saved'] ?? 0),
                    (int)($result['unchanged'] ?? 0)
                ),
            'requested' => (int)($result['requested'] ?? 0),
            'received' => $received,
            'saved' => (int)($result['saved'] ?? 0),
            'unchanged' => (int)($result['unchanged'] ?? 0),
            'errors' => $errors,
            'push' => $result['push'] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    private function aeroApi(int $limit): array
    {
        $service = new AeroApiIngestService($this->pdo);
        $result = $service->captureDue($limit, true);
        $received = (int)($result['saved'] ?? 0) + (int)($result['unchanged'] ?? 0);
        $errors = is_array($result['errors'] ?? null) ? $result['errors'] : [];
        $configured = !empty($result['configured']);
        $quota = is_array($result['quota'] ?? null) ? $result['quota'] : $service->quota()->status();
        $message = (string)($result['message'] ?? '');
        if ($message === '' && $configured) {
            $message = sprintf(
                'AeroAPI leyó %d vuelos prioritarios (%d nuevos, %d iguales)%s. Cuota %d/%d result sets (Europe/Madrid).',
                $received,
                (int)($result['saved'] ?? 0),
                (int)($result['unchanged'] ?? 0),
                !empty($result['aena_forced']) ? '; cinta divergente → Aena forzada' : '',
                (int)($quota['used'] ?? 0),
                (int)($quota['limit'] ?? AeroApiQuotaService::DEFAULT_MONTHLY_LIMIT)
            );
        } elseif ($message === '') {
            $message = 'AeroAPI no configurada: define FLIGHTAWARE_API_KEY en .env.';
        }
        return [
            'ok' => true,
            'action' => 'aeroapi',
            'configured' => $configured,
            'useful' => (int)($result['saved'] ?? 0) > 0,
            'message' => $message,
            'requested' => (int)($result['requested'] ?? 0),
            'received' => $received,
            'saved' => (int)($result['saved'] ?? 0),
            'unchanged' => (int)($result['unchanged'] ?? 0),
            'errors' => $errors,
            'aena_forced' => !empty($result['aena_forced']),
            'aena' => $result['aena'] ?? null,
            'stopped_for_quota' => !empty($result['stopped_for_quota']),
            'quota' => $quota,
            'push' => $result['push'] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    private function weather(): array
    {
        $data = (new AviationWeatherClient())->metar('LEZL');
        if (!$data) {
            return ['ok' => true, 'action' => 'weather', 'message' => 'AviationWeather no publicó un METAR nuevo.', 'updated' => false];
        }
        $observed = !empty($data['obsTime']) ? date('Y-m-d H:i:s', (int)$data['obsTime']) : date('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "INSERT IGNORE INTO weather_observations
             (station,observed_at,wind_direction,wind_speed_kt,gust_kt,raw_metar,raw_data)
             VALUES ('LEZL',:observed,:direction,:speed,:gust,:metar,:raw_data)"
        );
        $stmt->execute([
            'observed' => $observed,
            'direction' => $data['wdir'] ?? null,
            'speed' => $data['wspd'] ?? null,
            'gust' => $data['wgst'] ?? null,
            'metar' => $data['rawOb'] ?? null,
            'raw_data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $inserted = $stmt->rowCount() > 0;

        return [
            'ok' => true,
            'action' => 'weather',
            'message' => $inserted ? 'METAR LEZL guardado correctamente.' : 'El METAR LEZL ya estaba guardado.',
            'updated' => $inserted,
            'observed_at' => $observed,
            'wind' => ['direction' => $data['wdir'] ?? null, 'speed_kt' => $data['wspd'] ?? null, 'gust_kt' => $data['wgst'] ?? null],
        ];
    }

    /** @return array<string,mixed> */
    private function runAll(int $limit): array
    {
        $results = [];
        foreach (['weather', 'airlabs', 'opensky'] as $action) {
            try {
                $results[$action] = $this->run($action, $limit);
            } catch (Throwable $error) {
                $results[$action] = ['ok' => false, 'error' => $error->getMessage()];
            }
        }
        $ok = count(array_filter($results, static fn(array $result): bool => ($result['ok'] ?? false) === true));
        $useful = count(array_filter($results, static fn(array $result): bool => (bool)($result['useful'] ?? $result['updated'] ?? false)));
        return [
            'ok' => $ok > 0,
            'action' => 'all',
            'message' => "Se ejecutaron {$ok} de 3 procesos; {$useful} aportaron datos nuevos o utilizables.",
            'results' => $results,
        ];
    }

    /** @template T @param callable():T $callback @return T */
    private function withLock(string $name, callable $callback): mixed
    {
        $lock = 'sevilla_matrix_web_' . $name;
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
        $stmt->execute(['lock_name' => $lock]);
        if ((int)$stmt->fetchColumn() !== 1) {
            throw new RuntimeException('Este proceso ya se está ejecutando. Espera a que termine.');
        }
        try {
            return $callback();
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lock]);
        }
    }

    /** @template T of array<string,mixed> @param callable():T $callback @return T */
    private function recordFetch(string $provider, callable $callback): array
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO fetch_runs (provider,started_at,ok,records_count) VALUES (:provider,NOW(),0,0)'
        );
        $insert->execute(['provider' => $provider]);
        $runId = (int)$this->pdo->lastInsertId();
        try {
            $result = $callback();
            $count = (int)($result['received'] ?? $result['updated'] ?? 0);
            $diagnostic = null;
            if ($count === 0 && !empty($result['errors']) && is_array($result['errors'])) {
                $diagnostic = substr(implode(' | ', array_map('strval', $result['errors'])), 0, 1000);
            }
            $finish = $this->pdo->prepare(
                'UPDATE fetch_runs SET finished_at=NOW(),ok=1,records_count=:records_count,error_message=:error_message WHERE id=:id'
            );
            $finish->execute(['records_count' => $count, 'error_message' => $diagnostic, 'id' => $runId]);
            return $result + ['fetch_run_id' => $runId];
        } catch (Throwable $error) {
            $message = substr($error->getMessage(), 0, 1000);
            if ($provider === 'opensky' && preg_match('/(?:HTTP 429|en pausa|reintentar)/i', $message) === 1) {
                $finish = $this->pdo->prepare(
                    'UPDATE fetch_runs SET finished_at=NOW(),ok=1,records_count=0,error_message=:error_message WHERE id=:id'
                );
                $finish->execute(['error_message' => $message, 'id' => $runId]);
                return [
                    'ok' => true,
                    'action' => 'opensky',
                    'paused' => true,
                    'message' => $message,
                    'requested' => 0,
                    'updated' => 0,
                    'fetch_run_id' => $runId,
                ];
            }
            $finish = $this->pdo->prepare(
                'UPDATE fetch_runs SET finished_at=NOW(),ok=0,error_message=:error_message WHERE id=:id'
            );
            $finish->execute(['error_message' => $message, 'id' => $runId]);
            throw $error;
        }
    }

    /** Omite cinta AirLabs si AeroAPI ya publicó una para ese vuelo. */
    private function airlabsBeltIfUseful(int $flightId, ?string $belt): ?string
    {
        if ($belt === null || $flightId < 1) return $belt;
        try {
            $stmt = $this->pdo->prepare(
                "SELECT 1 FROM observations
                 WHERE flight_id=:id AND source='aeroapi'
                   AND belt IS NOT NULL AND belt<>''
                   AND observed_at>=DATE_SUB(NOW(),INTERVAL 12 HOUR)
                 LIMIT 1"
            );
            $stmt->execute(['id' => $flightId]);
            if ($stmt->fetchColumn()) return null;
        } catch (Throwable) {
        }
        return $belt;
    }

    /** @return list<string> */
    private function airLabsKeys(): array
    {
        $combined = trim((string)Env::get('AIRLABS_API_KEYS', ''));
        $keys = $combined === ''
            ? []
            : (preg_split('/[,;\r\n]+/', $combined) ?: []);
        foreach (['AIRLABS_API_KEY_1', 'AIRLABS_API_KEY_2', 'AIRLABS_API_KEY_3', 'AIRLABS_API_KEY'] as $name) {
            $value = trim((string)Env::get($name, ''));
            if ($value !== '') $keys[] = $value;
        }
        return array_values(array_unique(array_filter(array_map(
            static fn(mixed $key): string => trim((string)$key),
            $keys
        ))));
    }

    private function configured(string $key): bool
    {
        return trim((string)Env::get($key, '')) !== '';
    }

    private function clamp(int $value, int $minimum, int $maximum): int
    {
        return max($minimum, min($maximum, $value));
    }

    private function nullable(mixed $value): ?string
    {
        $value = trim((string)($value ?? ''));
        return $value === '' ? null : $value;
    }

    private function numeric(mixed $value): ?float
    {
        if ($value === null || $value === '' || !is_numeric($value)) return null;
        $number = (float)$value;
        return is_finite($number) ? $number : null;
    }

    private function providerDate(mixed $value): ?string
    {
        $value = $this->nullable($value);
        if ($value === null) return null;
        $timestamp = strtotime($value);
        return $timestamp === false ? null : date('Y-m-d H:i:s', $timestamp);
    }
}
