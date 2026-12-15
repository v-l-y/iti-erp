<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiConfig.php';

/**
 * SIDH/DET API Client for automated portal status synchronization.
 * 
 * This client pulls admission status from the State/DET portal and updates
 * local records. It does NOT push data to the portal - that remains a manual
 * process per regulatory requirements.
 * 
 * Configuration via .env:
 *   SIDH_API_ENABLED=true
 *   SIDH_API_BASE_URL=https://api.det.bihar.gov.in
 *   SIDH_API_CLIENT_ID=xxx
 *   SIDH_API_CLIENT_SECRET=xxx
 *   SIDH_API_INSTITUTE_CODE=xxx
 *   SIDH_API_USERNAME=xxx
 *   SIDH_API_PASSWORD=xxx
 */
final class SidhApiClient
{
    private static ?self $instance = null;
    private bool $enabled = false;
    private array $config = [];
    private ?string $accessToken = null;
    private int $tokenExpiry = 0;

    private function __construct()
    {
        $this->config = [
            'enabled' => ApiConfig::get('SIDH_API_ENABLED', 'false') === 'true',
            'base_url' => rtrim(ApiConfig::get('SIDH_API_BASE_URL', ''), '/'),
            'client_id' => ApiConfig::get('SIDH_API_CLIENT_ID'),
            'client_secret' => ApiConfig::get('SIDH_API_CLIENT_SECRET'),
            'institute_code' => ApiConfig::get('SIDH_API_INSTITUTE_CODE'),
            'username' => ApiConfig::get('SIDH_API_USERNAME'),
            'password' => ApiConfig::get('SIDH_API_PASSWORD'),
        ];
        $this->enabled = $this->config['enabled'] 
            && $this->config['base_url'] !== ''
            && $this->config['client_id'] !== null
            && $this->config['client_secret'] !== null;
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * Get OAuth2 access token (client credentials flow).
     */
    private function getAccessToken(): ?string
    {
        if ($this->accessToken !== null && time() < $this->tokenExpiry - 60) {
            return $this->accessToken;
        }

        if (!$this->enabled) {
            return null;
        }

        $data = [
            'grant_type' => 'client_credentials',
            'client_id' => $this->config['client_id'],
            'client_secret' => $this->config['client_secret'],
            'scope' => 'admission.read',
        ];

        $response = $this->httpPost('/oauth/token', $data, false);
        if (!$response || !isset($response['access_token'])) {
            error_log('SIDH API: Failed to obtain access token');
            return null;
        }

        $this->accessToken = $response['access_token'];
        $this->tokenExpiry = time() + ($response['expires_in'] ?? 3600);
        return $this->accessToken;
    }

    /**
     * Make HTTP request to SIDH API.
     */
    private function httpRequest(string $method, string $endpoint, array $data = [], bool $authenticated = true): ?array
    {
        if (!$this->enabled) {
            return null;
        }

        $url = $this->config['base_url'] . $endpoint;
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'X-Institute-Code: ' . $this->config['institute_code'],
        ];

        if ($authenticated) {
            $token = $this->getAccessToken();
            if ($token === null) {
                error_log('SIDH API: No access token available');
                return null;
            }
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        if ($method !== 'GET' && $data) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            error_log('SIDH API cURL error: ' . $error);
            return null;
        }

        $decoded = json_decode($response, true);
        if ($httpCode >= 400) {
            $detail = '';
            if (is_array($decoded)) {
                foreach (['code', 'error', 'message'] as $key) {
                    if (isset($decoded[$key]) && is_string($decoded[$key]) && $decoded[$key] !== '') {
                        $detail = $decoded[$key];
                        break;
                    }
                }
            }
            $detail = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $detail) ?? '';
            if (strlen($detail) > 200) {
                $detail = substr($detail, 0, 200) . '...';
            }
            error_log("SIDH API error {$httpCode}" . ($detail !== '' ? ': ' . $detail : ''));
            return null;
        }

        return $decoded;
    }

    private function httpPost(string $url, array $data, bool $authenticated = true): ?array
    {
        return $this->httpRequest('POST', $url, $data, $authenticated);
    }

    private function httpGet(string $endpoint, array $query = []): ?array
    {
        $url = $endpoint;
        if ($query) {
            $url .= '?' . http_build_query($query);
        }
        return $this->httpRequest('GET', $url, [], true);
    }

    /**
     * Pull admission statuses from SIDH/DET portal for this institute.
     * Expected response format (to be confirmed with DGT/State):
     * {
     *   "admissions": [
     *     {
     *       "srn": "SRN123456",
     *       "portal_status": "DET_UPLOADED|SIDH_VERIFIED|SENT_BACK",
     *       "return_stage": "DET|SIDH (required when portal_status is SENT_BACK)",
     *       "portal_reference": "DET-REF-001",
     *       "prn": "PRN1234567890",
     *       "updated_at": "2026-01-15T10:30:00Z"
     *     },
     *     ...
     *   ]
     * }
     */
    public function pullAdmissionStatuses(): ?array
    {
        if (!$this->enabled) {
            return null;
        }

        $endpoint = '/api/v1/institute/admissions/status';
        $query = [
            'institute_code' => $this->config['institute_code'],
            'limit' => 500,  // Max per page
        ];

        $response = $this->httpGet($endpoint, $query);
        if (!$response || !isset($response['admissions'])) {
            error_log('SIDH API: Unexpected response format');
            return null;
        }

        return $response['admissions'];
    }

    /**
     * Pull a single admission status by SRN.
     */
    public function pullAdmissionStatusBySrn(string $srn): ?array
    {
        if (!$this->enabled) {
            return null;
        }

        $endpoint = '/api/v1/admission/status';
        $query = [
            'srn' => $srn,
            'institute_code' => $this->config['institute_code'],
        ];

        return $this->httpGet($endpoint, $query);
    }

    /**
     * Test API connectivity and authentication.
     */
    public function testConnection(): array
    {
        if (!$this->enabled) {
            return ['success' => false, 'message' => 'SIDH API not configured'];
        }

        $token = $this->getAccessToken();
        if ($token === null) {
            return ['success' => false, 'message' => 'Failed to obtain access token'];
        }

        // Try a simple endpoint
        $endpoint = '/api/v1/institute/info';
        $query = ['institute_code' => $this->config['institute_code']];
        $response = $this->httpGet($endpoint, $query);

        if ($response === null) {
            return ['success' => false, 'message' => 'API request failed'];
        }

        return ['success' => true, 'message' => 'Connection successful', 'data' => $response];
    }
}
