<?php

declare(strict_types=1);

final class SensorRegisterHandler
{
    /**
     * Handle POST /api/v1/sensors/register.
     */
    public static function handle(): void
    {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || trim($rawBody) === '') {
            self::sendJson(400, [
                'success' => false,
                'error' => 'Request body is required.',
            ]);
            return;
        }

        $payload = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
            self::sendJson(400, [
                'success' => false,
                'error' => 'Invalid JSON payload.',
            ]);
            return;
        }

        $deviceId = $payload['deviceId'] ?? null;
        $validationError = self::validateDeviceId($deviceId);
        if ($validationError !== null) {
            self::sendJson(400, [
                'success' => false,
                'error' => $validationError,
            ]);
            return;
        }
        $deviceId = (string) $deviceId;

        $sensorVersion = self::optionalString($payload['sensorVersion'] ?? null);
        $firmwareVersion = self::optionalString($payload['firmwareVersion'] ?? null);
        $hardwareModel = self::optionalString($payload['hardwareModel'] ?? null);
        $metadata = isset($payload['metadata']) && is_array($payload['metadata']) ? $payload['metadata'] : [];

        $rawToken = bin2hex(random_bytes(16));
        $tokenHash = hash('sha256', $rawToken);
        $requestId = self::generateUuidV4();
        $clientIp = self::resolveClientIp();

        $db = null;
        $autoNo = null;

        try {
            $db = Database::connect();
            $db->beginTransaction();

            $autoNo = self::nextAutoNoIfEnabled($db);

            $requesterMetadata = [
                'ip' => $clientIp,
                'sensorVersion' => $sensorVersion,
                'firmwareVersion' => $firmwareVersion,
                'hardwareModel' => $hardwareModel,
                'autoNo' => $autoNo,
                'metadata' => empty($metadata) ? new stdClass() : $metadata,
            ];
            $requesterMetadataJson = json_encode($requesterMetadata, JSON_UNESCAPED_SLASHES);
            if ($requesterMetadataJson === false) {
                $requesterMetadataJson = '{}';
            }

            $deviceMetadataJson = empty($metadata)
                ? '{}'
                : (json_encode($metadata, JSON_UNESCAPED_SLASHES) ?: '{}');

            $insertReq = $db->prepare(
                'INSERT INTO fv_device_registration_requests
                    (id, device_id, status, submitted_at, reviewed_at, requester_metadata, pending_device_key)
                 VALUES
                    (?, ?, ?, NOW(), NOW(), ?, NULL)'
            );
            $insertReq->execute([
                $requestId,
                $deviceId,
                'AUTO_APPROVED',
                $requesterMetadataJson,
            ]);

            $checkStmt = $db->prepare('SELECT id FROM fv_registered_devices WHERE device_id = ? LIMIT 1');
            $checkStmt->execute([$deviceId]);
            $existing = $checkStmt->fetch();

            if ($existing !== false) {
                $updateStmt = $db->prepare(
                    'UPDATE fv_registered_devices
                     SET status = ?,
                         token_hash = ?,
                         sensor_version = ?,
                         firmware_version = ?,
                         hardware_model = ?,
                         metadata = ?,
                         last_seen_at = NOW()
                     WHERE device_id = ?'
                );
                $updateStmt->execute([
                    'ACTIVE',
                    $tokenHash,
                    $sensorVersion,
                    $firmwareVersion,
                    $hardwareModel,
                    $deviceMetadataJson,
                    $deviceId,
                ]);
            } else {
                $deviceRowId = self::generateUuidV4();
                $insertDev = $db->prepare(
                    'INSERT INTO fv_registered_devices
                        (id, device_id, status, registered_at, token_hash, sensor_version, firmware_version, hardware_model, metadata, last_seen_at)
                     VALUES
                        (?, ?, ?, NOW(), ?, ?, ?, ?, ?, NOW())'
                );
                $insertDev->execute([
                    $deviceRowId,
                    $deviceId,
                    'ACTIVE',
                    $tokenHash,
                    $sensorVersion,
                    $firmwareVersion,
                    $hardwareModel,
                    $deviceMetadataJson,
                ]);
            }

            if ($db->inTransaction()) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }

            error_log('Sensor registration failed: ' . $e->getMessage());
            self::sendJson(500, [
                'success' => false,
                'error' => 'Failed to register sensor.',
            ]);
            return;
        }

        $response = [
            'status' => 'AUTO_APPROVED',
            'deviceId' => $deviceId,
            'token' => $rawToken,
            'requestId' => $requestId,
            'DateTime' => date('Y-m-d\TH:i'),
            'message' => 'Sensor automatically approved! Store your Bearer token securely.',
        ];

        if ($autoNo !== null) {
            $response['AutoNo'] = $autoNo;
        }

        self::sendJson(201, $response);
    }

    private static function validateDeviceId(mixed $deviceId): ?string
    {
        if (!is_string($deviceId) || $deviceId === '') {
            return 'deviceId is required and must be a non-empty string.';
        }

        if (strlen($deviceId) > 128) {
            return 'deviceId must not exceed 128 characters.';
        }

        if (preg_match('/^[A-Za-z0-9_.:-]+$/', $deviceId) !== 1) {
            return 'deviceId may only contain alphanumeric characters, hyphens, underscores, colons, and dots.';
        }

        return null;
    }

    private static function optionalString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    /**
     * Atomically read and increment sensor_seq_next when sensor_seq_enabled = '1'.
     */
    private static function nextAutoNoIfEnabled(PDO $db): ?string
    {
        $stmt = $db->prepare(
            "SELECT setting_key, setting_value
             FROM fv_platform_settings
             WHERE setting_key IN ('sensor_seq_enabled', 'sensor_seq_next')
             FOR UPDATE"
        );
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $settings = [];
        foreach ($rows as $row) {
            if (isset($row['setting_key'])) {
                $settings[(string) $row['setting_key']] = (string) ($row['setting_value'] ?? '');
            }
        }

        if (($settings['sensor_seq_enabled'] ?? '0') !== '1') {
            return null;
        }

        $currentRaw = $settings['sensor_seq_next'] ?? '1';
        if ($currentRaw === '' || !ctype_digit($currentRaw)) {
            $currentRaw = '1';
        }

        $nextInt = (int) $currentRaw + 1;
        $nextStr = (string) $nextInt;
        if (strlen($currentRaw) > 1 && str_starts_with($currentRaw, '0')) {
            $nextStr = str_pad($nextStr, strlen($currentRaw), '0', STR_PAD_LEFT);
        }

        if (array_key_exists('sensor_seq_next', $settings)) {
            $upd = $db->prepare("UPDATE fv_platform_settings SET setting_value = ? WHERE setting_key = 'sensor_seq_next'");
            $upd->execute([$nextStr]);
        } else {
            $ins = $db->prepare("INSERT INTO fv_platform_settings (setting_key, setting_value) VALUES ('sensor_seq_next', ?)");
            $ins->execute([$nextStr]);
        }

        return $currentRaw;
    }

    private static function resolveClientIp(): string
    {
        $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if (is_string($forwarded) && $forwarded !== '') {
            $parts = explode(',', $forwarded);
            $first = trim($parts[0]);
            if ($first !== '') {
                return $first;
            }
        }

        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    private static function generateUuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    private static function sendJson(int $statusCode, array $payload): void
    {
        http_response_code($statusCode);
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    }
}
