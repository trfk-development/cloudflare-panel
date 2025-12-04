<?php
/**
 * Упрощенные массовые операции Cloudflare
 */

// Подавляем вывод ошибок и предупреждений для чистого JSON ответа
error_reporting(0);
ini_set('display_errors', 0);

require_once 'config.php';
require_once 'functions.php';

// Проверяем авторизацию
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$userId = $_SESSION['user_id'];

// Получаем группы для фильтров
$groupStmt = $pdo->prepare("SELECT * FROM groups WHERE user_id = ?");
$groupStmt->execute([$userId]);
$groups = $groupStmt->fetchAll();

// Получаем домены пользователя
$stmt = $pdo->prepare("
    SELECT ca.id, ca.domain, ca.zone_id, ca.dns_ip, ca.ssl_mode, ca.always_use_https, 
           ca.min_tls_version, ca.domain_status, ca.group_id, g.name as group_name, cc.email
    FROM cloudflare_accounts ca
    JOIN cloudflare_credentials cc ON ca.account_id = cc.id
    LEFT JOIN groups g ON ca.group_id = g.id
    WHERE ca.user_id = ?
    ORDER BY ca.domain ASC
");
$stmt->execute([$userId]);
$domains = $stmt->fetchAll();

// Обработка массовых операций
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    // Подавляем любые дополнительные ошибки для POST запросов
    error_reporting(0);
    ini_set('display_errors', 0);
    
    header('Content-Type: application/json');
    
    $selectedDomains = $_POST['domain_ids'] ?? [];
    if (empty($selectedDomains)) {
        echo json_encode(['success' => false, 'error' => 'Не выбраны домены']);
        exit;
    }
    
    // Декодируем JSON если нужно
    if (is_string($selectedDomains)) {
        $selectedDomains = json_decode($selectedDomains, true);
    }
    
    $results = [];
    $success = 0;
    $errors = 0;
    
    foreach ($selectedDomains as $domainId) {
        try {
            $result = performOperation($_POST['action'], $domainId, $_POST);
            $results[] = $result;
            if ($result['success']) {
                $success++;
            } else {
                $errors++;
            }
        } catch (Exception $e) {
            $results[] = ['success' => false, 'error' => $e->getMessage(), 'domain_id' => $domainId];
            $errors++;
        }
        
        // Задержка между операциями
        usleep(500000); // 0.5 секунды
    }
    
    echo json_encode([
        'success' => true,
        'processed' => count($selectedDomains),
        'success_count' => $success,
        'error_count' => $errors,
        'results' => $results
    ]);
    exit;
}

function performOperation($action, $domainId, $params) {
    global $pdo, $userId;
    
    // Получаем информацию о домене
    $stmt = $pdo->prepare("
        SELECT ca.*, cc.email, cc.api_key
        FROM cloudflare_accounts ca
        JOIN cloudflare_credentials cc ON ca.account_id = cc.id
        WHERE ca.id = ? AND ca.user_id = ?
    ");
    $stmt->execute([$domainId, $userId]);
    $domain = $stmt->fetch();
    
    if (!$domain) {
        return ['success' => false, 'error' => 'Домен не найден', 'domain_id' => $domainId];
    }
    
    // ДОБАВЛЕНО: Логирование параметров для отладки
    logAction($pdo, $userId, "Mass Operation Request", "Action: $action, Domain: {$domain['domain']}, Params: " . json_encode($params));
    
    switch ($action) {
        case 'change_ip':
            return changeIP($domain, $params['new_ip'] ?? '');
            
        case 'change_ssl_mode':
            return changeSSLMode($domain, $params['ssl_mode'] ?? '');
            
        case 'change_https':
            return changeHTTPS($domain, $params['always_use_https'] ?? '');
            
        case 'change_tls':
            return changeTLS($domain, $params['min_tls_version'] ?? '');
            
        case 'clear_cache':
            return clearCache($domain);
            
        case 'create_page_rule':
            return createPageRule($domain, $params['rule_type'] ?? '', $params);
            
        case 'setup_page_rules':
            return configureCaching($domain);
            
        case 'bot_fight_mode':
            return setBotFightMode($domain, $params['enable'] ?? false);
            
        case 'ai_labyrinth':
            return setAILabyrinth($domain, $params['enable'] ?? false);
            
        case 'delete_domain':
            return deleteDomainFromMass($domain);
            
        default:
            return ['success' => false, 'error' => 'Неизвестная операция', 'domain_id' => $domainId];
    }
}

function changeIP($domain, $newIP) {
    global $pdo, $userId;
    
    if (!$domain['zone_id']) {
        return ['success' => false, 'error' => 'Zone ID не найден', 'domain_id' => $domain['id']];
    }
    
    // Валидация IP адреса
    if (empty($newIP) || !filter_var($newIP, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return ['success' => false, 'error' => "Некорректный IPv4 адрес: '$newIP'", 'domain_id' => $domain['id']];
    }
    
    try {
        // Получаем прокси для API запроса
        $proxies = getProxies($pdo, $userId);
        
        logAction($pdo, $userId, "Mass IP Change Attempt", "Domain: {$domain['domain']}, New IP: '$newIP'");
        
        // Получаем ВСЕ A-записи для домена (включая поддомены)
        $dnsResponse = cloudflareApiRequest(
            $pdo,
            $domain['email'],
            $domain['api_key'],
            "zones/{$domain['zone_id']}/dns_records?type=A&per_page=100",
            'GET',
            [],
            $proxies,
            $userId
        );
        
        if (!$dnsResponse || empty($dnsResponse->result)) {
            logAction($pdo, $userId, "Mass IP Change Failed", "Domain: {$domain['domain']}, Error: A-записи не найдены");
            return ['success' => false, 'error' => 'A-записи не найдены', 'domain_id' => $domain['id'], 'domain' => $domain['domain']];
        }
        
        $totalRecords = count($dnsResponse->result);
        $updatedCount = 0;
        $skippedCount = 0;
        $errorCount = 0;
        $recordNames = [];
        
        // Обновляем ВСЕ A-записи на новый IP (включая поддомены: www, mail, api, и т.д.)
        foreach ($dnsResponse->result as $record) {
            if ($record->type === 'A') {
                // Записи с тем же IP пропускаем
                if ($record->content === $newIP) {
                    $skippedCount++;
                    continue;
                }
                
                $updateResult = cloudflareApiRequest(
                    $pdo,
                    $domain['email'],
                    $domain['api_key'],
                    "zones/{$domain['zone_id']}/dns_records/{$record->id}",
                    'PATCH',
                    [
                        'content' => $newIP,
                        'name' => $record->name,
                        'type' => 'A',
                        'ttl' => $record->ttl ?? 1,
                        'proxied' => $record->proxied ?? false
                    ],
                    $proxies,
                    $userId
                );
                
                if ($updateResult && isset($updateResult->success) && $updateResult->success) {
                    $updatedCount++;
                    $recordNames[] = $record->name;
                } else {
                    $errorCount++;
                    logAction($pdo, $userId, "Mass IP Change Record Failed", "Domain: {$domain['domain']}, Record: {$record->name}, Error: API returned false");
                }
            }
        }
        
        if ($updatedCount > 0 || $skippedCount > 0) {
            // Обновляем IP в базе данных
            $stmt = $pdo->prepare("UPDATE cloudflare_accounts SET dns_ip = ? WHERE id = ?");
            $stmt->execute([$newIP, $domain['id']]);
            
            // Формируем детальное сообщение
            $message = "{$domain['domain']}: IP → {$newIP}";
            $details = [];
            if ($updatedCount > 0) $details[] = "обновлено: {$updatedCount}";
            if ($skippedCount > 0) $details[] = "уже имели этот IP: {$skippedCount}";
            if ($errorCount > 0) $details[] = "ошибок: {$errorCount}";
            if (!empty($details)) {
                $message .= " (" . implode(", ", $details) . ")";
            }
            
            // Логируем успешную операцию
            logAction($pdo, $userId, "Mass IP Change Success", "Domain: {$domain['domain']}, New IP: $newIP, Total A-records: $totalRecords, Updated: $updatedCount, Skipped: $skippedCount, Errors: $errorCount, Records: " . implode(", ", $recordNames));
            
            return [
                'success' => true,
                'message' => $message,
                'domain_id' => $domain['id'],
                'domain' => $domain['domain'],
                'new_ip' => $newIP,
                'total_records' => $totalRecords,
                'records_updated' => $updatedCount,
                'records_skipped' => $skippedCount,
                'errors' => $errorCount,
                'updated_names' => $recordNames
            ];
        } else if ($errorCount > 0) {
            logAction($pdo, $userId, "Mass IP Change Failed", "Domain: {$domain['domain']}, Error: Все $errorCount попыток обновления завершились с ошибкой");
            return ['success' => false, 'error' => "Не удалось обновить ни одну из $totalRecords DNS записей", 'domain_id' => $domain['id'], 'domain' => $domain['domain']];
        } else {
            // Все записи уже имеют этот IP
            return [
                'success' => true,
                'message' => "{$domain['domain']}: все {$totalRecords} A-записей уже имеют IP {$newIP}",
                'domain_id' => $domain['id'],
                'domain' => $domain['domain'],
                'new_ip' => $newIP,
                'already_set' => true
            ];
        }
        
    } catch (Exception $e) {
        logAction($pdo, $userId, "Mass IP Change Exception", "Domain: {$domain['domain']}, Error: " . $e->getMessage());
        return ['success' => false, 'error' => 'Ошибка API: ' . $e->getMessage(), 'domain_id' => $domain['id'], 'domain' => $domain['domain']];
    }
}

function changeSSLMode($domain, $sslMode) {
    global $pdo, $userId;
    
    if (!$domain['zone_id']) {
        return ['success' => false, 'error' => 'Zone ID не найден', 'domain_id' => $domain['id']];
    }
    
    try {
        $proxies = getProxies($pdo, $userId);
        
        // ИСПРАВЛЕНО: Валидация SSL режима
        $validSslModes = ['off', 'flexible', 'full', 'strict'];
        if (!in_array($sslMode, $validSslModes)) {
            return ['success' => false, 'error' => "Недопустимый SSL режим: $sslMode", 'domain_id' => $domain['id']];
        }
        
        logAction($pdo, $userId, "Mass SSL Mode Change Attempt", "Domain: {$domain['domain']}, SSL Mode: '$sslMode'");
        
        // Обновляем SSL режим через Cloudflare API
        $result = cloudflareApiRequest(
            $pdo,
            $domain['email'],
            $domain['api_key'],
            "zones/{$domain['zone_id']}/settings/ssl",
            'PATCH',
            ['value' => $sslMode],
            $proxies,
            $userId
        );
        
        if ($result && isset($result->success) && $result->success) {
            // Обновляем в базе данных
            $stmt = $pdo->prepare("UPDATE cloudflare_accounts SET ssl_mode = ? WHERE id = ?");
            $stmt->execute([$sslMode, $domain['id']]);
            
            logAction($pdo, $userId, "Mass SSL Mode Change Success", "Domain: {$domain['domain']}, New SSL Mode: $sslMode");
            
            return [
                'success' => true,
                'message' => "SSL режим изменен на $sslMode",
                'domain_id' => $domain['id'],
                'ssl_mode' => $sslMode
            ];
        } else {
            $errorMsg = 'Не удалось изменить SSL режим через API';
            if (isset($result->errors) && is_array($result->errors)) {
                $errors = array_map(function($err) { return $err->message ?? 'Unknown error'; }, $result->errors);
                $errorMsg .= ': ' . implode(', ', $errors);
            }
            
            logAction($pdo, $userId, "Mass SSL Mode Change Failed", "Domain: {$domain['domain']}, Error: $errorMsg");
            return ['success' => false, 'error' => $errorMsg, 'domain_id' => $domain['id']];
        }
        
    } catch (Exception $e) {
        logAction($pdo, $userId, "Mass SSL Mode Change Exception", "Domain: {$domain['domain']}, Error: " . $e->getMessage());
        return ['success' => false, 'error' => 'Ошибка API: ' . $e->getMessage(), 'domain_id' => $domain['id']];
    }
}

function changeHTTPS($domain, $alwaysUseHttps) {
    global $pdo, $userId;
    
    if (!$domain['zone_id']) {
        return ['success' => false, 'error' => 'Zone ID не найден', 'domain_id' => $domain['id']];
    }
    
    try {
        $proxies = getProxies($pdo, $userId);
        
        // ИСПРАВЛЕНО: Правильная обработка строковых значений
        // Преобразуем строковые значения в boolean, а затем в формат API
        $alwaysUseHttpsBool = ($alwaysUseHttps === '1' || $alwaysUseHttps === 1 || $alwaysUseHttps === true);
        $value = $alwaysUseHttpsBool ? 'on' : 'off';
        
        logAction($pdo, $userId, "Mass HTTPS Change Attempt", "Domain: {$domain['domain']}, Input: '$alwaysUseHttps', Bool: " . ($alwaysUseHttpsBool ? 'true' : 'false') . ", API Value: '$value'");
        
        // Обновляем Always Use HTTPS через Cloudflare API
        $result = cloudflareApiRequest(
            $pdo,
            $domain['email'],
            $domain['api_key'],
            "zones/{$domain['zone_id']}/settings/always_use_https",
            'PATCH',
            ['value' => $value],
            $proxies,
            $userId
        );
        
        if ($result && isset($result->success) && $result->success) {
            // Обновляем в базе данных с правильным boolean значением
            $stmt = $pdo->prepare("UPDATE cloudflare_accounts SET always_use_https = ? WHERE id = ?");
            $stmt->execute([$alwaysUseHttpsBool ? 1 : 0, $domain['id']]);
            
            logAction($pdo, $userId, "Mass HTTPS Change Success", "Domain: {$domain['domain']}, Always Use HTTPS: $value");
            
            return [
                'success' => true,
                'message' => "Always Use HTTPS " . ($alwaysUseHttpsBool ? 'включен' : 'выключен'),
                'domain_id' => $domain['id'],
                'always_use_https' => $alwaysUseHttpsBool
            ];
        } else {
            $errorMsg = 'Не удалось изменить настройку HTTPS через API';
            if (isset($result->errors) && is_array($result->errors)) {
                $errors = array_map(function($err) { return $err->message ?? 'Unknown error'; }, $result->errors);
                $errorMsg .= ': ' . implode(', ', $errors);
            }
            
            logAction($pdo, $userId, "Mass HTTPS Change Failed", "Domain: {$domain['domain']}, Error: $errorMsg");
            return ['success' => false, 'error' => $errorMsg, 'domain_id' => $domain['id']];
        }
        
    } catch (Exception $e) {
        logAction($pdo, $userId, "Mass HTTPS Change Exception", "Domain: {$domain['domain']}, Error: " . $e->getMessage());
        return ['success' => false, 'error' => 'Ошибка API: ' . $e->getMessage(), 'domain_id' => $domain['id']];
    }
}

function changeTLS($domain, $minTlsVersion) {
    global $pdo, $userId;
    
    if (!$domain['zone_id']) {
        return ['success' => false, 'error' => 'Zone ID не найден', 'domain_id' => $domain['id']];
    }
    
    try {
        $proxies = getProxies($pdo, $userId);
        
        // ИСПРАВЛЕНО: Валидация TLS версии
        $validTlsVersions = ['1.0', '1.1', '1.2', '1.3'];
        if (!in_array($minTlsVersion, $validTlsVersions)) {
            return ['success' => false, 'error' => "Недопустимая версия TLS: $minTlsVersion", 'domain_id' => $domain['id']];
        }
        
        logAction($pdo, $userId, "Mass TLS Change Attempt", "Domain: {$domain['domain']}, TLS Version: '$minTlsVersion'");
        
        // Обновляем минимальную версию TLS через Cloudflare API
        $result = cloudflareApiRequest(
            $pdo,
            $domain['email'],
            $domain['api_key'],
            "zones/{$domain['zone_id']}/settings/min_tls_version",
            'PATCH',
            ['value' => $minTlsVersion],
            $proxies,
            $userId
        );
        
        if ($result && isset($result->success) && $result->success) {
            // Обновляем в базе данных
            $stmt = $pdo->prepare("UPDATE cloudflare_accounts SET min_tls_version = ? WHERE id = ?");
            $stmt->execute([$minTlsVersion, $domain['id']]);
            
            logAction($pdo, $userId, "Mass TLS Change Success", "Domain: {$domain['domain']}, Min TLS Version: $minTlsVersion");
            
            return [
                'success' => true,
                'message' => "Минимальная версия TLS изменена на $minTlsVersion",
                'domain_id' => $domain['id'],
                'min_tls_version' => $minTlsVersion
            ];
        } else {
            $errorMsg = 'Не удалось изменить версию TLS через API';
            if (isset($result->errors) && is_array($result->errors)) {
                $errors = array_map(function($err) { return $err->message ?? 'Unknown error'; }, $result->errors);
                $errorMsg .= ': ' . implode(', ', $errors);
            }
            
            logAction($pdo, $userId, "Mass TLS Change Failed", "Domain: {$domain['domain']}, Error: $errorMsg");
            return ['success' => false, 'error' => $errorMsg, 'domain_id' => $domain['id']];
        }
        
    } catch (Exception $e) {
        logAction($pdo, $userId, "Mass TLS Change Exception", "Domain: {$domain['domain']}, Error: " . $e->getMessage());
        return ['success' => false, 'error' => 'Ошибка API: ' . $e->getMessage(), 'domain_id' => $domain['id']];
    }
}

function clearCache($domain) {
    global $pdo, $userId;
    
    if (!$domain['zone_id']) {
        return ['success' => false, 'error' => 'Zone ID не найден', 'domain_id' => $domain['id']];
    }
    
    try {
        $proxies = getProxies($pdo, $userId);
        
        logAction($pdo, $userId, "Mass Cache Clear Attempt", "Domain: {$domain['domain']}");
        
        // Очищаем весь кеш
        $result = cloudflareApiRequestDetailed(
            $pdo,
            $domain['email'],
            $domain['api_key'],
            "zones/{$domain['zone_id']}/purge_cache",
            'POST',
            ['purge_everything' => true],
            $proxies,
            $userId
        );
        
        if ($result && $result['success']) {
            logAction($pdo, $userId, "Mass Cache Clear Success", "Domain: {$domain['domain']}");
            return [
                'success' => true,
                'message' => "{$domain['domain']}: Кеш очищен",
                'domain_id' => $domain['id'],
                'domain' => $domain['domain']
            ];
        } else {
            $errorMsg = 'Не удалось очистить кеш';
            if (!empty($result['api_errors'])) {
                $errors = array_map(function($err) { return $err['message'] ?? 'Unknown error'; }, $result['api_errors']);
                $errorMsg .= ': ' . implode(', ', $errors);
            }
            logAction($pdo, $userId, "Mass Cache Clear Failed", "Domain: {$domain['domain']}, Error: $errorMsg");
            return ['success' => false, 'error' => $errorMsg, 'domain_id' => $domain['id']];
        }
    } catch (Exception $e) {
        logAction($pdo, $userId, "Mass Cache Clear Exception", "Domain: {$domain['domain']}, Error: " . $e->getMessage());
        return ['success' => false, 'error' => 'Ошибка API: ' . $e->getMessage(), 'domain_id' => $domain['id']];
    }
}

function createPageRule($domain, $ruleType, $customConfig = []) {
    global $pdo, $userId;
    
    if (!$domain['zone_id']) {
        return ['success' => false, 'error' => 'Zone ID не найден', 'domain_id' => $domain['id']];
    }
    
    try {
        $proxies = getProxies($pdo, $userId);
        
        // Формируем правило в зависимости от типа
        $rule = null;
        switch ($ruleType) {
            case 'cache_everything':
                $rule = [
                    'targets' => [[
                        'target' => 'url',
                        'constraint' => [
                            'operator' => 'matches',
                            'value' => "*{$domain['domain']}/*"
                        ]
                    ]],
                    'actions' => [['id' => 'cache_level', 'value' => 'cache_everything']],
                    'priority' => 1,
                    'status' => 'active'
                ];
                break;
            case 'force_https':
                $rule = [
                    'targets' => [[
                        'target' => 'url',
                        'constraint' => ['operator' => 'matches', 'value' => "http://{$domain['domain']}/*"]
                    ]],
                    'actions' => [[
                        'id' => 'forwarding_url',
                        'value' => [
                            'url' => "https://{$domain['domain']}/$1",
                            'status_code' => 301
                        ]
                    ]],
                    'priority' => 2,
                    'status' => 'active'
                ];
                break;
            case 'browser_cache_ttl':
                $ttl = $customConfig['browser_cache_ttl'] ?? 14400; // 4 hours default
                $rule = [
                    'targets' => [[
                        'target' => 'url',
                        'constraint' => ['operator' => 'matches', 'value' => "*{$domain['domain']}/*"]
                    ]],
                    'actions' => [
                        ['id' => 'cache_level', 'value' => 'cache_everything'],
                        ['id' => 'browser_cache_ttl', 'value' => $ttl]
                    ],
                    'priority' => 1,
                    'status' => 'active'
                ];
                break;
            case 'security_level':
                $level = $customConfig['security_level'] ?? 'medium';
                $rule = [
                    'targets' => [[
                        'target' => 'url',
                        'constraint' => ['operator' => 'matches', 'value' => "*{$domain['domain']}/*"]
                    ]],
                    'actions' => [['id' => 'security_level', 'value' => $level]],
                    'priority' => 1,
                    'status' => 'active'
                ];
                break;
            case 'custom':
                // Custom rule from params
                if (empty($customConfig['url_pattern']) || empty($customConfig['actions'])) {
                    return ['success' => false, 'error' => 'Custom rule требует url_pattern и actions', 'domain_id' => $domain['id']];
                }
                $rule = [
                    'targets' => [[
                        'target' => 'url',
                        'constraint' => [
                            'operator' => 'matches',
                            'value' => $customConfig['url_pattern']
                        ]
                    ]],
                    'actions' => $customConfig['actions'],
                    'priority' => $customConfig['priority'] ?? 1,
                    'status' => 'active'
                ];
                break;
            default:
                return ['success' => false, 'error' => 'Неизвестный тип правила', 'domain_id' => $domain['id']];
        }
        
        logAction($pdo, $userId, "Mass Page Rule Attempt", "Domain: {$domain['domain']}, Type: $ruleType, Config: " . json_encode($customConfig));
        
        $result = cloudflareApiRequestDetailed(
            $pdo,
            $domain['email'],
            $domain['api_key'],
            "zones/{$domain['zone_id']}/pagerules",
            'POST',
            $rule,
            $proxies,
            $userId
        );
        
        if ($result && $result['success']) {
            logAction($pdo, $userId, "Mass Page Rule Success", "Domain: {$domain['domain']}, Type: $ruleType");
            return [
                'success' => true,
                'message' => "{$domain['domain']}: Page Rule создано ($ruleType)",
                'domain_id' => $domain['id'],
                'domain' => $domain['domain']
            ];
        } else {
            $errorMsg = 'Не удалось создать Page Rule';
            if (!empty($result['api_errors'])) {
                $errors = array_map(function($err) { return $err['message'] ?? 'Unknown error'; }, $result['api_errors']);
                $errorMsg .= ': ' . implode(', ', $errors);
            }
            logAction($pdo, $userId, "Mass Page Rule Failed", "Domain: {$domain['domain']}, Error: $errorMsg");
            return ['success' => false, 'error' => $errorMsg, 'domain_id' => $domain['id']];
        }
    } catch (Exception $e) {
        logAction($pdo, $userId, "Mass Page Rule Exception", "Domain: {$domain['domain']}, Error: " . $e->getMessage());
        return ['success' => false, 'error' => 'Ошибка API: ' . $e->getMessage(), 'domain_id' => $domain['id']];
    }
}

function setBotFightMode($domain, $enable) {
    global $pdo, $userId;
    
    if (!$domain['zone_id']) {
        return ['success' => false, 'error' => 'Zone ID не найден', 'domain_id' => $domain['id']];
    }
    
    try {
        $proxies = getProxies($pdo, $userId);
        $enableBool = ($enable === '1' || $enable === 1 || $enable === true || $enable === 'true');
        
        // Получаем API токен для аккаунта
        $accountId = $domain['account_id'] ?? null;
        if (!$accountId) {
            return ['success' => false, 'error' => 'Account ID не найден', 'domain_id' => $domain['id'], 'domain' => $domain['domain']];
        }
        
        // Получаем первый доступный токен для этого аккаунта
        $tokens = listCloudflareApiTokens($pdo, $userId, $accountId);
        if (empty($tokens)) {
            return ['success' => false, 'error' => 'API токен не найден для этого аккаунта. Добавьте токен в настройках.', 'domain_id' => $domain['id'], 'domain' => $domain['domain']];
        }
        
        // Используем первый токен
        $apiToken = $tokens[0]['token'];
        
        logAction($pdo, $userId, "Mass Bot Fight Mode Attempt", "Domain: {$domain['domain']}, Enable: " . ($enableBool ? 'yes' : 'no') . ", Using Token: " . substr($apiToken, 0, 10) . '...');
        
        $url = "https://api.cloudflare.com/client/v4/zones/{$domain['zone_id']}/bot_management";
        $payload = json_encode([
            'fight_mode' => $enableBool,
            'enable_js' => $enableBool
        ]);
        
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        
        // Используем Bearer token для аутентификации
        $headers = [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($payload),
            'Authorization: Bearer ' . trim($apiToken)
        ];
        
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        
        // Настройка прокси
        if ($proxies) {
            $proxy = getRandomProxy($proxies);
            if ($proxy && preg_match('/^(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}):(\d+)@([^:@]+):(.+)$/', $proxy, $matches)) {
                $proxyIp = $matches[1];
                $proxyPort = $matches[2];
                $proxyLogin = $matches[3];
                $proxyPass = $matches[4];
                
                curl_setopt($ch, CURLOPT_PROXY, "$proxyIp:$proxyPort");
                curl_setopt($ch, CURLOPT_PROXYUSERPWD, "$proxyLogin:$proxyPass");
                curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_HTTP);
                
                logAction($pdo, $userId, "Using Proxy (Bot Fight Mode)", "Proxy: $proxyIp:$proxyPort, Domain: {$domain['domain']}");
            }
        }
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        
        if ($curlError) {
            logAction($pdo, $userId, "Bot Fight Mode cURL Error", "Domain: {$domain['domain']}, Error: $curlError");
            return [
                'success' => false,
                'error' => 'cURL Error: ' . $curlError,
                'domain_id' => $domain['id'],
                'domain' => $domain['domain']
            ];
        }
        
        $result = json_decode($response, true);
        
        // Логируем ответ
        logAction($pdo, $userId, "Bot Fight Mode API Response", 
            "Domain: {$domain['domain']}, HTTP Code: $httpCode, Success: " . (isset($result['success']) ? ($result['success'] ? 'true' : 'false') : 'unknown') .
            ", Response: " . substr($response, 0, 500));
        
        if ($httpCode === 200 && isset($result['success']) && $result['success']) {
            logAction($pdo, $userId, "Mass Bot Fight Mode Success", "Domain: {$domain['domain']}, Enabled: " . ($enableBool ? 'yes' : 'no'));
            
            return [
                'success' => true,
                'message' => "{$domain['domain']}: Bot Fight Mode " . ($enableBool ? 'включен' : 'выключен'),
                'domain_id' => $domain['id'],
                'domain' => $domain['domain']
            ];
        } else {
            $errorMsg = 'Не удалось изменить Bot Fight Mode';
            $errorDetails = [];
            
            if (isset($result['errors']) && is_array($result['errors']) && !empty($result['errors'])) {
                foreach ($result['errors'] as $err) {
                    if (is_array($err)) {
                        $errorDetails[] = ($err['message'] ?? '') . ($err['code'] ? ' (code: ' . $err['code'] . ')' : '');
                    } else {
                        $errorDetails[] = (string)$err;
                    }
                }
            }
            
            if ($httpCode !== 200) {
                $errorDetails[] = 'HTTP ' . $httpCode;
            }
            
            if (empty($errorDetails)) {
                $errorDetails[] = 'Неизвестная ошибка API';
            }
            
            $errorMsg .= ': ' . implode(', ', $errorDetails);
            
            logAction($pdo, $userId, "Mass Bot Fight Mode Failed", "Domain: {$domain['domain']}, Error: $errorMsg");
            return [
                'success' => false,
                'error' => $errorMsg,
                'domain_id' => $domain['id'],
                'domain' => $domain['domain'],
                'http_code' => $httpCode
            ];
        }
        
    } catch (Exception $e) {
        logAction($pdo, $userId, "Mass Bot Fight Mode Exception", "Domain: {$domain['domain']}, Error: " . $e->getMessage());
        return [
            'success' => false,
            'error' => 'Ошибка: ' . $e->getMessage(),
            'domain_id' => $domain['id'],
            'domain' => $domain['domain']
        ];
    }
}

function setAILabyrinth($domain, $enable) {
    global $pdo, $userId;
    
    if (!$domain['zone_id']) {
        return ['success' => false, 'error' => 'Zone ID не найден', 'domain_id' => $domain['id']];
    }
    
    try {
        $proxies = getProxies($pdo, $userId);
        $enableBool = ($enable === '1' || $enable === 1 || $enable === true || $enable === 'true');
        
        // Получаем API токен для аккаунта
        $accountId = $domain['account_id'] ?? null;
        if (!$accountId) {
            return ['success' => false, 'error' => 'Account ID не найден', 'domain_id' => $domain['id'], 'domain' => $domain['domain']];
        }
        
        // Получаем первый доступный токен для этого аккаунта
        $tokens = listCloudflareApiTokens($pdo, $userId, $accountId);
        if (empty($tokens)) {
            return ['success' => false, 'error' => 'API токен не найден для этого аккаунта. Добавьте токен в настройках.', 'domain_id' => $domain['id'], 'domain' => $domain['domain']];
        }
        
        // Используем первый токен
        $apiToken = $tokens[0]['token'];
        
        logAction($pdo, $userId, "Mass AI Labyrinth Attempt", "Domain: {$domain['domain']}, Enable: " . ($enableBool ? 'yes' : 'no') . ", Using Token: " . substr($apiToken, 0, 10) . '...');
        
        $url = "https://api.cloudflare.com/client/v4/zones/{$domain['zone_id']}/bot_management";
        $crawlerProtectionValue = $enableBool ? 'enabled' : 'disabled';
        $payload = json_encode(['crawler_protection' => $crawlerProtectionValue]);
        
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        
        // Используем Bearer token для аутентификации
        $headers = [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($payload),
            'Authorization: Bearer ' . trim($apiToken)
        ];
        
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        
        // Настройка прокси
        if ($proxies) {
            $proxy = getRandomProxy($proxies);
            if ($proxy && preg_match('/^(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}):(\d+)@([^:@]+):(.+)$/', $proxy, $matches)) {
                $proxyIp = $matches[1];
                $proxyPort = $matches[2];
                $proxyLogin = $matches[3];
                $proxyPass = $matches[4];
                
                curl_setopt($ch, CURLOPT_PROXY, "$proxyIp:$proxyPort");
                curl_setopt($ch, CURLOPT_PROXYUSERPWD, "$proxyLogin:$proxyPass");
                curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_HTTP);
                
                logAction($pdo, $userId, "Using Proxy (AI Labyrinth)", "Proxy: $proxyIp:$proxyPort, Domain: {$domain['domain']}");
            }
        }
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        
        if ($curlError) {
            logAction($pdo, $userId, "AI Labyrinth cURL Error", "Domain: {$domain['domain']}, Error: $curlError");
            return [
                'success' => false,
                'error' => 'cURL Error: ' . $curlError,
                'domain_id' => $domain['id'],
                'domain' => $domain['domain']
            ];
        }
        
        $result = json_decode($response, true);
        
        // Логируем ответ
        logAction($pdo, $userId, "AI Labyrinth API Response", 
            "Domain: {$domain['domain']}, HTTP Code: $httpCode, Success: " . (isset($result['success']) ? ($result['success'] ? 'true' : 'false') : 'unknown') .
            ", Response: " . substr($response, 0, 500));
        
        if ($httpCode === 200 && isset($result['success']) && $result['success']) {
            $crawlerProtection = $result['result']['crawler_protection'] ?? 'disabled';
            logAction($pdo, $userId, "AI Labyrinth Change Success", "Domain: {$domain['domain']}, Crawler Protection: $crawlerProtection");
            
            return [
                'success' => true,
                'message' => "{$domain['domain']}: AI Labyrinth " . ($enableBool ? 'включен' : 'выключен'),
                'domain_id' => $domain['id'],
                'domain' => $domain['domain'],
                'result' => $result['result'] ?? null
            ];
        } else {
            $errorMsg = 'Не удалось изменить AI Labyrinth';
            $errorDetails = [];
            
            if (isset($result['errors']) && is_array($result['errors']) && !empty($result['errors'])) {
                foreach ($result['errors'] as $err) {
                    if (is_array($err)) {
                        $errorDetails[] = ($err['message'] ?? '') . ($err['code'] ? ' (code: ' . $err['code'] . ')' : '');
                    } else {
                        $errorDetails[] = (string)$err;
                    }
                }
            }
            
            if ($httpCode !== 200) {
                $errorDetails[] = 'HTTP ' . $httpCode;
            }
            
            if (empty($errorDetails)) {
                $errorDetails[] = 'Неизвестная ошибка API';
            }
            
            $errorMsg .= ': ' . implode(', ', $errorDetails);
            
            logAction($pdo, $userId, "AI Labyrinth Change Failed", "Domain: {$domain['domain']}, Error: $errorMsg");
            return [
                'success' => false,
                'error' => $errorMsg,
                'domain_id' => $domain['id'],
                'domain' => $domain['domain'],
                'http_code' => $httpCode
            ];
        }
        
    } catch (Exception $e) {
        logAction($pdo, $userId, "AI Labyrinth Change Exception", "Domain: {$domain['domain']}, Error: " . $e->getMessage());
        return [
            'success' => false,
            'error' => 'Ошибка: ' . $e->getMessage(),
            'domain_id' => $domain['id'],
            'domain' => $domain['domain']
        ];
    }
}

function configureCaching($domain) {
    global $pdo, $userId;
    
    if (!$domain['zone_id']) {
        return ['success' => false, 'error' => 'Zone ID не найден', 'domain_id' => $domain['id']];
    }
    
    try {
        $proxies = getProxies($pdo, $userId);
        $zoneId = $domain['zone_id'];
        
        logAction($pdo, $userId, "Mass Configure Caching Attempt", "Domain: {$domain['domain']}, Zone: $zoneId");
        
        // Определяем базовый URL (с протоколом)
        $baseUrl = $domain['domain'];
        $domainPattern = "*{$baseUrl}";
        
        // Паттерны для правил
        $patterns = [
            'assets' => "{$domainPattern}/assets/*",
            'js' => "{$domainPattern}/js/*",
            'build' => "{$domainPattern}/build/*"
        ];
        
        // Настройки кеширования
        $browserCacheTTL = 86400; // 1 день в секундах
        $edgeCacheTTL = 604800; // 7 дней в секундах
        
        $createdRules = [];
        $failedRules = [];
        $priority = 1;
        
        // Создаем 3 правила для каждого паттерна
        foreach ($patterns as $name => $pattern) {
            $rule = [
                'targets' => [[
                    'target' => 'url',
                    'constraint' => [
                        'operator' => 'matches',
                        'value' => $pattern
                    ]
                ]],
                'actions' => [
                    [
                        'id' => 'browser_cache_ttl',
                        'value' => $browserCacheTTL
                    ],
                    [
                        'id' => 'cache_level',
                        'value' => 'cache_everything'
                    ],
                    [
                        'id' => 'edge_cache_ttl',
                        'value' => $edgeCacheTTL
                    ]
                ],
                'status' => 'active',
                'priority' => $priority++
            ];
            
            $resp = cloudflareApiRequestDetailed($pdo, $domain['email'], $domain['api_key'], "zones/$zoneId/pagerules", 'POST', $rule, $proxies, $userId);
            
            if ($resp['success']) {
                $createdRules[] = $name;
                logAction($pdo, $userId, "Mass Configure Caching Rule Created", "Domain: {$domain['domain']}, Pattern: $pattern, Rule: $name");
            } else {
                $err = "Не удалось создать правило для $name";
                if (!empty($resp['api_errors'])) {
                    $err .= ': ' . implode(', ', array_map(fn($e) => ($e['code'] ?? '?') . ' ' . ($e['message'] ?? 'unknown'), $resp['api_errors']));
                }
                $failedRules[] = $err;
                logAction($pdo, $userId, "Mass Configure Caching Rule Failed", "Domain: {$domain['domain']}, Pattern: $pattern, Error: $err");
            }
            
            // Небольшая задержка между запросами
            usleep(200000); // 0.2 секунды
        }
        
        if (count($createdRules) > 0) {
            $message = "{$domain['domain']}: Создано правил: " . count($createdRules) . " из " . count($patterns);
            if (count($failedRules) > 0) {
                $message .= ". Ошибки: " . implode('; ', $failedRules);
            }
            
            logAction($pdo, $userId, "Mass Configure Caching Success", "Domain: {$domain['domain']}, Created: " . implode(', ', $createdRules));
            
            return [
                'success' => true,
                'message' => $message,
                'domain_id' => $domain['id'],
                'domain' => $domain['domain'],
                'zone_id' => $zoneId,
                'created_rules' => $createdRules,
                'failed_rules' => $failedRules
            ];
        } else {
            $err = 'Не удалось создать ни одно правило: ' . implode('; ', $failedRules);
            logAction($pdo, $userId, "Mass Configure Caching Failed", "Domain: {$domain['domain']}, Error: $err");
            return ['success' => false, 'error' => $err, 'domain_id' => $domain['id']];
        }
        
    } catch (Exception $e) {
        logAction($pdo, $userId, "Mass Configure Caching Exception", "Domain: {$domain['domain']}, Error: " . $e->getMessage());
        return ['success' => false, 'error' => 'Ошибка API: ' . $e->getMessage(), 'domain_id' => $domain['id']];
    }
}

function deleteDomainFromMass($domain) {
    global $pdo, $userId;
    
    try {
        // Начинаем транзакцию для безопасного удаления
        $pdo->beginTransaction();
        
        // Удаляем домен
        $deleteStmt = $pdo->prepare("DELETE FROM cloudflare_accounts WHERE id = ? AND user_id = ?");
        $deleteResult = $deleteStmt->execute([$domain['id'], $userId]);
        
        if (!$deleteResult || $deleteStmt->rowCount() === 0) {
            throw new Exception('Не удалось удалить домен из базы данных');
        }
        
        // Логируем операцию
        logAction($pdo, $userId, "Mass Delete Domain", "Domain deleted: {$domain['domain']} (Email: {$domain['email']})");
        
        // Подтверждаем транзакцию
        $pdo->commit();
        
        return [
            'success' => true,
            'message' => "Домен {$domain['domain']} удален",
            'domain_id' => $domain['id'],
            'domain' => $domain['domain']
        ];
        
    } catch (Exception $e) {
        // Откатываем транзакцию при ошибке
        $pdo->rollBack();
        return ['success' => false, 'error' => 'Ошибка при удалении: ' . $e->getMessage(), 'domain_id' => $domain['id']];
    }
}
?>

<?php include 'header.php'; ?>
<?php include 'sidebar.php'; ?>

<div class="content">
    <!-- Заголовок -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="fw-bold mb-1">Массовые операции</h2>
            <p class="text-muted mb-0">Управление настройками для множества доменов</p>
        </div>
        <div class="d-flex gap-2">
            <a href="documentation.php" class="btn btn-outline-info" target="_blank">
                <i class="fas fa-question-circle me-2"></i>Помощь
            </a>
            <a href="dashboard.php" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left me-2"></i>Назад
            </a>
        </div>
    </div>

    <!-- Статистика -->
    <!-- Быстрая замена IP по всем доменам с указанным IP -->
    <div class="card mb-4 border-warning">
        <div class="card-header bg-warning text-dark">
            <h5 class="mb-0"><i class="fas fa-exchange-alt me-2"></i>Быстрая замена IP</h5>
        </div>
        <div class="card-body">
            <p class="text-muted mb-3">Автоматически выбрать все домены с указанным IP и заменить его на новый</p>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Текущий IP (найти домены)</label>
                    <select id="sourceIP" class="form-select">
                        <option value="">— Выберите IP —</option>
                        <?php
                        // Собираем уникальные IP из всех доменов
                        $uniqueIPs = [];
                        foreach ($domains as $d) {
                            if (!empty($d['dns_ip']) && !in_array($d['dns_ip'], $uniqueIPs)) {
                                $uniqueIPs[] = $d['dns_ip'];
                            }
                        }
                        sort($uniqueIPs);
                        foreach ($uniqueIPs as $ip):
                            $ipCount = count(array_filter($domains, fn($d) => $d['dns_ip'] === $ip));
                        ?>
                            <option value="<?php echo htmlspecialchars($ip); ?>">
                                <?php echo htmlspecialchars($ip); ?> (<?php echo $ipCount; ?> доменов)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Новый IP (заменить на)</label>
                    <input type="text" id="targetIP" class="form-control" placeholder="Новый IPv4 адрес">
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <button class="btn btn-warning w-100 text-dark fw-bold" onclick="quickReplaceIP()">
                        <i class="fas fa-sync-alt me-2"></i>Заменить IP
                    </button>
                </div>
            </div>
            <div class="mt-2">
                <small class="text-muted">
                    <i class="fas fa-info-circle me-1"></i>
                    Эта операция автоматически выберет все домены с указанным IP и заменит его на новый
                </small>
            </div>
        </div>
    </div>

    <!-- Статистика -->
    <div class="row mb-4">
        <div class="col-md-4">
            <div class="stat-card bg-gradient-info">
                <div class="icon"><i class="fas fa-globe"></i></div>
                <div class="info">
                    <h3><?php echo count($domains); ?></h3>
                    <p>Всего доменов</p>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card bg-gradient-success">
                <div class="icon"><i class="fas fa-shield-alt"></i></div>
                <div class="info">
                    <h3><?php echo count(array_filter($domains, fn($d) => $d['ssl_mode'] !== 'off')); ?></h3>
                    <p>Защищено SSL</p>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card bg-gradient-primary">
                <div class="icon"><i class="fas fa-network-wired"></i></div>
                <div class="info">
                    <h3><?php echo count($uniqueIPs); ?></h3>
                    <p>Уникальных IP</p>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <!-- Выбор доменов -->
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h5 class="mb-0">Выбор доменов</h5>
                </div>
                <div class="card-body d-flex flex-column">
                    <div class="mb-3">
                        <div class="form-check">
                            <input type="checkbox" id="selectAll" class="form-check-input" onchange="toggleSelectAll()">
                            <label class="form-check-label fw-bold" for="selectAll">Выбрать все</label>
                        </div>
                    </div>
                    
                    <!-- Search -->
                    <div class="mb-3">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text"><i class="fas fa-search"></i></span>
                            <input type="text" id="searchDomain" class="form-control form-control-sm" placeholder="Поиск домена..." onkeyup="applyFilters()">
                        </div>
                    </div>
                    
                    <!-- Фильтры -->
                    <div class="mb-2">
                        <select id="filterByIP" class="form-select form-select-sm" onchange="applyFilters()">
                            <option value="">🌐 Все IP</option>
                            <?php foreach ($uniqueIPs as $ip):
                                $ipCount = count(array_filter($domains, fn($d) => $d['dns_ip'] === $ip));
                            ?>
                                <option value="<?php echo htmlspecialchars($ip); ?>">
                                    <?php echo htmlspecialchars($ip); ?> (<?php echo $ipCount; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-2">
                        <select id="filterByGroup" class="form-select form-select-sm" onchange="applyFilters()">
                            <option value="">📁 Все группы</option>
                            <?php foreach ($groups as $group): ?>
                                <option value="<?php echo $group['id']; ?>">
                                    <?php echo htmlspecialchars($group['name']); ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="none">Без группы</option>
                        </select>
                    </div>
                    
                    <div class="mb-2">
                        <select id="filterBySSL" class="form-select form-select-sm" onchange="applyFilters()">
                            <option value="">🔒 Все SSL</option>
                            <option value="off">Off</option>
                            <option value="flexible">Flexible</option>
                            <option value="full">Full</option>
                            <option value="strict">Strict</option>
                        </select>
                    </div>
                    
                    <div class="mb-2">
                        <select id="filterByAccount" class="form-select form-select-sm" onchange="applyFilters()">
                            <option value="">👤 Все аккаунты</option>
                            <?php
                            // Получаем уникальные аккаунты
                            $accountsStmt = $pdo->prepare("
                                SELECT DISTINCT cc.id, cc.email 
                                FROM cloudflare_credentials cc
                                JOIN cloudflare_accounts ca ON ca.account_id = cc.id
                                WHERE ca.user_id = ?
                                ORDER BY cc.email
                            ");
                            $accountsStmt->execute([$userId]);
                            $uniqueAccounts = $accountsStmt->fetchAll();
                            foreach ($uniqueAccounts as $acc):
                                $accCount = count(array_filter($domains, fn($d) => $d['email'] === $acc['email']));
                            ?>
                                <option value="<?php echo htmlspecialchars($acc['email']); ?>">
                                    <?php echo htmlspecialchars($acc['email']); ?> (<?php echo $accCount; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <button class="btn btn-sm btn-outline-secondary w-100" onclick="clearFilters()">
                            <i class="fas fa-times me-1"></i>Сбросить
                        </button>
                    </div>
                    
                    <div class="flex-grow-1 overflow-auto" style="max-height:600px;">
                        <?php foreach ($domains as $domain): ?>
                            <div class="form-check mb-2 border-bottom pb-2 domain-item" 
                                 data-ip="<?php echo htmlspecialchars($domain['dns_ip'] ?? ''); ?>"
                                 data-group="<?php echo htmlspecialchars($domain['group_id'] ?? 'none'); ?>"
                                 data-ssl="<?php echo htmlspecialchars($domain['ssl_mode'] ?? ''); ?>"
                                 data-account="<?php echo htmlspecialchars($domain['email'] ?? ''); ?>">
                                <input class="form-check-input domain-checkbox" type="checkbox"
                                       value="<?php echo $domain['id']; ?>"
                                       id="domain-<?php echo $domain['id']; ?>"
                                       data-ip="<?php echo htmlspecialchars($domain['dns_ip'] ?? ''); ?>"
                                       data-group="<?php echo htmlspecialchars($domain['group_id'] ?? 'none'); ?>"
                                       data-ssl="<?php echo htmlspecialchars($domain['ssl_mode'] ?? ''); ?>"
                                       data-account="<?php echo htmlspecialchars($domain['email'] ?? ''); ?>">
                                <label class="form-check-label w-100" for="domain-<?php echo $domain['id']; ?>">
                                    <div class="fw-bold"><?php echo htmlspecialchars($domain['domain']); ?></div>
                                    <small class="text-muted d-block">
                                        <?php echo htmlspecialchars($domain['group_name'] ?? 'Без группы'); ?>
                                        • <span class="badge bg-secondary"><?php echo htmlspecialchars($domain['dns_ip'] ?? '—'); ?></span>
                                        • <span class="badge bg-info"><?php echo htmlspecialchars($domain['ssl_mode'] ?? 'N/A'); ?></span>
                                    </small>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    
                    <div class="mt-3 pt-3 border-top d-flex justify-content-between align-items-center">
                        <small class="text-muted">Выбрано: <span id="selectedCount" class="fw-bold text-primary">0</span> доменов</small>
                        <button class="btn btn-sm btn-outline-primary" onclick="selectByIPPrompt()">
                            <i class="fas fa-filter me-1"></i>Выбрать по IP
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Операции -->
        <div class="col-md-8">
            <!-- Смена IP -->
            <div class="card mb-4">
                <div class="card-header bg-light">
                    <h5 class="mb-0 text-primary"><i class="fas fa-network-wired me-2"></i>Смена IP адресов</h5>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-8">
                            <input type="text" id="newIP" class="form-control" placeholder="Новый IPv4 адрес (например, 1.2.3.4)">
                        </div>
                        <div class="col-md-4">
                            <button class="btn btn-primary w-100" onclick="changeIP()">
                                <i class="fas fa-play me-2"></i>Применить
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- SSL настройки -->
            <div class="card mb-4">
                <div class="card-header bg-light">
                    <h5 class="mb-0 text-success"><i class="fas fa-lock me-2"></i>Настройки SSL/TLS</h5>
                </div>
                <div class="card-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-8">
                            <label class="form-label">Режим SSL</label>
                            <select id="sslMode" class="form-select">
                                <option value="off">Off (Отключено)</option>
                                <option value="flexible">Flexible</option>
                                <option value="full">Full</option>
                                <option value="strict" selected>Full (Strict)</option>
                            </select>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button class="btn btn-success w-100" onclick="changeSSLMode()">
                                <i class="fas fa-check me-2"></i>Изменить
                            </button>
                        </div>
                    </div>
                    
                    <div class="row g-3 mb-3">
                        <div class="col-md-8">
                            <label class="form-label">Always Use HTTPS</label>
                            <select id="httpsMode" class="form-select">
                                <option value="1" selected>Включить</option>
                                <option value="0">Выключить</option>
                            </select>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button class="btn btn-success w-100" onclick="changeHTTPS()">
                                <i class="fas fa-check me-2"></i>Изменить
                            </button>
                        </div>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-8">
                            <label class="form-label">Минимальная версия TLS</label>
                            <select id="tlsVersion" class="form-select">
                                <option value="1.0">TLS 1.0</option>
                                <option value="1.1">TLS 1.1</option>
                                <option value="1.2" selected>TLS 1.2</option>
                                <option value="1.3">TLS 1.3</option>
                            </select>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button class="btn btn-success w-100" onclick="changeTLS()">
                                <i class="fas fa-check me-2"></i>Изменить
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Кеш и оптимизация -->
            <div class="card mb-4">
                <div class="card-header bg-light">
                    <h5 class="mb-0 text-info"><i class="fas fa-rocket me-2"></i>Кеш и оптимизация</h5>
                </div>
                <div class="card-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-8">
                            <label class="form-label">Очистка кеша</label>
                            <p class="small text-muted mb-0">Очистить весь кеш для выбранных доменов</p>
                        </div>
                        <div class="col-md-4 d-flex align-items-center">
                            <button class="btn btn-info w-100" onclick="clearCache()">
                                <i class="fas fa-broom me-2"></i>Очистить
                            </button>
                        </div>
                    </div>
                    
                    <div class="row g-3 mb-3">
                        <div class="col-12">
                            <button class="btn btn-primary w-100" onclick="setupPageRules()">
                                <i class="fas fa-cog me-2"></i>Настроить кеширование (3 правила)
                            </button>
                            <small class="text-muted d-block mt-2">
                                <i class="fas fa-info-circle me-1"></i>
                                Создаст 3 оптимизированных правила для /assets/*, /js/*, /build/*
                            </small>
                        </div>
                    </div>
                    
                    <hr class="my-3">
                    
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label class="form-label">Одиночное правило</label>
                            <select id="pageRuleType" class="form-select" onchange="togglePageRuleConfig()">
                                <option value="cache_everything">Cache Everything</option>
                                <option value="force_https">Force HTTPS Redirect</option>
                                <option value="browser_cache_ttl">Browser Cache TTL</option>
                                <option value="security_level">Security Level</option>
                            </select>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button class="btn btn-info w-100" onclick="createPageRules()">
                                <i class="fas fa-plus me-2"></i>Создать
                            </button>
                        </div>
                    </div>
                    
                    <!-- Advanced Configuration -->
                    <div id="browserCacheConfig" class="row g-3 mt-2" style="display: none;">
                        <div class="col-12">
                            <label class="form-label">Browser Cache TTL (секунды)</label>
                            <select id="browserCacheTTL" class="form-select">
                                <option value="1800">30 минут</option>
                                <option value="3600">1 час</option>
                                <option value="7200">2 часа</option>
                                <option value="14400" selected>4 часа</option>
                                <option value="28800">8 часов</option>
                                <option value="43200">12 часов</option>
                                <option value="86400">1 день</option>
                                <option value="604800">1 неделя</option>
                                <option value="2592000">1 месяц</option>
                            </select>
                        </div>
                    </div>
                    
                    <div id="securityLevelConfig" class="row g-3 mt-2" style="display: none;">
                        <div class="col-12">
                            <label class="form-label">Security Level</label>
                            <select id="securityLevel" class="form-select">
                                <option value="off">Off</option>
                                <option value="essentially_off">Essentially Off</option>
                                <option value="low">Low</option>
                                <option value="medium" selected>Medium</option>
                                <option value="high">High</option>
                                <option value="under_attack">Under Attack</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Безопасность и защита от ботов -->
            <div class="card mb-4 border-warning">
                <div class="card-header bg-warning text-dark">
                    <h5 class="mb-0"><i class="fas fa-shield-alt me-2"></i>Безопасность и защита от ботов</h5>
                </div>
                <div class="card-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-8">
                            <label class="form-label">Bot Fight Mode</label>
                            <select id="botFightMode" class="form-select">
                                <option value="1">Включить</option>
                                <option value="0">Выключить</option>
                            </select>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button class="btn btn-warning text-dark w-100" onclick="setBotFightMode()">
                                <i class="fas fa-robot me-2"></i>Применить
                            </button>
                        </div>
                    </div>
                    
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label class="form-label">AI Labyrinth (Block AI Bots)</label>
                            <select id="aiLabyrinth" class="form-select">
                                <option value="1">Включить</option>
                                <option value="0">Выключить</option>
                            </select>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button class="btn btn-warning text-dark w-100" onclick="setAILabyrinth()">
                                <i class="fas fa-brain me-2"></i>Применить
                            </button>
                        </div>
                    </div>
                    
                    <div class="alert alert-info mt-3 mb-0">
                        <i class="fas fa-info-circle me-2"></i>
                        <strong>Примечание:</strong> Bot Fight Mode и AI Labyrinth требуют соответствующего плана Cloudflare
                    </div>
                </div>
            </div>

            <!-- Опасная зона -->
            <div class="card border-danger">
                <div class="card-header bg-danger text-white">
                    <h5 class="mb-0"><i class="fas fa-exclamation-triangle me-2"></i>Опасная зона</h5>
                </div>
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="fw-bold text-danger">Удаление доменов</h6>
                            <p class="text-muted mb-0 small">Удаляет выбранные домены из панели (не из Cloudflare)</p>
                        </div>
                        <button class="btn btn-outline-danger" onclick="deleteSelectedDomains()">
                            <i class="fas fa-trash me-2"></i>Удалить выбранные
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Лог операций -->
    <div class="card mt-4">
        <div class="card-header">
            <h5 class="mb-0">Лог выполнения</h5>
        </div>
        <div class="card-body bg-dark text-light rounded-bottom p-0">
            <div class="progress rounded-0" style="height: 5px; display: none;" id="progressContainer">
                <div class="progress-bar bg-success" id="progressBar" style="width: 0%"></div>
            </div>
            <div id="operationLog" class="p-3" style="height: 200px; overflow-y: auto; font-family: monospace; font-size: 0.9rem;">
                <div class="text-muted">Ожидание операций...</div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Управление выбором доменов
    function toggleSelectAll() {
        const selectAll = document.getElementById('selectAll');
        const checkboxes = document.querySelectorAll('.domain-checkbox');
        checkboxes.forEach(cb => cb.checked = selectAll.checked);
        updateSelectedCount();
    }

    function updateSelectedCount() {
        const checked = document.querySelectorAll('.domain-checkbox:checked').length;
        document.getElementById('selectedCount').textContent = checked;
    }

    document.addEventListener('change', function(e) {
        if (e.target.classList.contains('domain-checkbox')) {
            updateSelectedCount();
        }
    });

    // Логирование
    function addLog(message, type = 'info') {
        const log = document.getElementById('operationLog');
        if (log.querySelector('.text-muted')) log.innerHTML = '';
        
        const time = new Date().toLocaleTimeString();
        const color = type === 'success' ? 'text-success' : (type === 'error' ? 'text-danger' : 'text-info');
        
        const div = document.createElement('div');
        div.className = `mb-1 ${color}`;
        div.innerHTML = `<span class="text-secondary">[${time}]</span> ${message}`;
        
        log.appendChild(div);
        log.scrollTop = log.scrollHeight;
    }

    function showProgress(current, total) {
        const container = document.getElementById('progressContainer');
        const bar = document.getElementById('progressBar');
        
        if (current === 0) container.style.display = 'flex';
        
        const percent = Math.round((current / total) * 100);
        bar.style.width = `${percent}%`;
        
        if (current >= total) {
            setTimeout(() => container.style.display = 'none', 1000);
        }
    }

    function getSelectedDomains() {
        return Array.from(document.querySelectorAll('.domain-checkbox:checked')).map(cb => cb.value);
    }

    // Последовательное выполнение операции (домен за доменом)
    async function performOperation(action, params = {}) {
        const domains = getSelectedDomains();
        if (!domains.length) return alert('Выберите домены');

        addLog(`🚀 Запуск операции для ${domains.length} доменов (последовательно)...`, 'info');
        showProgress(0, domains.length);
        
        let successCount = 0;
        let errorCount = 0;
        
        // Блокируем кнопки во время выполнения
        setButtonsDisabled(true);

        // Обрабатываем домены последовательно, по одному
        for (let i = 0; i < domains.length; i++) {
            const domainId = domains[i];
            const domainNum = i + 1;
            
            addLog(`⏳ [${domainNum}/${domains.length}] Обработка домена ID ${domainId}...`, 'info');
            
            const formData = new FormData();
            formData.append('action', action);
            formData.append('domain_ids', JSON.stringify([domainId])); // Только один домен
            Object.keys(params).forEach(key => formData.append(key, params[key]));

            try {
                const res = await fetch('mass_operations.php', { method: 'POST', body: formData });
                const json = await res.json();

                if (json.success && json.results && json.results.length > 0) {
                    const r = json.results[0];
                    if (r.success) {
                        successCount++;
                        addLog(`✅ [${domainNum}/${domains.length}] ${r.message || r.domain || 'Успешно'}`, 'success');
                    } else {
                        errorCount++;
                        addLog(`❌ [${domainNum}/${domains.length}] ${r.domain || 'ID ' + domainId}: ${r.error}`, 'error');
                    }
                } else {
                    errorCount++;
                    addLog(`❌ [${domainNum}/${domains.length}] ID ${domainId}: ${json.error || 'Неизвестная ошибка'}`, 'error');
                }
            } catch (e) {
                errorCount++;
                addLog(`❌ [${domainNum}/${domains.length}] ID ${domainId}: Сбой сети - ${e.message}`, 'error');
            }
            
            // Обновляем прогресс
            showProgress(domainNum, domains.length);
            
            // Небольшая задержка между запросами (300ms)
            if (i < domains.length - 1) {
                await new Promise(resolve => setTimeout(resolve, 300));
            }
        }
        
        // Разблокируем кнопки
        setButtonsDisabled(false);
        
        // Итоговый результат
        addLog(`🏁 Завершено! Успешно: ${successCount}, Ошибок: ${errorCount}`, successCount > 0 ? 'success' : 'error');
        
        if (action === 'delete_domain' && successCount > 0) {
            addLog(`🔄 Страница обновится через 2 секунды...`, 'info');
            setTimeout(() => location.reload(), 2000);
        }
    }
    
    // Блокировать/разблокировать кнопки во время операции
    function setButtonsDisabled(disabled) {
        document.querySelectorAll('.card-body button').forEach(btn => {
            btn.disabled = disabled;
            if (disabled) {
                btn.dataset.originalHtml = btn.innerHTML;
                if (!btn.innerHTML.includes('spinner')) {
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Ждите...';
                }
            } else if (btn.dataset.originalHtml) {
                btn.innerHTML = btn.dataset.originalHtml;
            }
        });
    }

    // Wrappers
    function changeIP() {
        const ip = document.getElementById('newIP').value.trim();
        if (!ip) return alert('Введите IP');
        performOperation('change_ip', { new_ip: ip });
    }

    function changeSSLMode() { performOperation('change_ssl_mode', { ssl_mode: document.getElementById('sslMode').value }); }
    function changeHTTPS() { performOperation('change_https', { always_use_https: document.getElementById('httpsMode').value }); }
    function changeTLS() { performOperation('change_tls', { min_tls_version: document.getElementById('tlsVersion').value }); }
    
    function clearCache() {
        if (!confirm('Очистить кеш для выбранных доменов?')) return;
        performOperation('clear_cache');
    }
    
    function createPageRules() {
        const ruleType = document.getElementById('pageRuleType').value;
        const params = { rule_type: ruleType };
        
        // Add advanced configuration if needed
        if (ruleType === 'browser_cache_ttl') {
            params.browser_cache_ttl = document.getElementById('browserCacheTTL').value;
        } else if (ruleType === 'security_level') {
            params.security_level = document.getElementById('securityLevel').value;
        }
        
        if (!confirm(`Создать Page Rule "${ruleType}" для выбранных доменов?`)) return;
        performOperation('create_page_rule', params);
    }
    
    function setupPageRules() {
        const domains = getSelectedDomains();
        if (!domains.length) {
            alert('Выберите домены');
            return;
        }
        
        const message = `Настроить кеширование для ${domains.length} доменов?\n\n` +
                       `Будет создано 3 Page Rules для каждого домена:\n` +
                       `- /assets/* (Browser: 1 день, Edge: 7 дней)\n` +
                       `- /js/* (Browser: 1 день, Edge: 7 дней)\n` +
                       `- /build/* (Browser: 1 день, Edge: 7 дней)\n\n` +
                       `⚠️ Убедитесь, что у доменов достаточно свободных Page Rules!`;
        
        if (!confirm(message)) return;
        
        performOperation('setup_page_rules');
    }
    
    function setBotFightMode() {
        const enable = document.getElementById('botFightMode').value;
        const action = enable === '1' ? 'включить' : 'выключить';
        if (!confirm(`${action} Bot Fight Mode для выбранных доменов?`)) return;
        performOperation('bot_fight_mode', { enable: enable });
    }
    
    function setAILabyrinth() {
        const enable = document.getElementById('aiLabyrinth').value;
        const action = enable === '1' ? 'включить' : 'выключить';
        if (!confirm(`${action} AI Labyrinth для выбранных доменов?`)) return;
        performOperation('ai_labyrinth', { enable: enable });
    }
    
    function deleteSelectedDomains() {
        if (confirm('Удалить выбранные домены?')) performOperation('delete_domain');
    }

    // Фильтрация доменов
    function applyFilters() {
        const searchText = document.getElementById('searchDomain').value.toLowerCase();
        const filterIP = document.getElementById('filterByIP').value;
        const filterGroup = document.getElementById('filterByGroup').value;
        const filterSSL = document.getElementById('filterBySSL').value;
        const filterAccount = document.getElementById('filterByAccount').value;
        const items = document.querySelectorAll('.domain-item');
        
        let visibleCount = 0;
        
        items.forEach(item => {
            const itemIP = item.dataset.ip;
            const itemGroup = item.dataset.group;
            const itemSSL = item.dataset.ssl;
            const itemAccount = item.dataset.account;
            
            // Get domain text from label
            const domainText = item.querySelector('.fw-bold')?.textContent.toLowerCase() || '';
            
            let show = true;
            
            // Search filter
            if (searchText && !domainText.includes(searchText)) show = false;
            
            // Dropdown filters
            if (filterIP && itemIP !== filterIP) show = false;
            if (filterGroup && itemGroup !== filterGroup) show = false;
            if (filterSSL && itemSSL !== filterSSL) show = false;
            if (filterAccount && itemAccount !== filterAccount) show = false;
            
            item.style.display = show ? '' : 'none';
            if (show) visibleCount++;
        });
        
        updateSelectedCount();
    }
    
    // Сброс всех фильтров
    function clearFilters() {
        document.getElementById('searchDomain').value = '';
        document.getElementById('filterByIP').value = '';
        document.getElementById('filterByGroup').value = '';
        document.getElementById('filterBySSL').value = '';
        document.getElementById('filterByAccount').value = '';
        applyFilters();
    }
    
    // Обратная совместимость
    function filterDomainsByIP() {
        applyFilters();
    }
    
    // Toggle page rule configuration
    function togglePageRuleConfig() {
        const ruleType = document.getElementById('pageRuleType').value;
        document.getElementById('browserCacheConfig').style.display = ruleType === 'browser_cache_ttl' ? '' : 'none';
        document.getElementById('securityLevelConfig').style.display = ruleType === 'security_level' ? '' : 'none';
    }

    // Выбрать все домены с определенным IP
    function selectByIP(ip) {
        const checkboxes = document.querySelectorAll('.domain-checkbox');
        let count = 0;
        
        checkboxes.forEach(cb => {
            if (cb.dataset.ip === ip) {
                cb.checked = true;
                count++;
            }
        });
        
        updateSelectedCount();
        addLog(`Выбрано ${count} доменов с IP ${ip}`, 'info');
        return count;
    }

    // Диалог выбора по IP
    function selectByIPPrompt() {
        const ip = prompt('Введите IP адрес для выбора доменов:');
        if (ip && ip.trim()) {
            selectByIP(ip.trim());
        }
    }

    // Быстрая замена IP (последовательная обработка)
    async function quickReplaceIP() {
        const sourceIP = document.getElementById('sourceIP').value;
        const targetIP = document.getElementById('targetIP').value.trim();
        
        if (!sourceIP) {
            alert('Выберите текущий IP из списка');
            return;
        }
        
        if (!targetIP) {
            alert('Введите новый IP адрес');
            return;
        }
        
        // Валидация IP
        const ipRegex = /^(\d{1,3}\.){3}\d{1,3}$/;
        if (!ipRegex.test(targetIP)) {
            alert('Новый IP адрес имеет некорректный формат');
            return;
        }
        
        if (sourceIP === targetIP) {
            alert('Текущий и новый IP адреса совпадают');
            return;
        }
        
        // Снимаем все выделения
        document.querySelectorAll('.domain-checkbox').forEach(cb => cb.checked = false);
        
        // Выбираем домены с исходным IP
        const selectedCount = selectByIP(sourceIP);
        
        if (selectedCount === 0) {
            alert('Не найдено доменов с указанным IP');
            return;
        }
        
        if (!confirm(`Заменить IP ${sourceIP} → ${targetIP} для ${selectedCount} доменов?\n\nДомены будут обработаны последовательно.`)) {
            return;
        }
        
        // Выполняем замену через последовательную обработку
        addLog(`🔄 Замена IP: ${sourceIP} → ${targetIP}`, 'info');
        
        // Используем общую функцию последовательной обработки
        await performOperation('change_ip', { new_ip: targetIP });
        
        // Обновляем страницу через 3 секунды для показа новых IP
        addLog(`🔄 Страница обновится через 3 секунды...`, 'info');
        setTimeout(() => location.reload(), 3000);
    }

    // При изменении sourceIP - подставляем его в newIP поле как пример
    document.getElementById('sourceIP')?.addEventListener('change', function() {
        const targetInput = document.getElementById('targetIP');
        if (this.value && !targetInput.value) {
            // Можно оставить пустым или подставить подсказку
        }
    });
</script>

<?php include 'footer.php'; ?>