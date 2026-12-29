<?php

namespace Controller;

abstract class Api extends \Controller
{
    protected $_userId;

    public function __construct()
    {
        $f3 = \Base::instance();
        $f3->set("ONERROR", function (\Base $f3): void {
            if (!headers_sent()) {
                header("Content-type: application/json");
            }

            $out = [
                "status" => $f3->get("ERROR.code"),
                "error" => $f3->get("ERROR.text"),
            ];
            if ($f3->get("DEBUG") >= 2) {
                $out["trace"] = strip_tags((string) $f3->get("ERROR.trace"));
            }

            echo json_encode($out, JSON_THROW_ON_ERROR);
        });
    }

    public function beforeroute(): bool
    {
        $userId = $this->_requireAuth();
        if ($userId === false) {
            return false;
        }
        $this->_userId = $userId;
        return true;
    }

    /**
     * Require an API key. Sends an HTTP 401 if one is not supplied.
     * @return int|bool
     */
    protected function _requireAuth()
    {
        $f3 = \Base::instance();

        $user = new \Model\User();

        // Optionally use the logged in user, which skips CSRF protection on API writes
        $key = false;
        if ($f3->get("security.api_session_auth")) {
            $key = $f3->get("user.api_key") ?: false;
        }

        // Check all supported key methods
        if (!empty($_GET["key"])) {
            $key = $_GET["key"];
        } elseif ($f3->get("HEADERS.X-Redmine-API-Key")) {
            $key = $f3->get("HEADERS.X-Redmine-API-Key");
        } elseif ($f3->get("HEADERS.X-API-Key")) {
            $key = $f3->get("HEADERS.X-API-Key");
        } elseif ($f3->get("HEADERS.X-Api-Key")) {
            $key = $f3->get("HEADERS.X-Api-Key");
        } elseif (isset($_SERVER['HTTP_X_API_KEY'])) {
            $key = $_SERVER['HTTP_X_API_KEY'];
        }

        $user->load(["api_key = ? AND deleted_date IS NULL", $key]);

        if ($key && $user->id && $user->api_key) {
            // Match the minimum rank of _requireLogin()
            if ($user->rank < \Model\User::RANK_CLIENT) {
                $f3->error(403);
                return false;
            }

            $f3->set("user", $user->cast());
            $f3->set("user_obj", $user);
            return $user->id;
        }

        $f3->error(401);
        return false;
    }
}
