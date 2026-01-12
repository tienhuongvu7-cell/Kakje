<?php
/**
 * SMM BUFF API - SIMPLE EDITION
 * Created by CUONGDEVGPT
 * Load từ file trong thư mục, buff đơn giản, xoá key = 0
 */

// ============================================
// CẤU HÌNH
// ============================================
class Config {
    const LOCAL_FILE = 'apireaction.txt';
    const SMM_API_URL = 'https://smm-center.com/api/v2';
    const SERVICE_ID = 29117;
    const QUANTITY_PER_ORDER = 100;
}

// ============================================
// FILE MANAGER
// ============================================
class FileManager {
    private $filePath;
    
    public function __construct() {
        $this->filePath = Config::LOCAL_FILE;
        $this->ensureFile();
    }
    
    private function ensureFile() {
        if (!file_exists($this->filePath)) {
            file_put_contents($this->filePath, "");
        }
    }
    
    public function loadKeys() {
        if (!file_exists($this->filePath)) {
            return ['keys' => [], 'total' => 0];
        }
        
        $content = file_get_contents($this->filePath);
        if (empty($content)) {
            return ['keys' => [], 'total' => 0];
        }
        
        $lines = explode("\n", trim($content));
        $keys = [];
        
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) continue;
            
            $parts = explode('|', $line);
            $apiKey = trim($parts[0]);
            
            if (empty($apiKey)) continue;
            
            $qty = isset($parts[1]) ? intval($parts[1]) : 0;
            
            $keys[] = [
                'key' => $apiKey,
                'qty' => $qty
            ];
        }
        
        return [
            'keys' => $keys,
            'total' => count($keys)
        ];
    }
    
    public function saveKeys($keys) {
        $lines = [];
        foreach ($keys as $key) {
            if ($key['qty'] > 0) {
                $lines[] = $key['key'] . '|' . $key['qty'];
            }
        }
        
        return file_put_contents($this->filePath, implode("\n", $lines)) !== false;
    }
    
    public function checkAllKeys() {
        $data = $this->loadKeys();
        $results = [];
        
        foreach ($data['keys'] as $key) {
            $balance = $this->checkBalance($key['key']);
            $results[] = [
                'key' => substr($key['key'], 0, 10) . '...',
                'qty_in_file' => $key['qty'],
                'balance' => $balance !== null ? '$' . $balance : 'Lỗi check'
            ];
        }
        
        return $results;
    }
    
    private function checkBalance($apiKey) {
        $post = ['key' => $apiKey, 'action' => 'balance'];
        
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => Config::SMM_API_URL,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($post),
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false
        ]);
        
        $result = curl_exec($ch);
        curl_close($ch);
        
        if ($result) {
            $data = json_decode($result, true);
            return $data['balance'] ?? null;
        }
        
        return null;
    }
}

// ============================================
// BUFF ENGINE
// ============================================
class BuffEngine {
    private $fileMgr;
    
    public function __construct() {
        $this->fileMgr = new FileManager();
    }
    
    public function processBuff($url, $requestQty) {
        // Load keys
        $keyData = $this->fileMgr->loadKeys();
        $keys = $keyData['keys'];
        
        if (empty($keys)) {
            return [
                'success' => false,
                'error' => 'KHÔNG CÓ API KEY TRONG FILE'
            ];
        }
        
        $buffered = 0;
        $usedKeys = [];
        $orders = [];
        
        foreach ($keys as &$key) {
            if ($buffered >= $requestQty) break;
            if ($key['qty'] <= 0) continue;
            
            $canUse = min($key['qty'], $requestQty - $buffered);
            
            // Chia thành các order 100
            while ($canUse > 0) {
                $orderQty = min($canUse, Config::QUANTITY_PER_ORDER);
                
                $result = $this->placeOrder($key['key'], $url, $orderQty);
                
                if ($result['success']) {
                    $buffered += $orderQty;
                    $key['qty'] -= $orderQty;
                    
                    $usedKeys[$key['key']] = ($usedKeys[$key['key']] ?? 0) + $orderQty;
                    $orders[] = [
                        'order_id' => $result['order_id'],
                        'key' => substr($key['key'], 0, 10) . '...',
                        'qty' => $orderQty
                    ];
                }
                
                $canUse -= $orderQty;
                
                if ($buffered >= $requestQty) break;
            }
        }
        
        // Save updated keys
        $this->fileMgr->saveKeys($keys);
        
        // Tính remaining
        $remaining = 0;
        foreach ($keys as $key) {
            $remaining += $key['qty'];
        }
        
        if ($buffered > 0) {
            return [
                'success' => true,
                'buffered' => $buffered,
                'remaining' => $remaining,
                'url' => $url,
                'orders' => $orders,
                'used_keys_count' => count($usedKeys)
            ];
        } else {
            return [
                'success' => false,
                'error' => 'KHÔNG BUFF ĐƯỢC, KIỂM TRA API KEY HOẶC SỐ LƯỢNG',
                'remaining' => $remaining
            ];
        }
    }
    
    private function placeOrder($apiKey, $url, $qty) {
        $post = [
            'key' => $apiKey,
            'action' => 'add',
            'service' => Config::SERVICE_ID,
            'link' => $url,
            'quantity' => $qty
        ];
        
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => Config::SMM_API_URL,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($post),
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT => 'Mozilla/5.0'
        ]);
        
        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode == 200 && $result) {
            $data = json_decode($result, true);
            if (isset($data['order'])) {
                return [
                    'success' => true,
                    'order_id' => $data['order']
                ];
            }
        }
        
        return ['success' => false];
    }
}

// ============================================
// API HANDLER
// ============================================
class ApiHandler {
    public function handle() {
        // Set headers
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
        
        // Get params
        $url = $_GET['url'] ?? '';
        $qty = isset($_GET['soluong']) ? intval($_GET['soluong']) : 0;
        $check = isset($_GET['anhlamgimadeemkhoc']) ? true : false;
        
        // Special check command
        if ($check) {
            $fileMgr = new FileManager();
            $results = $fileMgr->checkAllKeys();
            
            echo json_encode([
                'success' => true,
                'command' => 'check_all_keys',
                'results' => $results,
                'total_keys' => count($results)
            ], JSON_PRETTY_PRINT);
            exit;
        }
        
        // Validate
        if (empty($url)) {
            echo json_encode([
                'success' => false,
                'error' => 'THIẾU LINK'
            ], JSON_PRETTY_PRINT);
            exit;
        }
        
        if ($qty <= 0) {
            echo json_encode([
                'success' => false,
                'error' => 'SỐ LƯỢNG PHẢI > 0'
            ], JSON_PRETTY_PRINT);
            exit;
        }
        
        // Process buff
        $engine = new BuffEngine();
        $result = $engine->processBuff($url, $qty);
        
        // Format response
        if ($result['success']) {
            $response = [
                'success' => true,
                'message' => 'BUFF DONE !',
                'data' => [
                    'url' => $result['url'],
                    'buffered' => $result['buffered'],
                    'remaining' => $result['remaining'],
                    'orders' => $result['orders'],
                    'used_keys' => $result['used_keys_count']
                ]
            ];
        } else {
            $response = [
                'success' => false,
                'error' => $result['error'],
                'remaining' => $result['remaining'] ?? 0
            ];
        }
        
        echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }
}

// ============================================
// EXECUTE
// ============================================

// Tắt lỗi để tránh 500
error_reporting(0);
ini_set('display_errors', 0);

// Xử lý
try {
    $handler = new ApiHandler();
    $handler->handle();
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => 'SYSTEM_ERROR',
        'message' => 'Lỗi hệ thống'
    ], JSON_PRETTY_PRINT);
}

// ============================================
// END OF CODE
// ============================================
#Wormgpt Cường Dev Don't Delete for copyright|
?>