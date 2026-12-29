<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class StringTest extends TestCase
{
    protected function setUp(): void
    {
        $f3 = \Base::instance();
        $f3->set('TZ', 'America/Phoenix');
        $f3->set('LANGUAGE', 'en');
    }

    public function testSalt(): void
    {
        $helper = \Helper\Security::instance();
        $result = $helper->salt();
        $this->assertMatchesRegularExpression("/[0-9a-f]{32}/", $result);
    }

    public function testSaltSha1(): void
    {
        $helper = \Helper\Security::instance();
        $result = $helper->salt_sha1();
        $this->assertMatchesRegularExpression("/[0-9a-f]{40}/", $result);
    }

    public function testHash(): void
    {
        $helper = \Helper\Security::instance();
        $string = "Hello world!";
        $hash = $helper->hash($string);
        $this->assertEquals("bcrypt", $hash["salt"]);
        $this->assertTrue(password_verify($string, $hash["hash"]));
    }

    public function testVerifyPassword(): void
    {
        $helper = \Helper\Security::instance();
        $string = "Hello world!";
        $hash = $helper->hash($string);
        $this->assertTrue($helper->verifyPassword($string, $hash["hash"], $hash["salt"]));
        $this->assertFalse($helper->verifyPassword("wrong", $hash["hash"], $hash["salt"]));
    }

    public function testVerifyLegacyPassword(): void
    {
        $helper = \Helper\Security::instance();
        $string = "Hello world!";
        $salt = $helper->salt();
        $legacyHash = sha1($salt . sha1($string));
        $this->assertTrue($helper->verifyPassword($string, $legacyHash, $salt));
        $this->assertFalse($helper->verifyPassword("wrong", $legacyHash, $salt));
    }

    public function testFormatFilesize(): void
    {
        $helper = \Helper\View::instance();
        $size = 1288490189;
        $result = $helper->formatFilesize($size);
        $this->assertContains($result, ["1.2 GB", "1.20 GB"]);
    }

    public function testGravatar(): void
    {
        $helper = \Helper\View::instance();
        $email = "alan@phpizza.com";
        $result = $helper->gravatar($email);
        $this->assertStringContainsString("gravatar.com/avatar/996df14", $result);
    }

    public function testUtc2local(): void
    {
        $helper = \Helper\View::instance();
        $time = 1420498500;
        $result = $helper->utc2local($time);
        $this->assertEquals(1420473300, $result);
    }

    public function testConvertClosedDate(): void
    {
        $helper = \Helper\Update::instance();
        $time = '2016-01-01 12:34:56';
        $result = $helper->convertClosedDate($time);
        $this->assertEquals('January 1, 2016 at 5:34 AM', $result);
    }

    public function testFormatDate(): void
    {
        $f3 = \Base::instance();
        $helper = \Helper\View::instance();
        $timestamp = mktime(12, 0, 0, 1, 15, 2024); // Jan 15, 2024

        $f3->set('LANGUAGE', 'en');
        $this->assertEquals('January 15, 2024', $helper->formatDate($timestamp));

        if (!extension_loaded('intl')) {
            return;
        }
        $f3->set('LANGUAGE', 'de');
        $this->assertEquals('15. Januar 2024', $helper->formatDate($timestamp));

        $f3->set('LANGUAGE', 'fr');
        $this->assertEquals('15 janvier 2024', $helper->formatDate($timestamp));
    }

    public function testFormatDateTime(): void
    {
        $f3 = \Base::instance();
        $helper = \Helper\View::instance();
        $timestamp = mktime(15, 45, 0, 1, 15, 2024); // Jan 15, 2024 3:45 PM

        $f3->set('LANGUAGE', 'en');
        $this->assertEquals('January 15, 2024 at 3:45 PM', $helper->formatDateTime($timestamp));

        if (!extension_loaded('intl')) {
            return;
        }
        $f3->set('LANGUAGE', 'de');
        $this->assertEquals('15. Januar 2024 um 15:45', $helper->formatDateTime($timestamp));
    }

    public function testFormatShortDate(): void
    {
        $f3 = \Base::instance();
        $helper = \Helper\View::instance();
        $timestamp = mktime(12, 0, 0, 1, 15, 2024); // Jan 15, 2024

        $f3->set('LANGUAGE', 'en');
        $this->assertEquals('1/15/24', $helper->formatShortDate($timestamp));

        if (!extension_loaded('intl')) {
            return;
        }
        $f3->set('LANGUAGE', 'de');
        $this->assertEquals('15.01.24', $helper->formatShortDate($timestamp));

        $f3->set('LANGUAGE', 'ja');
        $this->assertEquals('2024/01/15', $helper->formatShortDate($timestamp));
    }

    public function testCliFlagIsTrueOnlyWhenPresent(): void
    {
        // getopt() reads the real process arguments, so this needs its own process
        $code = 'require "vendor/autoload.php"; require "app/helper/cli.php";'
            . 'echo json_encode(\Helper\Cli::instance()->parseOptions(["name:" => null, "lang::" => "en", "flag" => false]));';
        $run = static fn(string $args): ?array => json_decode((string) shell_exec(
            'cd ' . escapeshellarg(dirname(__DIR__)) . ' && ' . escapeshellarg(PHP_BINARY)
            . ' -r ' . escapeshellarg($code) . ' -- ' . $args
        ), true);

        $this->assertSame(['name' => 'x', 'lang' => 'en', 'flag' => true], $run('--name=x --flag'));
        $this->assertSame(['name' => 'x', 'lang' => 'de', 'flag' => false], $run('--name=x --lang=de'));
    }

    public function testEscEncodesInvalidUtf8(): void
    {
        $helper = \Helper\View::instance();
        $this->assertSame("\u{FFFD}&quot; onfocus=&quot;x", $helper->esc("\xFF\" onfocus=\"x"));
        $this->assertSame("it's &lt;b&gt;", $helper->esc("it's <b>"));
    }

    public function testErrorPagesEncodeMessage(): void
    {
        $f3 = \Base::instance();
        $debug = $f3->get('DEBUG');
        $f3->set('ERROR', ['code' => 405, 'status' => 'x', 'title' => 'x', 'text' => '<svg onload=x>', 'trace' => '<svg>']);
        try {
            foreach (['inline.html' => 2, '500.html' => 3] as $view => $level) {
                $f3->set('DEBUG', $level);
                ob_start();
                include dirname(__DIR__) . '/app/view/error/' . $view;
                $output = (string) ob_get_clean();
                $this->assertStringContainsString('&lt;svg onload=x&gt;', $output, $view);
                $this->assertStringNotContainsString('<svg', $output, $view);
            }
        } finally {
            $f3->set('DEBUG', $debug);
            $f3->clear('ERROR');
        }
    }

    public function testCleanXssRemovesActiveAttributes(): void
    {
        $helper = \Helper\Security::instance();
        $hostile = [
            // Encoded script URLs
            '<a href="&#106;avascript:import(1)">x</a>',
            '<a href="&#x6a;avascript&#58;foo()">x</a>',
            '<a href="&#106avascript:foo()">x</a>',
            '<a href="java&Tab;script&colon;foo()">x</a>',
            "<a href=' &#1;&#106;avascript:foo()'>x</a>",
            '<a href=&#106;avascript:foo()>x</a>',
            // Event handlers that are not on the AntiXss list
            '<slot onslotchange="foo()"></slot>',
            '<p title="a"onbeforematch=foo()>',
            '<p/onbeforematch=foo()>',
            // Attributes that Bootstrap and the datepicker act on
            '<a data-toggle="modal" data-target="#modal-copy" href="https://example.com">x</a>',
            '<div data-provide="datepicker-inline" data-date-templates="{}"></div>',
            // Input that a browser splits into tags and attributes differently
            "<p title=\x0B\"x onbeforematch=foo() a=\">x</p>",
            '<xmp><p title="</xmp><img onbeforematch=foo()>">',
            '<a href onx="1"="&#106;avascript:foo()">x</a>',
        ];
        foreach ($hostile as $html) {
            $this->assertDoesNotMatchRegularExpression(
                '/<[^>]*(?:\son\w|data-|avascript)/i',
                $helper->cleanXss($html),
                $html
            );
        }

        foreach (['svg', 'math', 'style', 'form'] as $tag) {
            foreach (["\t", "\n", "\f", "\r", ' '] as $space) {
                $this->assertStringNotContainsStringIgnoringCase("<{$tag}", $helper->cleanXss("<{$tag}{$space}>x"));
            }
        }

        $harmless = [
            '<a href="https://example.com/?a=1&amp;b=2" rel="nofollow" target="_blank">x</a>',
            '<a href="slack://x/y" class="btn">x</a> <a href="mailto:a@example.com">x</a> <a href="#fn1">1</a>',
            '<img src="data:image/png;base64,AAAA" width=10 alt=\'x\' /><br/>',
            '<td align="center">1 &lt; 2 on = off</td>',
        ];
        foreach ($harmless as $html) {
            $this->assertSame($html, $helper->cleanXss($html));
        }
    }
}
