<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Runs the mail gateway scripts on a new SQLite database, with fake imap functions
 */
class MailGatewayTest extends TestCase
{
    protected string $dir;
    protected \PDO $db;

    protected const BASE = <<<'PHP'
        <?php
        define('FT_INTERNAL', 8);
        $mailbox = require __DIR__ . '/mailbox.php';
        function imap_open() { return true; }
        function imap_close() { return true; }
        function imap_search() { return array_keys($GLOBALS['mailbox']); }
        function imap_setflag_full($inbox, $number) { file_put_contents(__DIR__ . '/seen', "$number ", FILE_APPEND); return true; }
        function imap_headerinfo($inbox, $number) { return $GLOBALS['mailbox'][$number]['header']; }
        function imap_fetchstructure($inbox, $number) { return $GLOBALS['mailbox'][$number]['structure']; }
        function imap_bodystruct($inbox, $number) { return $GLOBALS['mailbox'][$number]['structure']; }
        function imap_fetchbody($inbox, $number, $section) { return $GLOBALS['mailbox'][$number]['body'][$section] ?? ''; }
        function imap_qprint($text) { return quoted_printable_decode($text); }
        function imap_base64($text) { return base64_decode($text); }

        chdir(dirname(__DIR__));
        require_once 'vendor/autoload.php';
        $f3 = Base::instance();
        $f3->mset(['UI' => 'app/view/', 'LOGS' => 'log/', 'AUTOLOAD' => 'app/', 'TEMP' => 'tmp/', 'TZ' => 'UTC']);
        $f3->set('imap', require __DIR__ . '/imap.php');
        $f3->set('db.instance', new \Helper\SQL('sqlite:test.sqlite'));
        \Model\Config::loadAll();
        PHP;

    protected function setUp(): void
    {
        if (extension_loaded('imap') || !in_array('sqlite', \PDO::getAvailableDrivers())) {
            $this->markTestSkipped('Needs SQLite, and cannot replace the functions of the imap extension.');
        }

        $root = dirname(__DIR__);
        $this->dir = sys_get_temp_dir() . '/phproject-mail-' . bin2hex(random_bytes(8));
        mkdir("{$this->dir}/cron", 0777, true);
        foreach (['app', 'db', 'vendor'] as $name) {
            symlink("{$root}/{$name}", "{$this->dir}/{$name}");
        }
        foreach (['checkmail.php', 'checkmail2.php'] as $script) {
            copy("{$root}/cron/{$script}", "{$this->dir}/cron/{$script}");
        }
        file_put_contents("{$this->dir}/cron/base.php", self::BASE);

        $this->php("{$root}/install.php", [
            '--site-name=Test', '--site-url=http://localhost/', '--admin-username=admin',
            '--admin-email=admin@example.com', '--admin-password=secret', '--db-engine=sqlite', '--db-name=test.sqlite',
        ]);
        $this->db = new \PDO("sqlite:{$this->dir}/test.sqlite");
        foreach (['guest', 'client', 'user'] as $rank => $name) {
            $this->db->exec("INSERT INTO user (username, email, name, role, rank, created_date)
                VALUES ('{$name}', '{$name}@example.com', '{$name}', 'user', {$rank}, '2026-01-01 00:00:00')");
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir)) {
            return;
        }

        unset($this->db);
        foreach (['app', 'db', 'vendor'] as $name) {
            unlink("{$this->dir}/{$name}");
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    protected function php(string $script, array $args = []): string
    {
        $command = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $script, ...$args]));
        exec('cd ' . escapeshellarg($this->dir) . " && {$command} 2>&1", $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
        return implode("\n", $output);
    }

    /**
     * Run a gateway script on a list of messages
     */
    protected function receive(string $script, array $messages, array $imap = []): void
    {
        $mailbox = array_combine(range(1, count($messages)), $messages);
        file_put_contents("{$this->dir}/cron/mailbox.php", '<?php return ' . var_export($mailbox, true) . ';');
        $imap += ['hostname' => 'x', 'username' => 'x', 'password' => 'x'];
        file_put_contents("{$this->dir}/cron/imap.php", '<?php return ' . var_export($imap, true) . ';');
        @unlink("{$this->dir}/cron/seen");
        $this->php("{$this->dir}/cron/{$script}");
        $this->assertSame(implode(' ', array_keys($mailbox)) . ' ', file_get_contents("{$this->dir}/cron/seen"));
    }

    protected function message(?string $from, ?string $subject, array $to = ['inbox'], array $cc = []): array
    {
        $addresses = fn(array $names): array => array_map(
            fn(string $name): object => (object) ['mailbox' => $name, 'host' => 'example.com'],
            $names
        );
        return [
            'header' => (object) array_filter([
                'from' => $from === null ? null : $addresses([$from]),
                'to' => $addresses($to),
                'cc' => $addresses($cc),
                'subject' => $subject,
            ]),
            'structure' => (object) ['type' => 0, 'encoding' => 0],
            'body' => [1 => 'Message text'],
        ];
    }

    protected function column(string $sql): array
    {
        return $this->db->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['checkmail.php'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['checkmail2.php'])]
    public function testMalformedMessagesDoNotBlockOthers(string $script): void
    {
        $empty = $this->message('user', 'Empty attachment');
        $empty['structure'] = (object) ['type' => 1, 'encoding' => 0, 'parts' => [
            // The imap extension leaves out "bytes" when a part is empty
            (object) ['type' => 3, 'encoding' => 0, 'ifsubtype' => 0, 'ifdisposition' => 1, 'disposition' => 'ATTACHMENT',
                'ifparameters' => 0, 'ifdparameters' => 1, 'dparameters' => [(object) ['attribute' => 'FILENAME', 'value' => 'a.txt']]],
            (object) ['type' => 0, 'encoding' => 0, 'ifsubtype' => 0, 'ifdisposition' => 0, 'ifparameters' => 0, 'ifdparameters' => 0],
        ]];
        $empty['body'] = [2 => 'Message text'];

        $undisclosed = $this->message('user', 'Undisclosed');
        $undisclosed['header']->to = [(object) ['mailbox' => 'undisclosed-recipients'], (object) []];

        $this->receive($script, [
            $empty,
            $this->message('stranger', null),
            $this->message(null, 'No sender'),
            $this->message('user', null, []),
            $this->message('client', null, []),
            ['header' => false] + $empty,
            $undisclosed,
            $this->message('user', 'Last message'),
        ]);

        // Messages without a subject must not become comments on each other's issue
        $this->assertContains('Empty attachment', $this->column('SELECT name FROM issue'));
        $this->assertContains('(no subject)', $this->column('SELECT name FROM issue'));
        $this->assertContains('Undisclosed', $this->column('SELECT name FROM issue'));
        $this->assertContains('Last message', $this->column('SELECT name FROM issue'));
        $this->assertSame([], $this->column('SELECT text FROM issue_comment'));
        $this->assertSame(['a.txt'], $this->column('SELECT filename FROM issue_file'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['checkmail.php'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['checkmail2.php'])]
    public function testSenderRankLimitsActions(string $script): void
    {
        $watchers = 'SELECT u.username FROM issue_watcher w JOIN user u ON u.id = w.user_id';
        $comments = 'SELECT u.username FROM issue_comment c JOIN user u ON u.id = c.user_id ORDER BY c.id';

        $this->receive($script, [
            $this->message('guest', 'Guest issue', ['inbox'], ['user']),
            $this->message('client', 'Client issue', ['inbox'], ['user']),
            $this->message('user', 'User issue'),
        ]);
        $this->assertSame(['User issue'], $this->column('SELECT name FROM issue'));
        $this->assertSame([], $this->column($watchers));

        // Clients may comment, but not add watchers
        $id = $this->column('SELECT id FROM issue')[0];
        $this->receive($script, [
            $this->message('guest', "[#{$id}] - User issue", ['inbox'], ['admin']),
            $this->message('client', "[#{$id}] - User issue", ['inbox'], ['admin']),
            $this->message('client', 'Re: User issue', ['inbox'], ['admin']),
        ]);
        $this->assertSame(['client', 'client'], $this->column($comments));
        $this->assertSame([], $this->column($watchers));

        $this->receive($script, [$this->message('user', "[#{$id}] - User issue", ['inbox'], ['admin'])]);
        $this->assertSame(['client', 'client', 'user'], $this->column($comments));
        $this->assertSame(['admin'], $this->column($watchers));
        $this->assertSame(['User issue'], $this->column('SELECT name FROM issue'));
    }

    public function testDefaultUserCreatesIssuesWithAnyRank(): void
    {
        $id = (int) $this->column("SELECT id FROM user WHERE username = 'guest'")[0];
        $this->receive('checkmail2.php', [$this->message('stranger', 'From a stranger')], ['default_user' => $id]);
        $this->assertSame(['From a stranger'], $this->column('SELECT name FROM issue'));
    }
}
