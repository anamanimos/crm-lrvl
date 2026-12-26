<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WaGateway
{
    protected $gatewayUrl;
    protected $username;
    protected $password;
    protected $deviceId;
    protected $apiVersion;

    public function __construct()
    {
        $this->reloadSettings();
    }

    public function reloadSettings()
    {
        $this->gatewayUrl = rtrim(Setting::get('gowa_api_url', Setting::get('gateway_url', 'http://localhost:3000')), '/');
        $this->username = Setting::get('gowa_username', '');
        $this->password = Setting::get('gowa_password', '');
        $this->deviceId = Setting::get('gowa_device_id', 'crm-session');
        $version = strtolower(trim((string) Setting::get('gowa_api_version', 'v9')));
        $this->apiVersion = ($version === 'v10') ? 'v10' : 'v9';
    }

    public function getApiVersion(): string
    {
        return $this->apiVersion;
    }

    public function isV10(): bool
    {
        return $this->apiVersion === 'v10';
    }

    /**
     * Defensive parser for list endpoints (compatible with v9 flat array & v10 pagination)
     */
    public function extractListItems(array $responseBody): array
    {
        $rawResults = $responseBody['results'] ?? $responseBody['data'] ?? $responseBody['labels'] ?? [];
        if (isset($rawResults['data']) && is_array($rawResults['data'])) {
            return $rawResults['data'];
        }
        if (isset($rawResults['items']) && is_array($rawResults['items'])) {
            return $rawResults['items'];
        }
        if (isset($rawResults['labels']) && is_array($rawResults['labels'])) {
            return $rawResults['labels'];
        }
        if (is_array($rawResults) && array_is_list($rawResults)) {
            return $rawResults;
        }
        return [];
    }

    public function getLoginQr($deviceId = null)
    {
        $id = $deviceId ?: $this->deviceId;
        $endpoint = $this->isV10() ? '/devices/' . $id . '/login' : '/app/login';
        $response = $this->getClient($id)->get($this->gatewayUrl . $endpoint);
        $res = $this->handleResponse($response);

        if ($res['success'] && isset($res['data']['results']) && is_array($res['data']['results'])) {
            $base = rtrim($this->gatewayUrl, '/');
            foreach (['qr_link', 'qr'] as $key) {
                if (!empty($res['data']['results'][$key]) && is_string($res['data']['results'][$key])) {
                    $val = $res['data']['results'][$key];
                    if (preg_match('#^https?://[^/]+(/.*)$#i', $val, $m)) {
                        $res['data']['results'][$key] = $base . $m[1];
                    }
                }
            }
        }

        return $res;
    }

    public function getLoginPairingCode($phone, $deviceId = null)
    {
        $id = $deviceId ?: $this->deviceId;
        $endpoint = $this->isV10() ? '/devices/' . $id . '/login/code' : '/app/login-with-code';
        return $this->postWithDevice($id, $endpoint, ['phone' => $this->formatPhone($phone)]);
    }

    public function reconnectDevice($deviceId = null)
    {
        $id = $deviceId ?: $this->deviceId;
        return $this->postWithDevice($id, '/devices/' . $id . '/reconnect', []);
    }

    /**
     * Check whether a device identifier looks like a real WhatsApp JID/phone (contains digits)
     * rather than a slot placeholder like "crm-session".
     */
    public function isUsableJid($value): bool
    {
        return !empty($value) && preg_match('/\d/', (string) $value) === 1;
    }

    /**
     * Detect the connected WhatsApp JID/phone directly from GOWA API for the configured deviceId.
     */
    public function resolveConnectedJid($deviceId = null): ?string
    {
        $id = $deviceId ?: $this->deviceId;

        try {
            $statusRes = $this->handleResponse($this->getClient($id)->get($this->gatewayUrl . '/devices/' . $id . '/status'));
            if ($statusRes['success'] && isset($statusRes['data'])) {
                $results = $statusRes['data']['results'] ?? ($statusRes['data']['data']['results'] ?? ($statusRes['data']['data'] ?? []));
                if (is_array($results)) {
                    foreach (['jid', 'device_jid', 'phone', 'user', 'device_id'] as $key) {
                        if (!empty($results[$key]) && $this->isUsableJid($results[$key])) {
                            return (string) $results[$key];
                        }
                    }
                }
            }

            // Fallback: inspect GET /devices list and match by device id/name
            $devicesRes = $this->getDevices();
            if ($devicesRes['success'] && isset($devicesRes['data'])) {
                $items = $this->extractListItems($devicesRes['data']);
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $itemId = $item['id'] ?? $item['device_id'] ?? $item['name'] ?? null;
                    if ($itemId === $id || count($items) === 1) {
                        foreach (['jid', 'device_jid', 'device', 'phone', 'phone_number'] as $key) {
                            if (!empty($item[$key]) && $this->isUsableJid($item[$key])) {
                                return (string) $item[$key];
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed resolving connected GOWA JID: ' . $e->getMessage());
        }

        return null;
    }

    protected function getClient($targetDeviceId = null)
    {
        $device = $targetDeviceId ?: $this->deviceId;
        $client = Http::withHeaders([
            'X-Device-Id' => $device,
            'Accept' => 'application/json',
        ]);

        if (!empty($this->username)) {
            $client->withBasicAuth($this->username, $this->password);
        }

        return $client;
    }

    public function getDevices()
    {
        $client = Http::withHeaders([
            'Accept' => 'application/json',
        ]);

        if (!empty($this->username)) {
            $client->withBasicAuth($this->username, $this->password);
        }

        $response = $client->get($this->gatewayUrl . '/devices');
        return $this->handleResponse($response);
    }

    public function sendMessageFromDevice($deviceId, $to, $message, $replyMessageId = null)
    {
        $data = [
            'phone' => $this->prepareJid($to),
            'message' => $message
        ];

        if ($replyMessageId) {
            $data['reply_message_id'] = $replyMessageId;
        }

        return $this->postWithDevice($deviceId, '/send/message', $data);
    }

    public function sendMessage($to, $message, $replyMessageId = null)
    {
        $data = [
            'phone' => $this->prepareJid($to),
            'message' => $message
        ];

        if ($replyMessageId) {
            $data['reply_message_id'] = $replyMessageId;
        }

        return $this->post('/send/message', $data);
    }

    public function updateMessage($to, $messageId, $message)
    {
        $data = [
            'phone' => $this->prepareJid($to),
            'message' => $message
        ];

        return $this->post('/message/' . urlencode($messageId) . '/update', $data);
    }

    public function sendImage($to, $filePath, $caption = '', $replyMessageId = null)
    {
        $client = $this->getClient();
        
        $data = [
            'phone' => $this->prepareJid($to),
            'caption' => $caption
        ];

        if ($replyMessageId) {
            $data['reply_message_id'] = $replyMessageId;
        }

        $response = $client->attach('image', file_get_contents($filePath), basename($filePath))
            ->post($this->gatewayUrl . '/send/image', $data);

        return $this->handleResponse($response);
    }

    public function sendDocument($to, $filePath, $filename, $caption = '', $replyMessageId = null)
    {
        $client = $this->getClient();
        
        $data = [
            'phone' => $this->prepareJid($to),
            'filename' => $filename,
            'caption' => $caption
        ];

        if ($replyMessageId) {
            $data['reply_message_id'] = $replyMessageId;
        }

        $response = $client->attach('document', file_get_contents($filePath), $filename)
            ->post($this->gatewayUrl . '/send/document', $data);

        return $this->handleResponse($response);
    }

    public function sendImageUrl($to, $imageUrl, $caption = '')
    {
        return $this->post('/send/image', [
            'phone' => $this->prepareJid($to),
            'image_url' => $imageUrl,
            'caption' => $caption
        ]);
    }

    public function sendDocumentUrl($to, $documentUrl, $filename, $caption = '')
    {
        return $this->post('/send/document', [
            'phone' => $this->prepareJid($to),
            'document_url' => $documentUrl,
            'filename' => $filename,
            'caption' => $caption
        ]);
    }

    public function getMessages($to, $limit = 50, $offset = 0)
    {
        return $this->get('/chat/' . $this->prepareJid($to) . '/messages', [
            'limit' => $limit,
            'offset' => $offset
        ]);
    }

    public function getChats($limit = 25, $offset = 0)
    {
        return $this->get('/chats', [
            'limit' => $limit,
            'offset' => $offset
        ]);
    }

    public function checkUser($phone)
    {
        return $this->get('/user/check', [
            'phone' => $this->prepareJid($phone)
        ]);
    }

    public function getProfilePicture($phone, $isCommunity = false, $isPreview = false)
    {
        return $this->get('/user/avatar', [
            'phone' => $this->prepareJid($phone),
            'is_preview' => $isPreview ? 'true' : 'false',
            'is_community' => $isCommunity ? 'true' : 'false'
        ]);
    }

    public function getGroupInfo($phone)
    {
        return $this->get('/group/info', [
            'group_id' => $this->prepareJid($phone)
        ]);
    }

    public function getLabels($params = [])
    {
        $res = $this->get('/labels', $params);
        if (!($res['success'] ?? false) && $this->isV10()) {
            $res = $this->get('/devices/' . $this->deviceId . '/labels', $params);
        }
        return $res;
    }

    /**
     * Fetch all labels from GOWA API and sync into local labels table.
     * Removes stale/local-only labels that no longer exist on WhatsApp.
     */
    public function syncLabelsToDb(): array
    {
        $res = $this->getLabels(['limit' => 100]);
        if (!($res['success'] ?? false)) {
            return [
                'success' => false,
                'message' => $res['data']['message'] ?? $res['error'] ?? 'Gagal mengambil daftar label dari WhatsApp API.',
            ];
        }

        $items = $this->extractListItems($res['data'] ?? []);
        $syncedWaIds = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $waLabelId = $item['id'] ?? $item['label_id'] ?? $item['wa_label_id'] ?? null;
            if (!$waLabelId) {
                continue;
            }

            $waLabelId = (string) $waLabelId;
            $syncedWaIds[] = $waLabelId;

            $name = $item['name'] ?? $item['label_name'] ?? $item['title'] ?? ('Label #' . $waLabelId);
            $color = \App\Models\Label::colorFromIndex($item['color'] ?? $item['color_index'] ?? null);
            $orderIndex = (int) ($item['order_index'] ?? $item['order'] ?? 0);
            $predefinedId = isset($item['predefined_id']) ? (string) $item['predefined_id'] : null;

            \App\Models\Label::updateOrCreate(
                ['wa_label_id' => $waLabelId],
                [
                    'name' => $name,
                    'color' => $color,
                    'is_active' => (bool) ($item['is_active'] ?? true),
                    'order_index' => $orderIndex,
                    'predefined_id' => $predefinedId,
                ]
            );
        }

        // Purge stale/local-only labels that are no longer on WhatsApp Business
        $staleQuery = \App\Models\Label::where(function ($q) use ($syncedWaIds) {
            $q->whereNull('wa_label_id');
            if (!empty($syncedWaIds)) {
                $q->orWhereNotIn('wa_label_id', $syncedWaIds);
            }
        });

        $staleLabels = $staleQuery->get();
        foreach ($staleLabels as $stale) {
            $stale->customers()->detach();
            $stale->delete();
        }

        return [
            'success' => true,
            'synced' => count($syncedWaIds),
            'purged' => $staleLabels->count(),
        ];
    }

    public function setChatLabel($phone, $waLabelId, $labeled = true)
    {
        return $this->post('/chat/' . $this->prepareJid($phone) . '/label', [
            'label_id' => (string) $waLabelId,
            'labeled' => (bool) $labeled,
        ]);
    }

    protected function get($endpoint, $params = [])
    {
        $response = $this->getClient()->get($this->gatewayUrl . $endpoint, $params);
        return $this->handleResponse($response);
    }

    protected function post($endpoint, $data = [])
    {
        $response = $this->getClient()->post($this->gatewayUrl . $endpoint, $data);
        return $this->handleResponse($response);
    }

    protected function postWithDevice($deviceId, $endpoint, $data = [])
    {
        $response = $this->getClient($deviceId)->post($this->gatewayUrl . $endpoint, $data);
        return $this->handleResponse($response);
    }

    protected function handleResponse($response)
    {
        if ($response->successful()) {
            return [
                'success' => true,
                'data' => $response->json(),
                'http_code' => $response->status()
            ];
        }

        Log::error('WA Gateway Error: ' . $response->body());
        return [
            'success' => false,
            'error' => $response->reason(),
            'data' => $response->json(),
            'http_code' => $response->status()
        ];
    }

    private function prepareJid($to)
    {
        if (strpos($to, '@') !== false) {
            return explode(':', $to)[0];
        }
        return $this->formatPhone($to) . '@s.whatsapp.net';
    }

    private function formatPhone($phone)
    {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        if (substr($phone, 0, 1) === '0') {
            $phone = '62' . substr($phone, 1);
        }
        if (substr($phone, 0, 2) !== '62') {
            $phone = '62' . $phone;
        }
        return $phone;
    }
}
