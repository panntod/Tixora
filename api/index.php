<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers/ConfigHelper.php';
ConfigHelper::bootWeb(true);

require_once __DIR__ . '/helpers/ApiResponse.php';
require_once __DIR__ . '/helpers/AppLogger.php';

$requestStartedAt = microtime(true);
$requestId = bin2hex(random_bytes(8));
$GLOBALS['tixora_request_id'] = $requestId;
header('X-Request-ID: ' . $requestId);
register_shutdown_function(static function () use ($requestStartedAt, $requestId): void {
    $durationMs = (int) round((microtime(true) - $requestStartedAt) * 1000);
    $status = http_response_code() ?: 200;
    if ($status >= 500 || $durationMs >= 1000) {
        AppLogger::slowRequest($requestId, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($GLOBALS['tixora_route_key'] ?? 'unknown'), $status, $durationMs);
    }
});
set_exception_handler(static function (Throwable $e) use ($requestId): void {
    AppLogger::error('api', 'uncaught_exception', $e, ['request_id' => $requestId, 'http_status' => 500]);
    if (!headers_sent()) { header('Content-Type: application/json; charset=UTF-8'); }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Terjadi kesalahan internal. Silakan coba lagi.',
        'error' => ['code' => 'INTERNAL_SERVER_ERROR', 'details' => null]], JSON_UNESCAPED_UNICODE);
});

// Konfigurasi Header CORS & Response JSON
// CORS dibatasi: hanya origin yang sama dengan host aplikasi ini yang boleh memakai API
// dengan cookie session. (Sebelumnya "*", yang membuka API untuk situs mana pun.)
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$allowedOrigin='';
try {
    $allowedList=ConfigHelper::allowedOrigins();
    // Origin yang cocok dengan daftar diizinkan; selain itu dibandingkan dengan origin kanonis sehingga ditolak.
    $allowedOrigin=in_array($origin,$allowedList,true) ? $origin : $allowedList[0];
} catch(Throwable $e) { /* no cross-origin permission */ }
if ($origin!=='' && $allowedOrigin!=='' && hash_equals($allowedOrigin,$origin)) {
    header('Access-Control-Allow-Origin: '.$allowedOrigin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With, X-CSRF-Token");

// Handle preflight request (OPTIONS)
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Session dipakai sebagai autentikasi API. Semua operasi mutasi dari sesi login
// wajib membawa token CSRF yang sama dengan token formulir HTML.
require_once __DIR__ . '/helpers/AuthHelper.php';
AuthHelper::initSession();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
 $stateChangingMethods = ['POST', 'PUT', 'PATCH', 'DELETE'];
if (in_array($method,$stateChangingMethods,true) && (($origin!=='' && ($allowedOrigin==='' || !hash_equals($allowedOrigin,$origin))) || strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE']??''))==='cross-site')) {
    ApiResponse::error('Origin request tidak diizinkan.','ORIGIN_DENIED',null,403);
}
if (in_array($method, $stateChangingMethods, true) && !empty($_SESSION['user'])) {
    if (!AuthHelper::verifyCsrfRequest()) {
        ApiResponse::error('Token keamanan tidak valid atau kedaluwarsa. Muat ulang halaman lalu coba lagi.', 'CSRF_INVALID', null, 403);
    }
}

// Panggil Controller yang dibutuhkan
require_once __DIR__ . '/controllers/AuthController.php';
require_once __DIR__ . '/controllers/UserController.php';
require_once __DIR__ . '/controllers/OwnerController.php';
require_once __DIR__ . '/controllers/AdminController.php';
require_once __DIR__ . '/controllers/ScannerController.php';
require_once __DIR__ . '/controllers/SpatialController.php';

// Ambil jalur URI dan bersihkan dari query string & base path
$requestUri = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if (defined('BASE_URL') && BASE_URL !== '' && stripos($requestUri, BASE_URL) === 0) {
    $path = substr($requestUri, strlen(BASE_URL));
} else {
    $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
    if ($scriptDir !== '' && stripos($requestUri, $scriptDir) === 0) {
        $path = substr($requestUri, strlen($scriptDir));
    } else {
        $path = $requestUri;
    }
}
$path = trim($path, '/');
$path = preg_replace('#^index\.php(/|$)#', '', $path);
$path = preg_replace('#^api(/|$)#', '', $path);
$path = trim($path, '/');

// Pecah path menjadi segmen-segmen array
$segments = $path !== '' ? explode('/', $path) : [];

// Endpoint Routing Sederhana (Router-Controller Pattern)
$endpoint = $segments[0] ?? '';
$action = $segments[1] ?? '';
$param = $segments[2] ?? null;
$GLOBALS['tixora_route_key'] = $endpoint . '/' . $action;

// Known route + method contract: distinguish 405 from an unknown 404 route.
$allowedMethods = [
    'auth/register' => ['POST'], 'auth/login' => ['POST'], 'auth/logout' => ['POST'],
    'user/events' => ['GET'], 'user/register-event' => ['POST'], 'user/update-profile' => ['POST'], 'user/change-password' => ['POST'],
    'owner/dashboard' => ['GET'], 'owner/summary' => ['GET'], 'owner/events' => ['GET', 'POST'],
    'owner/submit-event' => ['PATCH'], 'owner/event-detail' => ['GET'], 'owner/event-tickets' => ['GET'],
    'owner/event-rundowns' => ['GET'], 'owner/event-rab' => ['GET'], 'owner/event-committees' => ['GET'],
    'owner/event-logs' => ['GET'], 'owner/analytics' => ['GET'], 'owner/update-event' => ['PUT', 'PATCH'],
    'owner/ticket-category' => ['POST'], 'owner/rundown' => ['POST'], 'owner/rundown-update' => ['PATCH'],
    'owner/committee' => ['POST'], 'owner/committee-update' => ['PATCH'],
    'owner/committee-delete' => ['POST', 'DELETE'], 'owner/delete-event' => ['POST', 'DELETE'],
    'owner/rab' => ['POST'], 'owner/cancel-ticket' => ['PATCH'],
    'owner/withdraw-event' => ['PATCH'], 'owner/publish-event' => ['PATCH'],
    'owner/cancel-event' => ['PATCH'], 'owner/participants' => ['GET'],
    'admin/stats' => ['GET'], 'admin/event-queue' => ['GET'], 'admin/event-detail' => ['GET'],
    'admin/verify-event' => ['POST', 'PATCH'], 'admin/users' => ['GET'], 'admin/suspend-user' => ['POST', 'PATCH'],
    'admin/notifications' => ['GET'], 'admin/notifications-read' => ['POST', 'PATCH'], 'scanner/scan' => ['POST'],
    'spatial/admin-analytics' => ['GET'], 'spatial/events' => ['GET'], 'spatial/nearby' => ['POST'], 'spatial/geocode' => ['POST'],
];
$routeKey = $endpoint . '/' . $action;
if (isset($allowedMethods[$routeKey]) && !in_array($method, $allowedMethods[$routeKey], true)) {
    ApiResponse::error('Metode HTTP tidak diizinkan untuk endpoint ini.', 'METHOD_NOT_ALLOWED', ['allowed' => $allowedMethods[$routeKey]], 405);
}

// Routing Berdasarkan Endpoint API V1
switch ($endpoint) {
    case 'auth':
        $authController = new AuthController();
        if ($action === 'register' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $authController->register();
        } elseif ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $authController->login();
        } elseif ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $authController->logout();
        } else {
            ApiResponse::error('Endpoint Auth tidak ditemukan.', 'ENDPOINT_NOT_FOUND', null, 404);
        }
        break;

    case 'user':
        $userController = new UserController();
        if ($action === 'events' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            if (!empty($param)) {
                $userController->getEventById($param);
            } else {
                $userController->getActiveEvents();
            }
        } elseif ($action === 'register-event' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $userController->registerEvent();
        } elseif ($action === 'update-profile' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $userController->updateProfile();
        } elseif ($action === 'change-password' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $userController->changePassword();
        } else {
            ApiResponse::error('Endpoint User tidak ditemukan.', 'ENDPOINT_NOT_FOUND', null, 404);
        }
        break;

    case 'owner':
        $ownerController = new OwnerController();
        if (($action === 'dashboard' || $action === 'summary') && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $ownerController->getDashboardSummary();
        } elseif ($action === 'events' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $ownerController->createEventDraft();
        } elseif ($action === 'events' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $ownerController->getMyEvents();
        } elseif ($action === 'submit-event' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
            $ownerController->submitEventForReview($param);
        } elseif ($action === 'event-detail' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $ownerController->getEventSummaryDetail($param);
        } elseif ($action === 'event-tickets' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $ownerController->getEventTickets($param);
        } elseif ($action === 'event-rundowns' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $ownerController->getEventRundowns($param);
        } elseif ($action === 'event-rab' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $ownerController->getEventRab($param);
        } elseif ($action === 'event-committees' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $ownerController->getEventCommittees($param);
        } elseif ($action === 'event-logs' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $ownerController->getEventSubmissionLogs($param);
        } elseif ($action === 'analytics' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $ownerController->getEventAnalytics($param);
        } elseif ($action === 'update-event' && !empty($param) && in_array($_SERVER['REQUEST_METHOD'], ['PUT', 'PATCH'], true)) {
            $ownerController->updateOwnerEvent($param);
        } elseif ($action === 'ticket-category' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $ownerController->manageTicketCategory($param);
        } elseif ($action === 'rundown' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $ownerController->manageRundown($param);
        } elseif ($action === 'rundown-update' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
            $ownerController->updateRundown($param);
        } elseif ($action === 'committee' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $ownerController->managePanitia($param);
        } elseif ($action === 'committee-update' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
            $ownerController->updatePanitia($param);
        } elseif ($action === 'committee-delete' && !empty($param) && in_array($_SERVER['REQUEST_METHOD'], ['POST', 'DELETE'], true)) {
            $ownerController->deletePanitia($param);
        } elseif ($action === 'delete-event' && !empty($param) && in_array($_SERVER['REQUEST_METHOD'], ['POST', 'DELETE'], true)) {
            $ownerController->deleteEventDraft($param);
        } elseif ($action === 'rab' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $ownerController->manageRabItem($param);
        } elseif ($action === 'cancel-ticket' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
            $ownerController->cancelParticipantTicket($param);
        } elseif ($action === 'withdraw-event' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
            $ownerController->withdrawEventSubmission($param);
        } elseif ($action === 'publish-event' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
            $ownerController->publishEvent($param);
        } elseif ($action === 'cancel-event' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
            $ownerController->cancelEventByOwner($param);
        } elseif ($action === 'participants' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $ownerController->getEventParticipants($param);
        } else {
            ApiResponse::error('Endpoint Event Owner tidak ditemukan.', 'ENDPOINT_NOT_FOUND', null, 404);
        }
        break;

    case 'admin':
        $adminController = new AdminController();
        if ($action === 'stats' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $adminController->getDashboardStats();
        } elseif ($action === 'event-queue' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $adminController->getEventQueue();
        } elseif ($action === 'event-detail' && !empty($param) && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $adminController->getAdminEventDetail($param);
        } elseif ($action === 'verify-event' && !empty($param) && in_array($_SERVER['REQUEST_METHOD'], ['PATCH', 'POST'])) {
            $adminController->verifyEvent($param);
        } elseif ($action === 'users' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $adminController->getAllUsers();
        } elseif ($action === 'suspend-user' && !empty($param) && in_array($_SERVER['REQUEST_METHOD'], ['PATCH', 'POST'])) {
            $adminController->suspendUser($param);
        } elseif ($action === 'notifications' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $adminController->getAdminNotifications();
        } elseif ($action === 'notifications-read' && in_array($_SERVER['REQUEST_METHOD'], ['PATCH', 'POST'])) {
            $adminController->markAllNotificationsAsRead();
        } else {
            ApiResponse::error('Endpoint Admin tidak ditemukan.', 'ENDPOINT_NOT_FOUND', null, 404);
        }
        break;

    case 'spatial':
        // Admin analytics verifies session before opening its analytics connection.
        if ($action === 'admin-analytics' && $method === 'GET' && $param === null) {
            SpatialController::getAdminAnalytics();
            break;
        }
        // Public endpoints only expose published events.
        $spatialController = new SpatialController();
        if ($action === 'events' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $spatialController->getPublicEvents();
        } elseif ($action === 'nearby' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $spatialController->findNearbyEvents();
        } elseif ($action === 'geocode' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $spatialController->searchVenue();
        } else {
            ApiResponse::error('Endpoint Spatial tidak ditemukan.', 'ENDPOINT_NOT_FOUND', null, 404);
        }
        break;

    case 'scanner':
        // Check-in tiket di lokasi acara (khusus EVENT_OWNER pemilik acara / ADMIN)
        $scannerController = new ScannerController();
        if ($action === 'scan' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $scannerController->scanTicket();
        } else {
            ApiResponse::error('Endpoint Scanner tidak ditemukan.', 'ENDPOINT_NOT_FOUND', null, 404);
        }
        break;

    default:
        ApiResponse::error('Endpoint tidak dikenali.', 'ENDPOINT_NOT_FOUND', null, 404);

}