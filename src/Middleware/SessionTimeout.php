<?php

namespace App\Middleware;

class SessionTimeout
{
    private $timeoutDuration;
    private $graceSeconds;
    private $basePath;

    public function __construct($timeoutDuration = 1800, $basePath = '../', $graceSeconds = 120)
    {
        $this->timeoutDuration = (int) $timeoutDuration;
        $this->graceSeconds = max(0, (int) $graceSeconds);

        if (!empty($_SERVER['PHP_SELF'])) {
            $segments = array_values(array_filter(explode('/', $_SERVER['PHP_SELF']), 'strlen'));
            $pagesIndex = array_search('pages', $segments);
            if ($pagesIndex !== false) {
                $nestedDepth = count(array_slice($segments, $pagesIndex + 1)) + 1;
                $basePath = str_repeat('../', $nestedDepth);
            }
        }

        $this->basePath = $basePath;
    }

    /**
     * Build a safe relative return path from the current request URI.
     */
    public static function getSafeReturnPath(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if ($uri === '' || strpos($uri, "\r") !== false || strpos($uri, "\n") !== false) {
            return '';
        }

        $parsed = parse_url($uri);
        if ($parsed === false || isset($parsed['scheme']) || isset($parsed['host'])) {
            return '';
        }

        $path = $parsed['path'] ?? '';
        if ($path === '' || $path[0] !== '/' || strpos($path, '//') === 0) {
            return '';
        }

        if (preg_match('#/(login|logout)\.php$#i', $path)) {
            return '';
        }

        return isset($parsed['query']) && $parsed['query'] !== ''
            ? $path . '?' . $parsed['query']
            : $path;
    }

    public function handle()
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        $effectiveLimit = $this->timeoutDuration + $this->graceSeconds;
        if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $effectiveLimit) {
            // Clear invalid session state
            $_SESSION = [];
            if (ini_get('session.use_cookies') && !headers_sent()) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params['path'],
                    $params['domain'],
                    $params['secure'],
                    $params['httponly']
                );
            }
            @session_destroy();

            $returnPath = self::getSafeReturnPath();
            $query = ['reason' => 'timeout'];
            if ($returnPath !== '') {
                $query['redirect'] = $returnPath;
            }
            $loginUrl = $this->basePath . 'login.php?' . http_build_query($query);

            $isApi = (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false) ||
                     (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false) ||
                     (!empty($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) ||
                     (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

            if ($isApi) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'status' => 'expired',
                    'message' => 'Session timed out due to inactivity',
                    'redirect' => $loginUrl,
                ]);
                exit;
            }

            header('Location: ' . $loginUrl);
            exit;
        }

        $_SESSION['LAST_ACTIVITY'] = time();
    }
}
