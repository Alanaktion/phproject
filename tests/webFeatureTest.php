<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class WebFeatureTest extends TestCase
{
    /** @var \Model\User */
    protected $user;

    protected bool $configured = false;
    protected int $initialOutputBufferLevel = 0;
    protected ?string $rerouted = null;

    protected function setUp(): void
    {
        $this->initialOutputBufferLevel = ob_get_level();

        $f3 = \Base::instance();
        if ($this->configured) {
            $f3->set('ERROR', null);
            return;
        }

        $config_file = dirname(__DIR__) . '/config.php';
        if (!file_exists($config_file)) {
            return;
        }
        $config = include($config_file);
        if (!$config) {
            return;
        }

        $f3->mset($config);
        $f3->config(dirname(__DIR__) . '/app/routes.ini');

        if ($f3->get('db.engine') == 'sqlite') {
            $f3->set('db.instance', new \Helper\SQL('sqlite:' . $f3->get('db.name')));
        } else {
            $f3->set('db.instance', new \Helper\SQL(
                'mysql:host=' . $f3->get('db.host') . ';port=' . $f3->get('db.port') . ';dbname=' . $f3->get('db.name'),
                $f3->get('db.user'),
                $f3->get('db.pass'),
                [\PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4;']
            ));
        }

        \Model\Config::loadAll();
        \Helper\Security::instance()->initCsrfToken();

        $this->configured = true;
    }

    protected function tearDown(): void
    {
        while (ob_get_level() > $this->initialOutputBufferLevel) {
            ob_end_clean();
        }
    }

    protected function mock(string $route, ?array $args = null, ?array $headers = null): string|false
    {
        // Track initial buffer level to ensure cleanup
        $initialLevel = ob_get_level();
        $f3 = \Base::instance();

        // Capture output
        ob_start();

        // Store original handlers
        $originalErrorHandler = $f3->get('ONERROR');
        $originalOnReroute = $f3->get('ONREROUTE');
        $originalHalt = $f3->get('HALT');

        // Prevent F3 from calling exit by setting HALT to false
        $f3->set('HALT', false);

        // Set custom error handler that won't exit
        $f3->set('ONERROR', function ($f3) {
            echo json_encode([
                "status" => $f3->get("ERROR.code"),
                "error" => $f3->get("ERROR.text"),
            ], JSON_THROW_ON_ERROR);
        });

        // Prevent reroute() from calling die during tests
        $this->rerouted = null;
        $f3->set('ONREROUTE', function (string $url): bool {
            $this->rerouted ??= $url;
            return true;
        });

        try {
            $f3->mock($route, $args, $headers);
        } catch (\Throwable $e) {
            // Catch any uncaught exceptions
            echo json_encode([
                "status" => 500,
                "error" => $e->getMessage()
            ], JSON_THROW_ON_ERROR);
        } finally {
            // Restore original handlers
            $f3->set('ONERROR', $originalErrorHandler);
            $f3->set('ONREROUTE', $originalOnReroute);
            $f3->set('HALT', $originalHalt);
            $f3->clear('ERROR');
        }

        // Clean up all output buffers started during this call
        $output = '';
        while (ob_get_level() > $initialLevel) {
            $buffer = ob_get_clean();
            if ($buffer !== false) {
                $output .= $buffer;
            }
        }

        return $output;
    }

    protected function csrfToken(): string
    {
        $f3 = \Base::instance();
        \Helper\Security::instance()->initCsrfToken();
        return (string) $f3->get('COOKIE.XSRF-TOKEN');
    }

    protected function loadTestAdmin(): ?\Model\User
    {
        $user = new \Model\User();
        $user->load(['username = ? AND deleted_date IS NULL', 'test']);
        if (!$user->id) {
            return null;
        }

        return $user;
    }

    protected function setLoggedInUser(\Model\User $user): void
    {
        $f3 = \Base::instance();
        $f3->set('user', $user->cast());
        $f3->set('user_obj', $user);
    }

    public function testLoginLogoutFlowWithCsrf(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $user = $this->loadTestAdmin();
        if (!$user) {
            $this->markTestSkipped('Expected admin user test was not found.');
        }

        $security = \Helper\Security::instance();
        if (!$security->verifyPassword('secret', $user->password, $user->salt ?: '')) {
            $this->markTestSkipped('Expected admin test user does not have password secret.');
        }

        $this->mock('POST /login', [
            'username' => 'test',
            'password' => 'secret',
            'csrf-token' => $this->csrfToken(),
        ]);

        $token = (string) \Base::instance()->get('COOKIE.' . \Model\Session::COOKIE_NAME);
        $this->assertNotSame('', $token);

        $session = new \Model\Session();
        $session->load(['token = ?', $token]);
        $this->assertSame((int) $user->id, (int) $session->user_id);

        $this->setLoggedInUser($user);
        $this->mock('POST /logout', [
            'csrf-token' => $this->csrfToken(),
        ]);

        $session->reset();
        $session->load(['token = ?', $token]);
        $this->assertFalse((bool) $session->id);
    }

    public function testIssueSaveCreatesIssueViaWebRoute(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $user = $this->loadTestAdmin();
        if (!$user) {
            $this->markTestSkipped('Expected admin user test was not found.');
        }

        $this->setLoggedInUser($user);

        $title = 'Web issue test ' . uniqid('', true);
        $this->mock('POST /issues/save', [
            'csrf-token' => $this->csrfToken(),
            'type_id' => 1,
            'status' => 1,
            'priority' => 0,
            'name' => $title,
            'description' => 'Created from web feature test',
        ]);

        $issue = new \Model\Issue();
        $issue->load(['name = ? AND author_id = ? AND deleted_date IS NULL', $title, $user->id]);

        $this->assertNotFalse((bool) $issue->id);
        $this->assertSame($title, (string) $issue->name);
        $this->assertSame('Created from web feature test', (string) $issue->description);

        if ($issue->id) {
            $issue->delete(false);
        }
    }

    protected function createUser(string $prefix, int $rank): \Model\User
    {
        $security = \Helper\Security::instance();
        $user = new \Model\User();
        $user->username = $prefix . uniqid();
        $user->email = $user->username . '@example.com';
        $user->name = $prefix;
        $user->role = $rank >= \Model\User::RANK_ADMIN ? 'admin' : 'user';
        $user->rank = $rank;
        $user->salt = $security->salt();
        $user->password = $security->hash('original-password', $user->salt);
        $user->task_color = '336699';
        $user->created_date = date('Y-m-d H:i:s');
        $user->save();
        return $user;
    }

    public function testAdminCannotModifyHigherRankUser(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $admin = $this->createUser('rankadmin', \Model\User::RANK_ADMIN);
        $super = $this->createUser('ranksuper', \Model\User::RANK_SUPER);
        $peer = $this->createUser('rankpeer', \Model\User::RANK_USER);

        try {
            $this->setLoggedInUser($admin);

            // Edit a higher-ranked user
            $output = $this->mock('POST /admin/users/save', [
                'csrf-token' => $this->csrfToken(),
                'user_id' => $super->id,
                'username' => $super->username,
                'email' => $super->email,
                'name' => 'Hijacked',
                'task_color' => 'ff0000',
                'rank' => \Model\User::RANK_CLIENT,
                'password' => 'AttackerChosen123',
                'password_confirm' => 'AttackerChosen123',
            ]);
            $this->assertStringContainsString('"status":403', (string) $output);

            $check = new \Model\User();
            $check->load($super->id);
            $this->assertSame((string) $super->password, (string) $check->password);
            $this->assertSame(\Model\User::RANK_SUPER, (int) $check->rank);
            $this->assertSame('ranksuper', (string) $check->name);

            // Promote a lower-ranked user above own rank
            $this->mock('POST /admin/users/save', [
                'csrf-token' => $this->csrfToken(),
                'user_id' => $peer->id,
                'username' => $peer->username,
                'email' => $peer->email,
                'name' => 'Peer',
                'task_color' => '00ff00',
                'rank' => \Model\User::RANK_SUPER,
            ]);
            $check = new \Model\User();
            $check->load($peer->id);
            $this->assertSame(\Model\User::RANK_USER, (int) $check->rank);

            // Delete a higher-ranked user, directly or via the group route
            $this->mock('POST /admin/users/' . $super->id . '/delete', [
                'csrf-token' => $this->csrfToken(),
            ]);
            $this->mock('POST /admin/groups/' . $super->id . '/delete', [
                'csrf-token' => $this->csrfToken(),
            ]);
            $check = new \Model\User();
            $check->load($super->id);
            $this->assertNull($check->deleted_date);
        } finally {
            $admin->erase();
            $super->erase();
            $peer->erase();
        }
    }

    public function testAvatarUploadIgnoresClientExtension(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $user = $this->createUser('avatarext', \Model\User::RANK_CLIENT);
        $tmp = tempnam(sys_get_temp_dir(), 'avatar');
        file_put_contents($tmp, "GIF89a\x01\x00\x01\x00\x00\x00\x00;<?php echo 1;");

        try {
            $this->setLoggedInUser($user);
            $_FILES = ['avatar' => [
                'name' => 'shell.php',
                'type' => 'image/gif',
                'tmp_name' => $tmp,
                'error' => 0,
                'size' => filesize($tmp),
            ]];
            $this->mock('POST /user/avatar', ['csrf-token' => $this->csrfToken()]);

            $this->assertStringEndsWith('.gif', (string) \Base::instance()->get('avatar_filename'));
        } finally {
            $_FILES = [];
            @unlink($tmp);
            $user->erase();
        }
    }

    public function testUsernamesAreValidatedAndEscaped(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $f3 = \Base::instance();
        $payload = '<img src=x onerror=alert(1)>';
        $originalRegistration = $f3->get('site.public_registration');
        $viewer = $this->createUser('userxssviewer', \Model\User::RANK_USER);
        $existing = $this->createUser('userxss', \Model\User::RANK_USER);
        $existing->username = 'x"' . $payload;
        $existing->save();

        try {
            // Registration rejects usernames outside [0-9a-z]
            $f3->set('site.public_registration', 1);
            $f3->clear('user');
            $f3->clear('user_obj');
            $this->mock('POST /register', [
                'csrf-token' => $this->csrfToken(),
                'register-username' => $payload,
                'register-email' => 'userxss' . uniqid() . '@example.com',
                'register-name' => 'XSS',
                'register-password' => 'password123',
            ]);
            $this->assertSame(0, (new \Model\User())->count(['username = ?', $payload]));

            // Existing unsafe usernames are escaped on output
            $this->setLoggedInUser($viewer);
            $page = (string) $this->mock('GET /user/' . rawurlencode($existing->username));
            $this->assertStringContainsString(htmlspecialchars($payload), $page);
            // The JSON-encoded copy inside a JS string literal is safe
            $this->assertStringNotContainsString($payload, str_replace(json_encode($existing->username), '', $page));
        } finally {
            $f3->set('site.public_registration', $originalRegistration);
            foreach ((new \Model\User())->find(['username = ?', $payload]) as $registered) {
                $registered->erase();
            }
            $viewer->erase();
            $existing->erase();
        }
    }

    public function testEmailIsValidatedAndEscaped(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $payload = '<img src=x onerror=alert(1)>';
        $user = $this->createUser('emailxss', \Model\User::RANK_USER);
        $viewer = $this->createUser('emailxssviewer', \Model\User::RANK_USER);
        $originalEmail = $user->email;

        try {
            $this->setLoggedInUser($user);
            $this->mock('POST /user', [
                'csrf-token' => $this->csrfToken(),
                'name' => 'Email XSS',
                'email' => "a@b.co\n" . $payload,
                'task_color' => '336699',
            ]);
            $check = new \Model\User();
            $check->load($user->id);
            $this->assertSame($originalEmail, $check->email);

            // Existing unsafe emails are escaped on the profile page
            $check->email = $payload;
            $check->save();
            $this->setLoggedInUser($viewer);
            $page = (string) $this->mock('GET /user/' . $user->username);
            $this->assertStringContainsString(htmlspecialchars($payload), $page);
            $this->assertStringNotContainsString($payload, $page);
        } finally {
            $user->erase();
            $viewer->erase();
        }
    }

    public function testSearchByIdRespectsAccessAndDeletion(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $owner = $this->createUser('searchowner', \Model\User::RANK_USER);
        $other = $this->createUser('searchother', \Model\User::RANK_USER);
        $create = fn (string $name): \Model\Issue => \Model\Issue::create([
            'type_id' => 1, 'status' => 1, 'priority' => 0, 'description' => '',
            'name' => $name, 'author_id' => $owner->id, 'owner_id' => $owner->id,
        ], false);
        $restricted = $create('Search restricted ' . uniqid());
        $deleted = $create('Search deleted ' . uniqid());
        $deleted->delete(false);

        try {
            $this->setLoggedInUser($other);
            \Registry::clear(\Helper\Dashboard::class);
            $this->assertStringNotContainsString($restricted->name, (string) $this->mock('GET /search?q=' . $restricted->id));

            $this->setLoggedInUser($owner);
            \Registry::clear(\Helper\Dashboard::class);
            $this->assertStringContainsString($restricted->name, (string) $this->mock('GET /search?q=' . $restricted->id));
            $this->assertStringNotContainsString($deleted->name, (string) $this->mock('GET /search?q=' . $deleted->id));
        } finally {
            $restricted->erase();
            $deleted->erase();
            $owner->erase();
            $other->erase();
        }
    }

    public function testClientRankCanOnlyComment(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $author = $this->createUser('rankauthor', \Model\User::RANK_USER);
        $client = $this->createUser('rankclient', \Model\User::RANK_CLIENT);
        $issue = \Model\Issue::create([
            'type_id' => 1, 'status' => 1, 'priority' => 0, 'description' => '',
            'name' => 'Client rank issue', 'author_id' => $author->id,
        ], false);
        $db = \Base::instance()->get('db.instance');

        try {
            $this->setLoggedInUser($client);
            $denied = [
                ['POST /issues/save', ['id' => $issue->id, 'name' => 'Renamed', 'hash_state' => '{}']],
                ['POST /issues/save', ['name' => 'Client created', 'type_id' => 1, 'status' => 1]],
                ['POST /issues/bulk_update', ['id' => [$issue->id], 'name' => 'Renamed', 'url_query' => '']],
                ['POST /issues/close/' . $issue->id, []],
                ['POST /issues/copy/' . $issue->id, []],
                ['POST /issues/' . $issue->id . '/watchers', ['user_id' => $author->id]],
            ];
            foreach ($denied as [$route, $args]) {
                $output = (string) $this->mock($route, ['csrf-token' => $this->csrfToken()] + $args);
                $this->assertStringContainsString('"status":403', $output, $route);
            }

            // Commenting is allowed, but cannot close the issue
            $this->mock('POST /issues/comment/save', [
                'csrf-token' => $this->csrfToken(),
                'issue_id' => $issue->id,
                'text' => 'Client comment',
                'action' => 'close',
            ]);

            $check = new \Model\Issue();
            $check->load($issue->id);
            $this->assertSame('Client rank issue', $check->name);
            $this->assertNull($check->closed_date);
            $this->assertSame(0, $check->count(['name = ?', 'Client created']));
            $this->assertSame(0, $check->count(['parent_id IS NULL AND name = ? AND id != ?', 'Client rank issue', $issue->id]));
            $this->assertSame(1, (new \Model\Issue\Comment())->count(['issue_id = ? AND user_id = ?', $issue->id, $client->id]));
        } finally {
            $db->exec('DELETE FROM issue_comment WHERE issue_id = ?', $issue->id);
            $db->exec('DELETE FROM issue_watcher WHERE issue_id = ?', $issue->id);
            $issue->erase();
            $author->erase();
            $client->erase();
        }
    }

    public function testInstallerKeepsSqliteDatabasePrivate(): void
    {
        $root = dirname(__DIR__);
        $dir = sys_get_temp_dir() . '/phproject-install-' . bin2hex(random_bytes(8));
        mkdir($dir);
        foreach (['app', 'db', 'vendor'] as $name) {
            symlink("{$root}/{$name}", "{$dir}/{$name}");
        }

        try {
            foreach (['' => 'phproject.sqlite', '--db-name=custom.db' => 'custom.db', '--db-name=x.php' => 'x.php.sqlite'] as $arg => $expected) {
                exec('cd ' . escapeshellarg($dir) . ' && ' . escapeshellarg(PHP_BINARY) . ' '
                    . escapeshellarg("{$root}/install.php") . ' --site-name=Test --site-url=http://localhost/'
                    . ' --admin-username=test --admin-email=test@example.com --admin-password=secret'
                    . " --db-engine=sqlite {$arg} 2>&1", $output, $status);
                $this->assertSame(0, $status, implode("\n", $output));
                $this->assertSame($expected, (require "{$dir}/config.php")['db.name']);
                $this->assertGreaterThan(0, filesize("{$dir}/{$expected}"));
                $this->assertFileDoesNotExist("{$dir}/phproject");
                $this->assertFileDoesNotExist("{$dir}/x.php");
                unlink("{$dir}/config.php");
            }
        } finally {
            foreach (['app', 'db', 'vendor', 'config.php', 'phproject', 'phproject.sqlite', 'custom.db', 'x.php', 'x.php.sqlite'] as $name) {
                @unlink("{$dir}/{$name}");
            }
            foreach (['tmp/cache', 'tmp', 'log', ''] as $name) {
                @rmdir("{$dir}/{$name}");
            }
        }
    }

    public function testDatabaseUpdateUsesEngineSpecificMigration(): void
    {
        $f3 = \Base::instance();
        $original = [$f3->get('version'), $f3->get('db.engine'), $f3->get('db.instance')];
        $dbFile = tempnam(sys_get_temp_dir(), 'phproject-migrate');

        try {
            // Engine-specific and bundle files are not treated as versions
            $f3->set('version', '21.03.18');
            $this->assertSame('26.12.07', \Helper\Security::instance()->checkDatabaseVersion());

            $db = new \Helper\SQL('sqlite:' . $dbFile);
            $db->exec("CREATE TABLE config (attribute TEXT, value TEXT)");
            $db->exec("INSERT INTO config (attribute, value) VALUES ('version', '21.03.18')");
            $f3->set('db.engine', 'sqlite');
            $f3->set('db.instance', $db);
            \Helper\Security::instance()->updateDatabase('26.12.07');

            $this->assertSame('26.12.07', $db->exec("SELECT value FROM config WHERE attribute = 'version'")[0]['value']);
        } finally {
            [$version, $engine, $instance] = $original;
            $f3->set('version', $version);
            $f3->set('db.engine', $engine);
            $f3->set('db.instance', $instance);
            $f3->clear('success');
            @unlink($dbFile);
        }
    }

    public function testPasswordsAreStoredWithBcrypt(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $f3 = \Base::instance();
        $security = \Helper\Security::instance();
        $admin = $this->createUser('bcryptadmin', \Model\User::RANK_ADMIN);
        $user = $this->createUser('bcryptuser', \Model\User::RANK_USER);
        $reload = function (\Model\User $u): \Model\User {
            $fresh = new \Model\User();
            $fresh->load($u->id);
            return $fresh;
        };

        try {
            // Legacy SHA1 hashes are upgraded on login
            $f3->clear('user');
            $this->mock('POST /login', [
                'csrf-token' => $this->csrfToken(),
                'username' => $user->username,
                'password' => 'original-password',
            ]);
            $check = $reload($user);
            $this->assertSame('bcrypt', $check->salt);
            $this->assertTrue($security->verifyPassword('original-password', $check->password, $check->salt));

            // Profile password change
            $this->setLoggedInUser($check);
            $this->mock('POST /user', [
                'csrf-token' => $this->csrfToken(),
                'old_pass' => 'original-password',
                'new_pass' => 'changed-password',
                'new_pass_confirm' => 'changed-password',
            ]);
            $check = $reload($user);
            $this->assertSame('bcrypt', $check->salt);
            $this->assertTrue($security->verifyPassword('changed-password', $check->password, $check->salt));

            // Admin temporary password keeps a null salt but is bcrypt hashed
            $this->setLoggedInUser($admin);
            $this->mock('POST /admin/users/save', [
                'csrf-token' => $this->csrfToken(),
                'user_id' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
                'name' => $user->name,
                'task_color' => '336699',
                'rank' => \Model\User::RANK_USER,
                'password' => 'temporary-password',
                'password_confirm' => 'temporary-password',
                'temporary_password' => 1,
            ]);
            $check = $reload($user);
            $this->assertNull($check->salt);
            $this->assertStringStartsWith('$2y$', $check->password);
            $this->assertTrue($security->verifyPassword('temporary-password', $check->password, ''));
        } finally {
            $f3->get('db.instance')->exec('DELETE FROM session WHERE user_id IN (?, ?)', [$user->id, $admin->id]);
            $user->erase();
            $admin->erase();
        }
    }

    public function testApiSessionFallbackIsOptIn(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $f3 = \Base::instance();
        $original = $f3->get('security.api_session_auth');
        $user = $this->createUser('apisession', \Model\User::RANK_USER);
        $user->api_key = \Helper\Security::instance()->salt_sha1();
        $user->save();

        try {
            $this->setLoggedInUser($user);

            $f3->set('security.api_session_auth', 0);
            $output = json_decode((string) $this->mock('GET /user/me.json'), true);
            $this->assertSame(401, $output['status'] ?? null);

            $this->setLoggedInUser($user);
            $f3->set('security.api_session_auth', 1);
            $output = json_decode((string) $this->mock('GET /user/me.json'), true);
            $this->assertSame($user->username, $output['username'] ?? null);
        } finally {
            $f3->set('security.api_session_auth', $original);
            $user->erase();
        }
    }

    public function testParentSearchExcludesDeletedIssues(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $user = $this->createUser('parentsearch', \Model\User::RANK_USER);
        $name = 'Parent search ' . uniqid();
        $create = fn (string $suffix): \Model\Issue => \Model\Issue::create([
            'type_id' => 1, 'status' => 1, 'priority' => 0, 'description' => '',
            'name' => $name . $suffix, 'author_id' => $user->id, 'owner_id' => $user->id,
        ], false);
        $active = $create(' active');
        $deleted = $create(' deleted');
        $deleted->delete(false);

        try {
            $this->setLoggedInUser($user);
            $output = json_decode((string) $this->mock('GET /issues/parent_ajax?q=' . rawurlencode($name) . ' [ajax]'), true);
            $ids = array_column($output['results'] ?? [], 'id');
            $this->assertContains((int) $active->id, array_map('intval', $ids));
            $this->assertNotContains((int) $deleted->id, array_map('intval', $ids));
        } finally {
            $active->erase();
            $deleted->erase();
            $user->erase();
        }
    }

    public function testParentIssueNameIsEscaped(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $user = $this->createUser('parentxss', \Model\User::RANK_USER);
        $payload = '<img src=x onerror=alert(1)>';
        $parent = \Model\Issue::create([
            'type_id' => 1, 'status' => 1, 'priority' => 0, 'description' => '',
            'name' => $payload, 'author_id' => $user->id,
        ], false);
        $f3 = \Base::instance();
        $f3->set('issue_types', (new \Model\Issue\Type())->find());
        $f3->set('issue_type.project', (new \Model\Issue\Type())->findone(['role = ?', 'project'])->id);
        $sprint = new \Model\Sprint();
        $sprint->name = 'XSS sprint';
        $sprint->start_date = date('Y-m-d', strtotime('-1 day'));
        $sprint->end_date = date('Y-m-d', strtotime('+1 day'));
        $sprint->save();
        $child = \Model\Issue::create([
            'type_id' => $f3->get('issue_type.project'), 'status' => 1, 'priority' => 0, 'description' => '',
            'name' => 'Child task', 'author_id' => $user->id, 'owner_id' => $user->id, 'parent_id' => $parent->id,
            'sprint_id' => $sprint->id,
        ], false);

        try {
            $this->setLoggedInUser($user);
            \Registry::clear(\Helper\Dashboard::class);
            $newPage = (string) $this->mock('GET /issues/new/1/' . $parent->id);
            $dashboard = (string) $this->mock('GET /user/dashboard');

            $this->assertStringContainsString(htmlspecialchars($payload), $newPage);
            $this->assertStringNotContainsString($payload, $newPage);
            $this->assertStringContainsString('Child task', $dashboard);
            $this->assertStringNotContainsString($payload, $dashboard);
        } finally {
            $child->erase();
            $parent->erase();
            $user->erase();
            $sprint->erase();
        }
    }

    public function testIssueUpdatesIgnoreProtectedFields(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $author = $this->createUser('protauthor', \Model\User::RANK_ADMIN);
        $client = $this->createUser('protclient', \Model\User::RANK_USER);
        $issue = \Model\Issue::create([
            'type_id' => 1,
            'status' => 1,
            'priority' => 0,
            'name' => 'Protected fields issue',
            'description' => '',
            'author_id' => $author->id,
        ], false);

        $forged = [
            'author_id' => $client->id,
            'created_date' => '2000-01-01 00:00:00',
            'closed_date' => '2000-01-01 00:00:00',
            'deleted_date' => '2000-01-01 00:00:00',
        ];

        try {
            $this->setLoggedInUser($client);
            $this->mock('POST /issues/bulk_update', [
                'csrf-token' => $this->csrfToken(),
                'id' => [$issue->id],
                'url_query' => '',
            ] + $forged);
            $this->mock('POST /issues/save', [
                'csrf-token' => $this->csrfToken(),
                'id' => $issue->id,
                'name' => 'Protected fields issue',
                'hash_state' => '{}',
            ] + $forged);

            $check = new \Model\Issue();
            $check->load($issue->id);
            $this->assertSame((int) $author->id, (int) $check->author_id);
            $this->assertSame((string) $issue->created_date, (string) $check->created_date);
            $this->assertNull($check->closed_date);
            $this->assertNull($check->deleted_date);
        } finally {
            \Base::instance()->get('db.instance')->exec('DELETE FROM issue_update WHERE issue_id = ?', $issue->id);
            $issue->erase();
            $author->erase();
            $client->erase();
        }
    }

    public function testRestrictedAccessEnforcedOnIssueWrites(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $f3 = \Base::instance();
        $originalRestrict = $f3->get('security.restrict_access');

        $alice = $this->createUser('restrictalice', \Model\User::RANK_USER);
        $bob = $this->createUser('restrictbob', \Model\User::RANK_MANAGER);

        $secret = \Model\Issue::create([
            'type_id' => 1,
            'status' => 1,
            'priority' => 0,
            'name' => 'Restricted web issue',
            'description' => '',
            'author_id' => $alice->id,
            'owner_id' => $alice->id,
        ], false);
        $own = \Model\Issue::create([
            'type_id' => 1,
            'status' => 1,
            'priority' => 0,
            'name' => 'Accessible web issue',
            'description' => '',
            'author_id' => $bob->id,
            'owner_id' => $bob->id,
        ], false);
        $dependency = new \Model\Issue\Dependency();
        $dependency->issue_id = $secret->id;
        $dependency->dependency_id = $own->id;
        $dependency->dependency_type = 'FS';
        $dependency->save();

        try {
            $f3->set('security.restrict_access', 1);
            \Registry::clear(\Helper\Dashboard::class);
            $this->setLoggedInUser($bob);

            // Comment and close
            $output = $this->mock('POST /issues/comment/save', [
                'csrf-token' => $this->csrfToken(),
                'issue_id' => $secret->id,
                'text' => 'Injected',
                'action' => 'close',
            ]);
            $this->assertStringContainsString('"status":403', (string) $output);
            $comment = new \Model\Issue\Comment();
            $this->assertSame(0, $comment->count(['issue_id = ?', $secret->id]));
            $check = new \Model\Issue();
            $check->load($secret->id);
            $this->assertNull($check->closed_date);

            // Watchers
            $this->mock('POST /issues/' . $secret->id . '/watchers', [
                'csrf-token' => $this->csrfToken(),
                'user_id' => $bob->id,
            ]);
            $watcher = new \Model\Issue\Watcher();
            $this->assertSame(0, $watcher->count(['issue_id = ?', $secret->id]));

            // Adding a watcher who cannot see the issue
            $this->mock('POST /issues/' . $own->id . '/watchers', [
                'csrf-token' => $this->csrfToken(),
                'user_id' => $alice->id,
            ]);
            $this->assertSame(0, $watcher->count(['issue_id = ? AND user_id = ?', $own->id, $alice->id]));

            // Dependencies, via the restricted issue's route and via an accessible issue's route
            $this->mock('POST /issues/' . $secret->id . '/dependencies', [
                'csrf-token' => $this->csrfToken(),
                'issue_id' => $secret->id,
                'dependency_id' => $own->id,
                'type' => 'SS',
            ]);
            $this->mock('POST /issues/' . $own->id . '/dependencies', [
                'csrf-token' => $this->csrfToken(),
                'issue_id' => $own->id,
                'dependency_id' => $secret->id,
                'type' => 'FS',
            ]);
            $this->assertSame(1, $dependency->count(['issue_id = ? OR dependency_id = ?', $secret->id, $secret->id]));

            $this->mock('POST /issues/' . $secret->id . '/dependencies/delete', [
                'csrf-token' => $this->csrfToken(),
                'id' => $dependency->id,
            ]);
            $this->assertSame(1, $dependency->count(['id = ?', $dependency->id]));

            // Delete as a manager without access
            $output = $this->mock('POST /issues/delete/' . $secret->id, [
                'csrf-token' => $this->csrfToken(),
            ]);
            $this->assertStringContainsString('"status":403', (string) $output);
            $check = new \Model\Issue();
            $check->load($secret->id);
            $this->assertNull($check->deleted_date);

            // Taskboard and backlog edits
            $this->mock('POST /taskboard/edit/' . $secret->id, [
                'csrf-token' => $this->csrfToken(),
                'taskId' => $secret->id,
                'title' => 'Hijacked',
                'description' => '',
                'assigned' => $bob->id,
                'priority' => 0,
            ]);
            $this->mock('POST /backlog/edit', [
                'csrf-token' => $this->csrfToken(),
                'id' => $secret->id,
                'sprint_id' => 999,
            ]);
            $check = new \Model\Issue();
            $check->load($secret->id);
            $this->assertSame('Restricted web issue', (string) $check->name);
            $this->assertSame((int) $alice->id, (int) $check->owner_id);
            $this->assertNull($check->sprint_id);

            // Access to own issue still works
            $this->mock('POST /issues/' . $own->id . '/watchers', [
                'csrf-token' => $this->csrfToken(),
                'user_id' => $bob->id,
            ]);
            $this->assertSame(1, $watcher->count(['issue_id = ? AND user_id = ?', $own->id, $bob->id]));
        } finally {
            $f3->set('security.restrict_access', $originalRestrict);
            \Registry::clear(\Helper\Dashboard::class);
            $f3->get('db.instance')->exec(
                'DELETE FROM issue_watcher WHERE issue_id IN (?, ?)',
                [1 => $secret->id, 2 => $own->id]
            );
            $f3->get('db.instance')->exec(
                'DELETE FROM issue_dependency WHERE issue_id IN (?, ?) OR dependency_id IN (?, ?)',
                [1 => $secret->id, 2 => $own->id, 3 => $secret->id, 4 => $own->id]
            );
            $f3->get('db.instance')->exec(
                'DELETE FROM issue_comment WHERE issue_id IN (?, ?)',
                [1 => $secret->id, 2 => $own->id]
            );
            $secret->erase();
            $own->erase();
            $alice->erase();
            $bob->erase();
        }
    }

    public function testRestrictedAccessEnforcedOnIssueListings(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $f3 = \Base::instance();
        $originalRestrict = $f3->get('security.restrict_access');

        $alice = $this->createUser('listalice', \Model\User::RANK_USER);
        $bob = $this->createUser('listbob', \Model\User::RANK_CLIENT);
        $suffix = uniqid();
        $tag = 'listtag' . $suffix;
        $secretTag = 'secrettag' . $suffix;

        $sprint = new \Model\Sprint();
        $sprint->name = 'List sprint ' . $suffix;
        $sprint->start_date = date('Y-m-d', strtotime('-7 days'));
        $sprint->end_date = date('Y-m-d', strtotime('+7 days'));
        $sprint->save();

        $base = ['status' => 1, 'priority' => 0, 'sprint_id' => $sprint->id];
        $secretProject = \Model\Issue::create($base + [
            'type_id' => 2,
            'name' => 'SecretProject' . $suffix,
            'description' => "#{$tag} #{$secretTag}",
            'author_id' => $alice->id,
            'owner_id' => $alice->id,
        ], false);
        $secretTask = \Model\Issue::create($base + [
            'type_id' => 1,
            'name' => 'SecretTask' . $suffix,
            'description' => '',
            'author_id' => $alice->id,
            'owner_id' => $alice->id,
            'parent_id' => $secretProject->id,
            'hours_remaining' => 5,
        ], false);
        $ownProject = \Model\Issue::create($base + [
            'type_id' => 2,
            'name' => 'OwnProject' . $suffix,
            'description' => "#{$tag}",
            'author_id' => $bob->id,
            'owner_id' => $bob->id,
        ], false);
        $ownTask = \Model\Issue::create($base + [
            'type_id' => 1,
            'name' => 'OwnTask' . $suffix,
            'description' => '',
            'author_id' => $alice->id,
            'owner_id' => $bob->id,
            'parent_id' => $secretProject->id,
        ], false);

        // Bob watches and commented on the restricted issue before losing access
        $watcher = new \Model\Issue\Watcher();
        $watcher->issue_id = $secretProject->id;
        $watcher->user_id = $bob->id;
        $watcher->save();
        $comment = new \Model\Issue\Comment();
        $comment->issue_id = $secretProject->id;
        $comment->user_id = $bob->id;
        $comment->text = 'Old comment';
        $comment->created_date = date('Y-m-d H:i:s');
        $comment->save();

        $issueIds = [$secretProject->id, $secretTask->id, $ownProject->id, $ownTask->id];
        $f3->get('db.instance')->exec(
            'UPDATE issue SET created_date = ? WHERE id IN (' . implode(',', $issueIds) . ')',
            date('Y-m-d H:i:s', strtotime('-10 days'))
        );
        try {
            $f3->set('security.restrict_access', 1);
            \Registry::clear(\Helper\Dashboard::class);
            $this->setLoggedInUser($bob);

            $pages = [
                'GET /tag/' . $tag,
                'GET /tag',
                'GET /user/' . $alice->username,
                'GET /user/' . $bob->username . '/tree',
                'GET /backlog',
                'GET /taskboard/' . $sprint->id . '/all',
                'GET /issues/export',
            ];
            foreach ($pages as $page) {
                $output = (string) $this->mock($page);
                $this->assertStringNotContainsString('SecretProject' . $suffix, $output, $page);
                $this->assertStringNotContainsString('SecretTask' . $suffix, $output, $page);
                $this->assertStringNotContainsString($secretTag, $output, $page);
            }

            // Pages still show accessible issues
            $this->assertStringContainsString('OwnProject' . $suffix, (string) $this->mock('GET /tag/' . $tag));
            $this->assertStringContainsString('OwnProject' . $suffix, (string) $this->mock('GET /backlog'));
            $this->assertStringContainsString($tag, (string) $this->mock('GET /tag'));
            $this->assertStringContainsString('OwnProject' . $suffix, (string) $this->mock('GET /taskboard/' . $sprint->id . '/all'));
            $this->assertStringContainsString('OwnTask' . $suffix, (string) $this->mock('GET /user/' . $bob->username . '/tree'));

            // Tag cloud, as used by the web and API tag routes
            $tags = array_column((new \Model\Issue\Tag())->cloud(\Model\Issue::accessFilter(null, 'i')), 'freq', 'tag');
            $this->assertArrayNotHasKey($secretTag, $tags);
            $this->assertSame(1, (int) $tags[$tag]);

            // Dashboard widgets
            $dashboard = \Helper\Dashboard::instance();
            $this->assertNotContains((int) $secretProject->id, array_map('intval', array_column($dashboard->watchlist(), 'id')));
            $this->assertCount(0, $dashboard->my_comments());

            // Burndown only counts accessible hours
            $group = new \Model\User();
            $group->name = 'List group ' . $suffix;
            $group->username = 'listgroup' . $suffix;
            $group->role = 'group';
            $group->task_color = '336699';
            $group->created_date = date('Y-m-d H:i:s');
            $group->save();
            $f3->get('db.instance')->exec(
                'INSERT INTO user_group (user_id, group_id) VALUES (?, ?), (?, ?)',
                [1 => $alice->id, 2 => $group->id, 3 => $bob->id, 4 => $group->id]
            );
            try {
                \Registry::clear(\Helper\Dashboard::class);
                $burndownOutput = (string) $this->mock('GET /taskboard/' . $sprint->id . '/burndown/' . $group->id);
                $burndown = json_decode($burndownOutput, true);
                $this->assertIsArray($burndown);
                $this->assertSame(0.0, (float) max($burndown ?: [0]));
            } finally {
                $f3->get('db.instance')->exec('DELETE FROM user_group WHERE group_id = ?', $group->id);
                $group->erase();
            }
        } finally {
            $f3->set('security.restrict_access', $originalRestrict);
            \Registry::clear(\Helper\Dashboard::class);
            $db = $f3->get('db.instance');
            $in = implode(',', array_map('intval', $issueIds));
            $db->exec("DELETE FROM issue_watcher WHERE issue_id IN ({$in})");
            $db->exec("DELETE FROM issue_comment WHERE issue_id IN ({$in})");
            $db->exec("DELETE FROM issue_tag WHERE issue_id IN ({$in})");
            $db->exec("DELETE FROM issue_update_field WHERE issue_update_id IN (SELECT id FROM issue_update WHERE issue_id IN ({$in}))");
            $db->exec("DELETE FROM issue_update WHERE issue_id IN ({$in})");
            $db->exec("DELETE FROM issue WHERE id IN ({$in})");
            $sprint->erase();
            $alice->erase();
            $bob->erase();
        }
    }

    public function testNewIssueOwnerIdIsNotRawSql(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $user = $this->loadTestAdmin();
        if (!$user) {
            $this->markTestSkipped('Expected admin user test was not found.');
        }

        $this->setLoggedInUser($user);
        $owner = $this->createUser('ownerprobe', \Model\User::RANK_USER);
        $owner->delete();
        try {
            // Deleted owners are listed by name when they are preselected
            $output = (string) $this->mock('GET /issues/new/1', ['owner_id' => $owner->id]);
            $this->assertStringContainsString('ownerprobe', $output);

            $output = (string) $this->mock('GET /issues/new/1', ['owner_id' => ["username = '{$owner->username}'"]]);
            $this->assertStringContainsString('name="owner_id"', $output);
            $this->assertStringNotContainsString('ownerprobe', $output);
        } finally {
            $owner->erase();
        }
    }

    public function testArrayCredentialsAreRejected(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $f3 = \Base::instance();
        $user = $this->createUser('arraycred', \Model\User::RANK_USER);
        $user->api_key = \Helper\Security::instance()->salt_sha1();
        $user->save();
        $session = new \Model\Session((int) $user->id);
        $originalCookie = $_COOKIE[\Model\Session::COOKIE_NAME] ?? null;

        try {
            $feed = (string) $this->mock('GET /atom.xml', ['key' => $user->api_key]);
            $this->assertStringContainsString('<rss', $feed);

            // A [value, PDO type] pair lets the client choose how the value is bound
            $key = [[$user->api_key, \PDO::PARAM_STR]];
            foreach (['GET /atom.xml', 'GET /user/me.json'] as $route) {
                $f3->clear('user');
                $f3->clear('user_obj');
                $this->mock($route, ['key' => $key]);
                $this->assertEmpty($f3->get('user.id'), $route);
            }

            $_COOKIE[\Model\Session::COOKIE_NAME] = [[$session->token, \PDO::PARAM_STR]];
            $loaded = new \Model\Session();
            try {
                $loaded->loadCurrent();
            } catch (\InvalidArgumentException) {
                // Expected
            }
            $this->assertEmpty($loaded->user_id);
        } finally {
            $_COOKIE[\Model\Session::COOKIE_NAME] = $originalCookie;
            $f3->get('db.instance')->exec('DELETE FROM session WHERE user_id = ?', $user->id);
            $user->erase();
        }
    }

    public function testDeleteAndRestoreSkipIssuesOfOthers(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $f3 = \Base::instance();
        $alice = $this->createUser('treealice', \Model\User::RANK_USER);
        $bob = $this->createUser('treebob', \Model\User::RANK_USER);
        $manager = $this->createUser('treemanager', \Model\User::RANK_MANAGER);
        $create = fn(\Model\User $author, ?int $parent): int => (int) \Model\Issue::create([
            'type_id' => 1,
            'status' => 1,
            'name' => 'Tree issue',
            'description' => '',
            'author_id' => $author->id,
            'owner_id' => $author->id,
            'parent_id' => $parent,
        ], false)->id;
        $root = $create($bob, null);
        $own = $create($bob, $root);
        $other = $create($alice, $root);
        $grandchild = $create($alice, $other);
        $ids = [$root, $own, $other, $grandchild];
        $deleted = fn(): array => array_map(
            fn(int $id): bool => (bool) (new \Model\Issue())->load($id)->deleted_date,
            $ids
        );

        try {
            // The author of the root only deletes and restores their own issues
            $this->setLoggedInUser($bob);
            $this->mock("POST /issues/delete/{$root}", ['csrf-token' => $this->csrfToken()]);
            $this->assertSame([true, true, false, false], $deleted());
            $this->mock("POST /issues/undelete/{$root}", ['csrf-token' => $this->csrfToken()]);
            $this->assertSame([false, false, false, false], $deleted());

            // Managers still delete and restore the complete tree
            $this->setLoggedInUser($manager);
            $this->mock("POST /issues/delete/{$root}", ['csrf-token' => $this->csrfToken()]);
            $this->assertSame([true, true, true, true], $deleted());

            $this->setLoggedInUser($bob);
            $this->mock("POST /issues/undelete/{$root}", ['csrf-token' => $this->csrfToken()]);
            $this->assertSame([false, false, true, true], $deleted());

            $this->setLoggedInUser($manager);
            $this->mock("POST /issues/undelete/{$root}", ['csrf-token' => $this->csrfToken()]);
            $this->assertSame([false, false, false, false], $deleted());
        } finally {
            $f3->get('db.instance')->exec('DELETE FROM issue WHERE id IN (' . implode(',', array_reverse($ids)) . ')');
            $alice->erase();
            $bob->erase();
            $manager->erase();
        }
    }

    public function testLoginRedirectStaysOnSite(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $user = $this->loadTestAdmin();
        if (!$user) {
            $this->markTestSkipped('Expected admin user test was not found.');
        }

        $this->setLoggedInUser($user);
        $targets = [
            '/{@0}.evil.example/' => '/{%400}.evil.example/',
            '/@0.evil.example/' => '/%400.evil.example/',
            '//evil.example/' => '/',
            'https://evil.example/' => '/',
            '/issues/5?q=a%20b&page=2#c1' => '/issues/5?q=a%20b&page=2#c1',
            '/tag/a*b' => '/tag/a%2Ab',
            '' => '/',
        ];
        foreach ($targets as $to => $expected) {
            $this->mock('GET /login', ['to' => $to]);
            $this->assertSame($expected, $this->rerouted, $to);
        }
    }

    public function testUploadsOnlyAcceptTheExpectedField(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $user = $this->createUser('uploadfields', \Model\User::RANK_CLIENT);
        $issue = \Model\Issue::create([
            'type_id' => 1,
            'status' => 1,
            'name' => 'Upload fields issue',
            'description' => '',
            'author_id' => $user->id,
            'owner_id' => $user->id,
        ], false);
        $tmp = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($tmp, "GIF89a\x01\x00\x01\x00\x00\x00\x00;");
        $upload = fn(string $name): array => [
            'name' => $name,
            'type' => 'image/gif',
            'tmp_name' => $tmp,
            'error' => 0,
            'size' => filesize($tmp),
        ];
        $files = new \Model\Issue\File();

        try {
            $this->setLoggedInUser($user);
            $post = ['csrf-token' => $this->csrfToken(), 'issue_id' => $issue->id];

            $_FILES = ['x' => $upload('a.php'), 'attachment' => $upload('ok.gif'), 'y' => $upload('b.php')];
            $this->mock('POST /issues/upload', $post);
            $this->assertSame(['attachment'], array_keys($_FILES));
            $names = array_column($files->find(['issue_id = ?', $issue->id]) ?: [], 'filename');
            $this->assertSame(1, $files->count(['issue_id = ?', $issue->id]), implode(', ', $names));

            $_FILES = ['x' => $upload('1-abcd.php'), 'avatar' => $upload('ok.gif')];
            $this->mock('POST /user/avatar', $post);
            $this->assertSame(['avatar'], array_keys($_FILES));

            // Neither a missing field nor a list of files is accepted
            $list = array_map(fn($value): array => [$value], $upload('c.php'));
            foreach ([['x' => $upload('c.php')], ['attachment' => $list, 'avatar' => $list]] as $_FILES) {
                foreach (['POST /issues/upload', 'POST /user/avatar'] as $route) {
                    $response = json_decode((string) $this->mock($route, $post), true);
                    $this->assertSame(400, $response['status'] ?? null, $route);
                }
            }
            $this->assertSame(1, $files->count(['issue_id = ?', $issue->id]));

            // A comment can be sent with the file input left empty
            $_FILES = ['attachment' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]];
            $this->mock('POST /issues/upload', $post + ['text' => 'No file']);
            $comments = new \Model\Issue\Comment();
            $this->assertSame(1, $comments->count(['issue_id = ? AND text = ?', $issue->id, 'No file']));
        } finally {
            $_FILES = [];
            @unlink($tmp);
            $db = \Base::instance()->get('db.instance');
            $db->exec('DELETE FROM issue_comment WHERE issue_id = ?', $issue->id);
            $db->exec('DELETE FROM issue_file WHERE issue_id = ?', $issue->id);
            $issue->erase();
            $user->erase();
        }
    }

    public function testEmailChangeCancelsResetToken(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $user = $this->createUser('resetemail', \Model\User::RANK_USER);
        $session = new \Model\Session((int) $user->id);
        $session->save();
        $reload = fn(): \Model\User => (new \Model\User())->load($user->id);

        try {
            $token = $user->generateResetToken();
            $user->save();

            $user->name = 'Renamed';
            $user->save();
            $this->assertTrue($reload()->validateResetToken($token));

            $user->email = 'new-' . $user->email;
            $user->save();
            $this->assertFalse($reload()->validateResetToken($token));

            // Only a new password ends sessions
            $this->assertSame(1, (new \Model\Session())->count(['user_id = ?', $user->id]));
        } finally {
            \Base::instance()->get('db.instance')->exec('DELETE FROM session WHERE user_id = ?', $user->id);
            $user->erase();
        }
    }

    public function testLargeImagesAreNotDecoded(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $f3 = \Base::instance();
        $debug = $f3->get('DEBUG');
        $user = $this->createUser('largeimage', \Model\User::RANK_CLIENT);
        $issue = \Model\Issue::create([
            'type_id' => 1,
            'status' => 1,
            'name' => 'Large image issue',
            'description' => '',
            'author_id' => $user->id,
            'owner_id' => $user->id,
        ], false);

        ob_start();
        imagepng(imagecreatetruecolor(20, 10));
        $small = (string) ob_get_clean();
        // Same image, with a width and height of 20000 in its header
        $header = 'IHDR' . pack('NN', 20000, 20000) . substr($small, 24, 5);
        $large = substr($small, 0, 12) . $header . pack('N', crc32($header)) . substr($small, 33);

        $avatar = "test-{$user->id}.png";
        $avatarDir = is_dir('uploads/avatars');
        if (!$avatarDir) {
            mkdir('uploads/avatars', 0777, true);
        }

        $file = new \Model\Issue\File();
        $file->issue_id = $issue->id;
        $file->user_id = $user->id;
        $file->filename = 'image.png';
        $file->disk_filename = "uploads/avatars/{$avatar}";
        $file->disk_directory = 'uploads/avatars/';
        $file->filesize = 1;
        $file->content_type = 'image/png';
        $file->digest = md5('');
        $file->created_date = date('Y-m-d H:i:s');
        $file->save();
        $user->avatar_filename = $avatar;
        $user->save();

        try {
            $f3->set('DEBUG', 2); // Skips the thumbnail cache
            $this->setLoggedInUser($user);
            foreach ([[$small, true], [$large, false], ['not an image', false]] as [$data, $decoded]) {
                file_put_contents("uploads/avatars/{$avatar}", $data);

                $thumb = (string) $this->mock("GET /files/thumb/96-{$file->id}.png");
                $this->assertStringContainsString($decoded ? 'PNG' : '<svg', substr($thumb, 0, 500));

                $this->mock("GET /avatar/96-{$user->id}.png");
                $this->assertSame($decoded, $this->rerouted === null);
            }
        } finally {
            $f3->set('DEBUG', $debug);
            @unlink("uploads/avatars/{$avatar}");
            if (!$avatarDir) {
                @rmdir('uploads/avatars');
            }
            $file->erase();
            $issue->erase();
            $user->erase();
        }
    }

    /**
     * Create a parent issue with a visible child, and a restricted child that has a visible child
     *
     * @return \Model\Issue[]
     */
    protected function createRestrictedTree(\Model\User $user, \Model\User $other): array
    {
        $issues = [];
        foreach ([[$user, null], [$user, 0], [$other, 0], [$user, 2]] as $i => [$author, $parent]) {
            $issues[] = \Model\Issue::create([
                'type_id' => 1,
                'status' => 1,
                'priority' => 0,
                'name' => ($author === $other ? 'SecretTree' : 'OpenTree') . $i,
                'description' => '',
                'author_id' => $author->id,
                'owner_id' => $author->id,
                'parent_id' => $parent === null ? null : $issues[$parent]->id,
            ], false);
        }

        return $issues;
    }

    public function testRelatedIssuesRespectRestrictedAccess(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $f3 = \Base::instance();
        $originalRestrict = $f3->get('security.restrict_access');
        $alice = $this->createUser('relatedalice', \Model\User::RANK_USER);
        $bob = $this->createUser('relatedbob', \Model\User::RANK_CLIENT);
        $issues = $this->createRestrictedTree($bob, $alice);

        try {
            $this->setLoggedInUser($bob);
            \Registry::clear(\Helper\Dashboard::class);
            foreach ([1 => 1, 0 => 2] as $restrict => $expected) {
                $f3->set('security.restrict_access', $restrict);
                $related = json_decode((string) $this->mock("GET /issues/{$issues[0]->id}/related"), true);
                $this->assertSame([$expected, $expected], [$related['total'], $related['open']]);
                $this->assertStringContainsString('OpenTree1', $related['html']);
                $this->assertSame(!$restrict, str_contains($related['html'], 'SecretTree2'));
            }
        } finally {
            $f3->set('security.restrict_access', $originalRestrict);
            \Registry::clear(\Helper\Dashboard::class);
            foreach (array_reverse($issues) as $issue) {
                $issue->erase();
            }
            $alice->erase();
            $bob->erase();
        }
    }

    public function testCopySkipsRestrictedIssues(): void
    {
        if (!$this->configured) {
            $this->markTestSkipped();
        }

        $f3 = \Base::instance();
        $originalRestrict = $f3->get('security.restrict_access');
        $alice = $this->createUser('copyalice', \Model\User::RANK_USER);
        $bob = $this->createUser('copybob', \Model\User::RANK_USER);
        $issues = $this->createRestrictedTree($bob, $alice);
        $ids = implode(',', array_map(fn(\Model\Issue $issue): int => (int) $issue->id, $issues));
        $db = $f3->get('db.instance');

        try {
            $this->setLoggedInUser($bob);
            \Registry::clear(\Helper\Dashboard::class);
            foreach ([1 => ['OpenTree0', 'OpenTree1'], 0 => ['OpenTree0', 'OpenTree1', 'OpenTree3', 'SecretTree2']] as $restrict => $expected) {
                $f3->set('security.restrict_access', $restrict);
                $this->mock("POST /issues/copy/{$issues[0]->id}", ['csrf-token' => $this->csrfToken()]);
                $filter = "author_id = {$bob->id} AND id NOT IN ({$ids})";
                $this->assertSame($expected, array_column($db->exec("SELECT name FROM issue WHERE {$filter} ORDER BY name"), 'name'));
                $db->exec("UPDATE issue SET parent_id = NULL WHERE {$filter}");
                $db->exec("DELETE FROM issue WHERE {$filter}");
            }
        } finally {
            $f3->set('security.restrict_access', $originalRestrict);
            \Registry::clear(\Helper\Dashboard::class);
            foreach (array_reverse($issues) as $issue) {
                $issue->erase();
            }
            $alice->erase();
            $bob->erase();
        }
    }

    public function testWebInstallerDoesNotReplaceConfiguration(): void
    {
        $root = dirname(__DIR__);
        $dir = sys_get_temp_dir() . '/phproject-install-' . bin2hex(random_bytes(8));
        mkdir($dir);
        foreach (['app', 'db', 'vendor'] as $name) {
            symlink("{$root}/{$name}", "{$dir}/{$name}");
        }
        copy("{$root}/install.php", "{$dir}/install.php");

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', $address, '-t', $dir], [
            ['file', '/dev/null', 'r'],
            ['file', "{$dir}/server.log", 'w'],
            ['file', "{$dir}/server.log", 'w'],
        ], $pipes, $dir);
        $waitFor = function (callable $check): void {
            for ($i = 0; $i < 200 && !$check(); $i++) {
                usleep(50000);
            }
            $this->assertTrue((bool) $check());
        };
        $request = null;
        $post = function () use ($address, &$request): void {
            $body = http_build_query([
                'site-name' => 'Test',
                'site-timezone' => 'Etc/UTC',
                'site-public_registration' => 0,
                'mail-from' => '',
                'parser' => 'markdown',
                'db-engine' => 'sqlite',
                'db-name' => 'test.sqlite',
                'user-username' => 'test',
                'user-email' => 'test@example.com',
                'user-password' => 'secret',
            ]);
            $request = stream_socket_client("tcp://{$address}");
            stream_set_timeout($request, 30);
            fwrite($request, "POST /install.php HTTP/1.0\r\nHost: {$address}\r\n"
                . "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}");
        };

        try {
            $waitFor(fn(): bool => (bool) @stream_socket_client("tcp://{$address}"));

            // Hold the first request at its first write, and finish another installation meanwhile
            touch("{$dir}/test.sqlite", 1);
            $db = new \PDO("sqlite:{$dir}/test.sqlite");
            $db->exec('BEGIN EXCLUSIVE');
            $post();
            $waitFor(function () use ($dir): bool {
                clearstatcache();
                return filemtime("{$dir}/test.sqlite") > 1;
            });
            file_put_contents("{$dir}/config.php", '<?php return ["installed" => true];');
            $db->exec('ROLLBACK');
            $this->assertStringContainsString('Unable to write config.php', (string) stream_get_contents($request));
            $this->assertSame(['installed' => true], require "{$dir}/config.php");

            // A normal web installation still works
            unlink("{$dir}/config.php");
            unlink("{$dir}/test.sqlite");
            $post();
            $this->assertStringContainsString('Installation complete', (string) stream_get_contents($request));
            $this->assertSame('test.sqlite', (require "{$dir}/config.php")['db.name']);
        } finally {
            proc_terminate($server);
            proc_close($server);
            foreach (['app', 'db', 'vendor', 'config.php', 'install.php', 'server.log', 'test.sqlite'] as $name) {
                @unlink("{$dir}/{$name}");
            }
            array_map('unlink', glob("{$dir}/tmp/*.php") ?: []);
            foreach (['tmp/cache', 'tmp', 'log', ''] as $name) {
                @rmdir("{$dir}/{$name}");
            }
        }
    }
}
