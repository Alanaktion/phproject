<?php

namespace Helper;

use Helper\Security\AntiXss;

class Security extends \Prefab
{
    /**
     * Hash a password using bcrypt via password_hash().
     * Falls back to legacy SHA1 hashing when a salt is provided
     * for verifying existing passwords during migration.
     */
    public function hash(string $string, ?string $salt = null): array|string
    {
        if ($salt === null) {
            // New password: use bcrypt
            $hash = password_hash($string, PASSWORD_BCRYPT);
            return [
                "salt" => "bcrypt",
                "hash" => $hash,
            ];
        }

        if ($salt === "bcrypt") {
            // Already using bcrypt - this path is for verification
            return $string;
        }

        // Legacy SHA1 path for verifying old passwords
        return sha1($salt . sha1($string));
    }

    /**
     * Verify a password against a stored hash.
     * Supports both bcrypt and legacy SHA1 hashes.
     */
    public function verifyPassword(string $password, string $hash, string $salt): bool
    {
        // Temporary passwords are bcrypt hashes with no salt marker
        if ($salt === "bcrypt" || str_starts_with($hash, '$2y$')) {
            return password_verify($password, $hash);
        }

        // Legacy SHA1 verification
        return hash_equals($this->hash($password, $salt), $hash);
    }

    /**
     * Generate a secure salt for hashing
     */
    public function salt(): string
    {
        return md5(random_bytes(64));
    }

    /**
     * Generate a secure SHA1 salt for hashing
     */
    public function salt_sha1(): string
    {
        return sha1(random_bytes(64));
    }

    /**
     * Generate a secure SHA-256/384/512 salt
     * @param  int $size 256, 384, or 512
     */
    public function salt_sha2(int $size = 256): string
    {
        $allSizes = [256, 384, 512];
        if (!in_array($size, $allSizes)) {
            throw new \Exception("Hash size must be one of: " . implode(", ", $allSizes));
        }

        return hash("sha{$size}", random_bytes(512), false);
    }

    /**
     * Check if the database is the latest version
     * @return bool|string TRUE if up-to-date, next version otherwise.
     */
    public function checkDatabaseVersion(): string|bool
    {
        $f3 = \Base::instance();

        // Get current version
        $version = $f3->get("version");
        if (!$version) {
            $result = $f3->get("db.instance")->exec("SELECT value as version FROM config WHERE attribute = 'version'");
            $version = $result[0]["version"];
        }

        // Check available versions, ignoring engine-specific and bundle files
        $db_files = scandir("db");
        foreach ($db_files as $file) {
            if (!preg_match('/^(\d+\.\d+\.\d+)\.sql$/', $file, $matches)) {
                continue;
            }

            if (version_compare($matches[1], $version) > 0) {
                return $matches[1];
            }
        }

        return true;
    }

    /**
     * Install latest core database updates
     */
    public function updateDatabase(string $version): void
    {
        $f3 = \Base::instance();
        $file = "db/{$version}.sql";
        if ($f3->get("db.engine") == "sqlite" && file_exists("db/{$version}.sqlite.sql")) {
            $file = "db/{$version}.sqlite.sql";
        }

        if (file_exists($file)) {
            $update_db = file_get_contents($file);
            $db = $f3->get("db.instance");
            foreach (explode(";", $update_db) as $stmt) {
                $db->exec($stmt);
            }

            \Cache::instance()->reset();
            $f3->set("success", " Database updated to version: {$version}");
        } else {
            $f3->set("error", " Database file not found for version: {$version}");
        }
    }

    /**
     * Initialize a CSRF token
     */
    public function initCsrfToken(): void
    {
        $f3 = \Base::instance();
        if (!($token = $f3->get('COOKIE.XSRF-TOKEN'))) {
            $token = $this->salt_sha2();
            $f3->set('COOKIE.XSRF-TOKEN', $token);
        }

        $f3->set('csrf_token', $token);
    }

    /**
     * Validate a CSRF token
     */
    public function validateCsrfToken(): void
    {
        $f3 = \Base::instance();
        $cookieToken = $f3->get('COOKIE.XSRF-TOKEN');
        $requestToken = $f3->get('POST.csrf-token');
        if (!$requestToken) {
            $requestToken = $f3->get('HEADERS.X-Xsrf-Token');
        }

        if (!$cookieToken || !$requestToken || !hash_equals($cookieToken, $requestToken)) {
            $f3->error(400, 'Invalid CSRF token');
        }
    }

    /**
     * Clean a string to remove potential XSS attacks
     */
    public function cleanXss(string $str): string
    {
        return $this->filterAttributes((new AntiXss())->xss_clean($str));
    }

    /**
     * Remove event handlers, data attributes, and script URLs from HTML tags
     *
     * Data attributes are removed because Bootstrap and the datepicker act on
     * them. Tags are split like browsers do, so \s is not used: it matches \v.
     */
    protected function filterAttributes(string $str): string
    {
        $ws = '[\t\n\f\r ]';
        $attribute = "(?:{$ws}|/)*+([^\\t\\n\\f\\r />][^\\t\\n\\f\\r />=]*+)"
            . "(?:{$ws}*+={$ws}*+(\"[^\"]*+\"|'[^']*+'|[^\\t\\n\\f\\r >]++)?+)?+";

        return (string) preg_replace_callback(
            "~(</?[a-z][^\\t\\n\\f\\r />]*+)((?:{$attribute})++)~i",
            fn(array $tag): string => $tag[1] . preg_replace_callback(
                "~{$attribute}~",
                function (array $match): string {
                    $value = $match[2] ?? '';
                    // A name starting with = would become the value of the attribute before it
                    if (preg_match('/^(?:on|data-|=)/i', $match[1])) {
                        return ' ';
                    }

                    if (
                        preg_match('/^(?:href|src|action|formaction|data|xlink:href)$/i', $match[1])
                        && $this->isScriptUrl($value)
                    ) {
                        return ' ';
                    }

                    // A tag inside a value must not be seen as a real tag in any context
                    return substr($match[0], 0, strlen($match[0]) - strlen($value))
                        . str_replace(['<', '>'], ['&lt;', '&gt;'], $value);
                },
                $tag[2]
            ),
            $str
        );
    }

    /**
     * Check if a raw HTML attribute value is a URL that runs script
     */
    protected function isScriptUrl(string $value): bool
    {
        // Browsers accept numeric references without a semicolon, html_entity_decode() does not
        $url = preg_replace_callback(
            '/&#(?:x([0-9a-f]+)|([0-9]+));?/i',
            fn(array $m): string => (string) mb_chr((int) ($m[1] !== '' ? hexdec($m[1]) : $m[2]), 'UTF-8'),
            trim($value, '"\'')
        );
        $url = html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Browsers ignore whitespace and control characters around and inside the scheme
        $url = preg_replace('/[\x00-\x20]+/', '', $url);
        return (bool) preg_match('/^(?:javascript|vbscript):/i', (string) $url);
    }
}
