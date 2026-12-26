<?php

namespace App\Middleware;

class AuthMiddleware
{
    public static function handle($basePath = '../')
    {
        global $authService;

        if (empty($authService)) {
            $authService = new \App\Services\AuthService();
        }

        if (!$authService->isLoggedIn()) {
            $returnPath = class_exists(\App\Middleware\SessionTimeout::class)
                ? \App\Middleware\SessionTimeout::getSafeReturnPath()
                : '';
            $query = ['reason' => 'unauthenticated'];
            if ($returnPath !== '') {
                $query['redirect'] = $returnPath;
            }
            $loginUrl = $basePath . 'login.php?' . http_build_query($query);

            $isApi = (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false) ||
                     (!empty($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) ||
                     (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

            if ($isApi) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'status' => 'unauthenticated',
                    'message' => 'Session expired or not logged in',
                    'redirect' => $loginUrl,
                ]);
                exit;
            }

            if (!headers_sent()) {
                header('Location: ' . $loginUrl);
            } else {
                echo '<script>window.location.href=' . json_encode($loginUrl) . ';</script>';
            }
            exit;
        }

        return true;
    }
}
